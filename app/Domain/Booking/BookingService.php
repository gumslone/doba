<?php

declare(strict_types=1);

namespace App\Domain\Booking;

use App\Domain\Invoicing\InvoiceBuilder;
use App\Domain\Payments\PaymentService;
use App\Domain\Pricing\RateResolver;
use App\Enums\BookingStatus;
use App\Mail\BookingCancelled;
use App\Mail\BookingConfirmed;
use App\Mail\BookingNotice;
use App\Models\Availability;
use App\Models\Booking;
use App\Models\BookingHold;
use App\Models\BookingRoom;
use App\Models\Extra;
use App\Models\Guest;
use App\Models\PromoCode;
use App\Models\RatePlan;
use App\Models\Room;
use App\Models\RoomType;
use App\Support\Hotel\Clock;
use App\Support\Webhooks\Webhooks;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Throwable;

/**
 * The §6 write path. Everything that changes a booking's status or touches
 * inventory goes through here — the web funnel, the admin panel and the
 * future partner API all call these methods, never their own SQL (§17's
 * one rule).
 *
 * Correctness model:
 *  - inventory rows are always mutated under lockForUpdate() inside a
 *    transaction; on MySQL that is row locks, on SQLite the connection's
 *    BEGIN IMMEDIATE serialises the whole transaction
 *  - each status declares its inventory side (held / booked / none) and
 *    transitions diff the sides, so no path can leak a unit
 *  - the CHECK constraint on availability is the last net under all of it
 */
class BookingService
{
    public function __construct(protected RateResolver $rates) {}

    /**
     * Create a hold + pending booking (§6): lock the night rows, verify
     * units, snapshot prices, increment `held`, stamp the hold clock.
     *
     * @param  array<string,mixed>  $guestData  email, first_name, last_name, …
     */
    public function place(
        RoomType $roomType,
        CarbonInterface $checkIn,
        CarbonInterface $checkOut,
        array $guestData,
        int $adults,
        int $children = 0,
        int $units = 1,
        ?string $sessionId = null,
        ?string $locale = null,
        ?RatePlan $ratePlan = null,
        ?PromoCode $promoCode = null,
        bool $applyLoyalty = false,
    ): Booking {
        $checkIn = CarbonImmutable::instance($checkIn)->startOfDay();
        $checkOut = CarbonImmutable::instance($checkOut)->startOfDay();

        if ($checkIn >= $checkOut) {
            throw new InvalidArgumentException('check_in must be before check_out.');
        }

        $nights = (int) $checkIn->diffInDays($checkOut);

        $bookingLocale = $locale ?? app()->getLocale();

        $place = fn (): Booking => DB::transaction(function () use (
            $roomType, $checkIn, $checkOut, $nights, $guestData,
            $adults, $children, $units, $sessionId, $bookingLocale, $ratePlan, $promoCode, $applyLoyalty
        ): Booking {
            // NOTE: nights only — the checkout row consumes no inventory (§6).
            $rows = $this->lockNights($roomType, $checkIn, $checkOut->subDay());

            if ($rows->count() !== $nights) {
                // A missing row is an error, never "assume available" (§5).
                throw new NoAvailabilityException($checkIn->toDateString());
            }

            foreach ($rows as $row) {
                if ($row->closed || $row->unitsLeft() < $units) {
                    throw new NoAvailabilityException($row->date->toDateString());
                }
            }

            $guest = Guest::findOrCreateByEmail((string) $guestData['email'], $guestData);

            $perUnitTotal = 0;
            $nightPrices = [];

            // What the people beyond the room's base occupancy pay, per
            // unit per night — flat, on top of whatever the plan did.
            [$unitAdults, $unitChildren] = RoomType::partyPerUnit($adults, $children, $units);
            $surcharge = $roomType->occupancySurcharge($unitAdults, $unitChildren);

            foreach ($rows as $row) {
                $price = $this->rates->nightlyPrice($roomType, $row->date, $row);

                if ($price === null) {
                    throw new NoAvailabilityException($row->date->toDateString());
                }

                // The plan's adjustment lands here, so the frozen per-night
                // rows already carry the price the guest agreed to (§7).
                $price = ($ratePlan?->adjust($price) ?? $price) + $surcharge;

                $nightPrices[$row->date->toDateString()] = $price;
                $perUnitTotal += $price;
            }

            $subtotal = $perUnitTotal * $units;

            // Re-read under the transaction's lock: the code was checked
            // when the guest typed it, but "50 uses" means 50, and two
            // checkouts finishing in the same second must not both be the
            // fiftieth. Re-validating here also catches a code deactivated
            // while the guest was filling in the form.
            $discount = 0;

            if ($promoCode !== null) {
                $promoCode = PromoCode::query()->lockForUpdate()->find($promoCode->id);

                $rejection = $promoCode?->rejectionReason(
                    $checkIn, $nights, $subtotal, [$roomType->id], $guest,
                );

                if ($promoCode === null || $rejection !== null) {
                    throw new PromoCodeException($rejection ?? 'promo.error_invalid');
                }

                $discount = $promoCode->discountFor($nightPrices, $units);
            }

            // The returning-guest discount (§7): automatic, direct bookings
            // only, and never on top of a code — a guest who typed one
            // chose that offer. Read off the guest row the engine already
            // deduplicated by email, so "have they stayed before" is the
            // same fact the front desk greets them with.
            $loyalty = ($discount === 0 && $applyLoyalty) ? self::loyaltyDiscount($guest, $subtotal) : 0;
            $discount += $loyalty;

            // Per PERSON per night, not per room (§7): the municipality
            // taxes the sleeper, and the invoice must show it on its own
            // line. Deliberately outside the deposit — the deposit
            // secures the room, and the tax is settled with the stay.
            $cityTax = self::cityTax($adults, $children, $nights);

            // Once per unit per stay, never per night: the flat is cleaned
            // after the guest leaves, whether they stayed two nights or
            // ten. Part of the accommodation price for the deposit — a
            // hotel collecting 100% up front collects the fee too — and
            // outside every discount, which is what a promo is a share of.
            $cleaningFee = max(0, $roomType->cleaning_fee) * $units;

            // FEATURE_DEPOSIT_ONLY: a share of the room price now, the
            // rest with the stay. Off: everything now. The default share
            // is the whole room price, so an install that never set
            // DOBA_DEPOSIT_BPS collects exactly what it collected before
            // this flag was read for the first time.
            $depositDue = self::depositDue($subtotal - $discount + $cleaningFee, $cityTax);

            $booking = Booking::create([
                'reference' => Booking::nextReference(),
                'manage_token' => Booking::newManageToken(),
                'status' => BookingStatus::Pending,
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'nights' => $nights,
                'adults' => $adults,
                'children' => $children,
                'currency' => (string) config('doba.currency'),
                'subtotal' => $subtotal,
                'discount_total' => $discount,
                'loyalty_discount' => $loyalty,
                'promo_code_id' => $promoCode?->id,
                'city_tax' => $cityTax,
                'cleaning_fee' => $cleaningFee,
                'total' => $subtotal - $discount + $cityTax + $cleaningFee,
                'deposit_due' => $depositDue,
                'balance_due' => $subtotal - $discount + $cityTax + $cleaningFee,
                'locale' => $bookingLocale,
                'guest_id' => $guest->id,
            ]);

            for ($i = 0; $i < $units; $i++) {
                $room = $booking->rooms()->create([
                    'room_type_id' => $roomType->id,
                    'rate_plan_id' => $ratePlan?->id,
                    'adults' => (int) ceil($adults / $units),
                    'children' => (int) floor($children / $units),
                    'price_total' => $perUnitTotal,
                    // Frozen in the guest's own language at booking time.
                    // A dispute is settled by the wording they agreed to,
                    // not by today's version of the policy — and it lives
                    // per room because a booking may mix plans (§7).
                    'cancellation_policy_snapshot' => $ratePlan?->t('policy_text', $bookingLocale),
                    'cancellation_hours_snapshot' => $ratePlan?->cancellation_hours,
                    // No plan configured at all means a refundable booking:
                    // a hotel that never defined its terms cannot be said
                    // to have sold a non-refundable stay.
                    'refundable_snapshot' => $ratePlan === null || $ratePlan->refundable,
                ]);

                foreach ($nightPrices as $date => $price) {
                    $room->nights()->create(['date' => $date, 'price' => $price]);
                }
            }

            // Increment under the same lock; the CHECK constraint would
            // refuse the write if the verification above ever grew a hole.
            Availability::query()
                ->whereIn('id', $rows->pluck('id'))
                ->increment('held', $units);

            $expiresAt = now()->addMinutes((int) config('doba.booking.hold_minutes'));

            foreach ($rows as $row) {
                $booking->holds()->create([
                    'session_id' => $sessionId,
                    'room_type_id' => $roomType->id,
                    'date' => $row->date,
                    'units' => $units,
                    'expires_at' => $expiresAt,
                ]);
            }

            if ($promoCode !== null) {
                $booking->redemption()->create([
                    'promo_code_id' => $promoCode->id,
                    'guest_id' => $guest->id,
                    'amount' => $discount,
                    'redeemed_at' => now(),
                ]);

                $promoCode->increment('usage_count');
            }

            $this->recordHistory($booking, null, BookingStatus::Pending);

            return $booking;
        }, attempts: 3);

        // References are a counter, and two guests booking different room
        // types in the same instant hold different locks: both can be
        // handed the same next number. The second insert is refused by the
        // unique index — which was an error page for a guest who had done
        // nothing wrong. Asked again, it simply gets the number after.
        for ($attempt = 1; ; $attempt++) {
            try {
                $booking = $place();

                break;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 3 || ! str_contains(strtolower($e->getMessage()), 'reference')) {
                    throw $e;
                }
            }
        }

        app(Webhooks::class)->emit('booking.created', $this->webhookPayload($booking));

        return $booking;
    }

    /**
     * What a partner is told when a booking changes.
     *
     * Deliberately small, and deliberately carrying `updated_at`:
     * delivery is at-least-once and can arrive out of order, so a
     * receiver has to be able to tell a stale event from a current one
     * (§17). A partner that ignores it will eventually resurrect a
     * cancelled booking.
     *
     * @return array<string,mixed>
     */
    protected function webhookPayload(Booking $booking): array
    {
        return [
            'reference' => $booking->reference,
            'status' => $booking->status->value,
            'check_in' => $booking->check_in->toDateString(),
            'check_out' => $booking->check_out->toDateString(),
            'total' => ['amount' => $booking->total, 'currency' => $booking->currency],
            'updated_at' => $booking->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Attach extras to a booking, snapshotting unit price, multiplier and
     * tax rate (§7): an extra's price may change, a taken booking's may not.
     *
     * @param  array<int,int>  $quantities  extra id => quantity
     */
    public function addExtras(Booking $booking, array $quantities): Booking
    {
        return DB::transaction(function () use ($booking, $quantities): Booking {
            $guests = $booking->adults + $booking->children;

            $extras = Extra::query()
                ->active()
                ->whereIn('id', array_keys($quantities))
                ->get();

            // Only what the checkout offered for this room: a posted id
            // for an extra the hotel sells with another category (the
            // suite's champagne, at the double's price) is not a booking.
            $roomType = $booking->rooms()->with('roomType')->first()?->roomType;

            if ($roomType !== null) {
                $offered = $roomType->availableExtras()->pluck('id')->all();
                $extras = $extras->filter(static fn (Extra $extra): bool => in_array($extra->id, $offered, true));
            }

            foreach ($extras as $extra) {
                $quantity = max(0, min((int) $quantities[$extra->id], $extra->max_quantity));

                if ($quantity < 1 || $extra->is_included) {
                    continue; // included extras are shown, never charged
                }

                $total = $extra->totalFor($booking->nights, $guests, $quantity);

                $booking->extras()->updateOrCreate(['extra_id' => $extra->id], [
                    'quantity' => $quantity,
                    'unit_price' => $extra->price,
                    'total' => $total,
                    'applies_per' => $extra->applies_per,
                    'tax_rate' => $extra->tax_rate,
                ]);
            }

            // Summed from the rows rather than accumulated, so calling this
            // twice cannot double a guest's breakfast — updateOrCreate above
            // makes each call idempotent per extra.
            $extrasTotal = (int) $booking->extras()->sum('total');

            $booking->forceFill([
                'extras_total' => $extrasTotal,
                // City tax belongs in the total because the invoice bills
                // it: a booking whose total omits a line the invoice prints
                // is a document that demands more than the guest agreed to.
                //
                // And the cleaning fee, for the same reason. It was missing
                // here — and only here — so ticking breakfast on a holiday
                // flat took the fee off the price while the invoice went
                // on printing it.
                'total' => $booking->subtotal + $extrasTotal + $booking->city_tax + $booking->cleaning_fee - $booking->discount_total,
            ]);

            $booking->balance_due = $booking->total - $booking->paid_amount;

            // With deposits off the hotel collects everything at booking,
            // and "everything" includes what was just added (§8); with
            // them on the deposit secures the room and extras are settled
            // with the stay, so the share already worked out stands.
            $booking->deposit_due = (bool) config('doba.features.deposit_only', true)
                ? min($booking->deposit_due ?: $booking->total, $booking->total)
                : $booking->total;

            $booking->save();

            return $booking;
        });
    }

    /**
     * What a cancellation right now would refund (§7).
     *
     * Computed entirely from the SNAPSHOT on each booking room, never from
     * the live rate plan: the guest is owed what they agreed to, and the
     * hotelier may have edited the plan since. Room nights and extras are
     * treated alike — a cancelled stay does not owe breakfast.
     */
    public function refundableAmount(Booking $booking, ?CarbonInterface $at = null): int
    {
        $at = CarbonImmutable::instance($at ?? now());
        $refundable = 0;

        foreach ($booking->rooms as $room) {
            if (! $room->refundable_snapshot) {
                continue; // the saver rate, forfeited by design
            }

            // Counted back from ARRIVAL — the hour rooms are ready on the
            // arrival day, at the hotel — because that is what the rate
            // says: "free cancellation up to 48 h before arrival". It was
            // counted from midnight, which took most of a day off the
            // window the guest had been promised.
            $deadline = Clock::arrival($booking->check_in)
                ->subHours($room->cancellation_hours_snapshot ?? 0);

            if ($at->lte($deadline)) {
                $refundable += $room->price_total;
            }
        }

        // Extras follow the rooms: if anything is still inside its free
        // window, the extras attached to the stay come back too.
        if ($refundable > 0) {
            $refundable += (int) $booking->extras()->sum('total');
            // Nobody cleans a flat that was never slept in.
            $refundable += $booking->cleaning_fee;
        }

        // Never more than the guest actually paid — a partial payment
        // cannot become a profit centre.
        return min($refundable, $booking->paid_amount);
    }

    /**
     * Change a booking's dates or party from the front desk (§12).
     *
     * The guest rang: "can we come a day later and stay a day longer?"
     * Inventory moves in one transaction under the same row locks the
     * funnel uses — nights the stay leaves are released, nights it gains
     * are taken only if free — and when any gained night is sold out,
     * nothing changes at all rather than half of it.
     *
     * Prices for the new nights are resolved fresh, with the room's own
     * rate-plan adjustment, and the totals are rebuilt. What is NOT
     * recomputed is the discount: a promo or loyalty amount was granted
     * against the stay as booked, and quietly shrinking or growing it on
     * a date change is a conversation the desk should have, not a side
     * effect.
     *
     * @param  int|null  $adults  null = unchanged
     * @param  int|null  $children  null = unchanged
     */
    public function changeStay(Booking $booking, CarbonInterface $checkIn, CarbonInterface $checkOut, ?int $adults = null, ?int $children = null): Booking
    {
        $checkIn = CarbonImmutable::instance($checkIn)->startOfDay();
        $checkOut = CarbonImmutable::instance($checkOut)->startOfDay();

        if ($checkIn >= $checkOut) {
            throw new InvalidArgumentException('check_in must be before check_out.');
        }

        $booking = DB::transaction(function () use ($booking, $checkIn, $checkOut, $adults, $children): Booking {
            /** @var Booking $booking */
            $booking = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            $booking->load('rooms.roomType', 'rooms.ratePlan');

            // Decided from the row under lock, never from the instance the
            // caller handed in: that instance may predate a cancellation
            // that happened a second ago, and moving a cancelled stay
            // would put its nights back on the calendar as booked.
            $side = $booking->status->inventorySide();

            if ($side === 'none') {
                // Cancelled, no-show, checked out: there is no stay to move.
                throw new InvalidArgumentException("Booking {$booking->reference} is {$booking->status->value} and cannot be changed.");
            }

            $adults ??= $booking->adults;
            $children ??= $booking->children;
            $units = max(1, $booking->rooms->count());
            $roomType = $booking->rooms->first()?->roomType;

            if ($roomType === null) {
                throw new InvalidArgumentException("Booking {$booking->reference} has no room to move.");
            }

            $nights = (int) $checkIn->diffInDays($checkOut);
            $oldDates = $this->nightDates($booking->check_in, $booking->check_out);
            $newDates = $this->nightDates($checkIn, $checkOut);

            $leaving = array_values(array_diff($oldDates, $newDates));
            $gaining = array_values(array_diff($newDates, $oldDates));

            // Every affected night locked before anything moves — in date
            // order, the same order place() locks in, so two desks moving
            // two stays cannot deadlock each other.
            $affected = array_values(array_unique(array_merge($leaving, $gaining)));
            sort($affected);

            $rows = $affected === [] ? collect() : Availability::query()
                ->where('room_type_id', $roomType->id)
                ->whereIn('date', $affected)
                ->lockForUpdate()
                ->get()
                ->keyBy(static fn (Availability $row): string => $row->date->toDateString());

            foreach ($gaining as $date) {
                $row = $rows->get($date);

                if ($row === null || $row->closed || $row->unitsLeft() < $units) {
                    // The transaction rolls everything back: the stay is
                    // exactly as it was, and the desk is told which night.
                    throw new NoAvailabilityException($date);
                }
            }

            // Release what the stay leaves.
            foreach ($leaving as $date) {
                $row = $rows->get($date);

                if ($row !== null) {
                    $row->update([$side => max(0, $row->{$side} - $units)]);
                }

                // Deleted, not stamped as released. A hold row is how the
                // engine knows which nights a booking occupies: left behind
                // for a night the stay no longer covers, it made a later
                // cancellation "free" that night a second time — out from
                // under whoever had booked it since.
                $booking->holds()->where('date', $date)->delete();
            }

            // Take what it gains, on the same side it already occupies.
            $expiresAt = now()->addMinutes((int) config('doba.booking.hold_minutes'));

            foreach ($gaining as $date) {
                /** @var Availability $row */
                $row = $rows->get($date);
                $row->update([$side => $row->{$side} + $units]);

                $booking->holds()->create([
                    'session_id' => null,
                    'room_type_id' => $roomType->id,
                    'date' => $date,
                    'units' => $units,
                    'expires_at' => $expiresAt,
                    // A confirmed stay's holds are already released — they
                    // are the audit trail, not live inventory (§6).
                    'released_at' => $side === 'booked' ? now() : null,
                ]);
            }

            // Re-price the whole stay: the nights it keeps may be priced
            // differently than the nights it had, and the rate plan's
            // adjustment applies to each night the same way place() did.
            $subtotal = 0;

            [$unitAdults, $unitChildren] = RoomType::partyPerUnit($adults, $children, $units);
            $surcharge = $roomType->occupancySurcharge($unitAdults, $unitChildren);

            foreach ($booking->rooms as $room) {
                $perUnit = 0;
                // What this room was paying for its extra people before.
                $surchargeBefore = $roomType->occupancySurcharge((int) $room->adults, (int) $room->children);

                // A night the stay keeps keeps the price it was sold at:
                // the guest agreed to it, and adding a child to the party
                // is not a reason to re-quote Tuesday. Only a night the
                // stay gains is priced fresh.
                $sold = $room->nights()->get()->mapWithKeys(
                    static fn ($night): array => [CarbonImmutable::parse((string) $night->date)->toDateString() => (int) $night->price]
                );

                $room->nights()->delete();

                foreach ($newDates as $date) {
                    $price = $sold->get($date);

                    if ($price === null) {
                        $price = $this->rates->nightlyPrice($roomType, CarbonImmutable::parse($date), Availability::query()
                            ->where('room_type_id', $roomType->id)->where('date', $date)->first());

                        if ($price === null) {
                            throw new NoAvailabilityException($date);
                        }

                        $price = ($room->ratePlan?->adjust($price) ?? $price) + $surcharge;
                    } else {
                        // Kept at its price — but a party that grew or
                        // shrank changes what the extra people pay.
                        $price += $surcharge - $surchargeBefore;
                    }

                    $room->nights()->create(['date' => $date, 'price' => $price]);
                    $perUnit += $price;
                }

                $room->forceFill([
                    'price_total' => $perUnit,
                    'adults' => (int) ceil($adults / $units),
                    'children' => (int) floor($children / $units),
                ])->save();

                $subtotal += $perUnit;
            }

            $cityTax = self::cityTax($adults, $children, $nights);

            // Breakfast per person per night is a different sum for four
            // nights than for two. The unit price stays the one agreed.
            foreach ($booking->extras()->get() as $bookingExtra) {
                $bookingExtra->forceFill([
                    'total' => $bookingExtra->unit_price
                        * $bookingExtra->applies_per->multiplier($nights, $adults + $children)
                        * max(1, $bookingExtra->quantity),
                ])->save();
            }

            $extras = (int) $booking->extras()->sum('total');

            // A door that somebody else holds on a night this stay has
            // just gained cannot stay assigned: two parties with one key
            // is the one thing the room plan exists to prevent. The desk
            // picks another; the booking page says so.
            foreach ($booking->rooms as $room) {
                if ($room->room_id === null) {
                    continue;
                }

                $taken = BookingRoom::query()
                    ->whereKeyNot($room->id)
                    ->where('room_id', $room->room_id)
                    ->whereHas('booking', function ($q) use ($checkIn, $checkOut): void {
                        $q->whereIn('status', [BookingStatus::Pending, BookingStatus::Confirmed, BookingStatus::CheckedIn])
                            ->where('check_in', '<', $checkOut->toDateString())
                            ->where('check_out', '>', $checkIn->toDateString());
                    })
                    ->exists();

                if ($taken) {
                    $room->forceFill(['room_id' => null])->save();
                }
            }
            // Per unit per stay, and the desk cannot change the unit count
            // here, so the cleaning fee is the one number that stays put.
            $total = $subtotal + $extras + $cityTax + $booking->cleaning_fee - $booking->discount_total;

            $booking->forceFill([
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'nights' => $nights,
                'adults' => $adults,
                'children' => $children,
                'subtotal' => $subtotal,
                'extras_total' => $extras,
                'city_tax' => $cityTax,
                'total' => $total,
                'balance_due' => $total - $booking->paid_amount,
                // The deposit was asked for once; it does not grow with
                // the stay, and cannot exceed what is now owed.
                'deposit_due' => min($booking->deposit_due, $total),
            ])->save();

            $this->recordHistory($booking, $booking->status, $booking->status, 'Stay changed at the desk: '.implode('–', [$checkIn->toDateString(), $checkOut->toDateString()]));

            return $booking->fresh();
        });

        app(Webhooks::class)->emit('booking.updated', $this->webhookPayload($booking));

        // The invoice the guest holds describes a stay that no longer
        // exists. It cannot be edited; it is reversed and reissued (§8).
        try {
            app(InvoiceBuilder::class)->reissue($booking);
        } catch (Throwable $e) {
            report($e);
        }

        return $booking->fresh() ?? $booking;
    }

    /**
     * The nights a stay occupies: every date from check-in up to but not
     * including check-out (§6).
     *
     * @return array<int,string>
     */
    protected function nightDates(CarbonInterface $checkIn, CarbonInterface $checkOut): array
    {
        $dates = [];
        $cursor = CarbonImmutable::instance($checkIn)->startOfDay();
        $end = CarbonImmutable::instance($checkOut)->startOfDay();

        while ($cursor < $end) {
            $dates[] = $cursor->toDateString();
            $cursor = $cursor->addDay();
        }

        return $dates;
    }

    /**
     * Move a booking through the state machine, diffing inventory sides.
     */
    public function transition(Booking $booking, BookingStatus $to, ?string $reason = null, ?int $userId = null): Booking
    {
        $from = $booking->status;

        $booking = DB::transaction(function () use ($booking, $to, $reason, $userId, &$from): Booking {
            // Re-read under the transaction so two staff members clicking
            // at once serialise instead of double-applying.
            $booking = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            $from = $booking->status;

            if (! $from->canTransitionTo($to)) {
                throw new InvalidArgumentException(
                    "Cannot transition booking {$booking->reference} from {$from->value} to {$to->value}."
                );
            }

            $this->applyInventoryDiff($booking, $from->inventorySide(), $to->inventorySide());

            $booking->status = $to;

            if ($to === BookingStatus::Confirmed) {
                $booking->confirmed_at = now();
            }

            // Stamped here rather than derived from the history: the desk
            // asks "who is in the house right now" on every page load.
            if ($to === BookingStatus::CheckedIn) {
                $booking->checked_in_at = CarbonImmutable::now();
            }

            if ($to === BookingStatus::CheckedOut) {
                $booking->checked_out_at = CarbonImmutable::now();

                // A stay counts once it has happened. It used to count on
                // confirmation, and never stopped counting: booking a
                // refundable night and cancelling it made a "returning
                // guest", with the discount that goes with the name.
                $booking->guest?->increment('stays_count');
                $booking->guest?->increment('total_spent', $booking->total);

                // The door goes on housekeeping's list the moment the
                // guest leaves it. Only clean turns dirty: a door that is
                // out_of_order has a bigger problem than the sheets.
                Room::query()
                    ->whereIn('id', $booking->rooms()->whereNotNull('room_id')->pluck('room_id'))
                    ->where('status', 'clean')
                    ->update(['status' => 'dirty']);
            }

            if ($to === BookingStatus::Cancelled) {
                $booking->cancelled_at = now();
                $booking->cancellation_reason = $reason;

                // What the guest is owed back, fixed at the one moment it
                // is not arguable. Every refund counts it down; until it
                // reaches zero the admin shows it and the hotel has been
                // told. And nothing further is owed TO the hotel.
                $booking->load('rooms');
                $booking->refund_due = $this->refundableAmount($booking);
                $booking->balance_due = 0;

                // Give the code's use back. An abandoned checkout must not
                // burn a redemption: a hundred expired holds would retire a
                // campaign for no reason the hotelier could ever see.
                $redemption = $booking->redemption()->whereNull('released_at')->first();

                if ($redemption !== null) {
                    $redemption->forceFill(['released_at' => now()])->save();
                    $redemption->promoCode?->decrement('usage_count');
                }
            }

            $booking->save();

            $this->recordHistory($booking, $from, $to, $reason, $userId);

            return $booking;
        }, attempts: 3);

        // Both of these run AFTER the transaction commits, never inside
        // it: a queued job picked up before the commit would find no
        // booking, and neither a mail nor an invoice failure may roll back
        // a confirmed, paid stay (§13).
        // Emitted after the commit, like the mail: a partner that reacts
        // by calling back must find the booking in the state we told them
        // about (§13).
        app(Webhooks::class)->emit(
            $to === BookingStatus::Cancelled ? 'booking.cancelled' : 'booking.updated',
            $this->webhookPayload($booking),
        );

        if ($booking->status === BookingStatus::Cancelled) {
            // A stay cancelled after invoicing leaves a document claiming
            // money nobody owes. It cannot be deleted; it is reversed, by
            // a credit note in the same series (§8).
            $invoice = $booking->invoice()->first();

            if ($invoice !== null) {
                app(InvoiceBuilder::class)->creditNote($invoice);
            }

            $this->afterCancellation($booking, $from, $userId);
        }

        if ($booking->status === BookingStatus::Confirmed) {
            $this->afterConfirmation($booking, $userId);
        }

        return $booking;
    }

    /**
     * The invoice and the mails that follow a confirmation. After the
     * commit, and each on its own feet: an invoice that cannot be issued
     * must not cost the guest their confirmation mail, and neither may
     * undo a stay that is already confirmed and paid.
     */
    protected function afterConfirmation(Booking $booking, ?int $userId): void
    {
        try {
            // First, so the mail can carry it.
            app(InvoiceBuilder::class)->issue($booking);
        } catch (Throwable $e) {
            report($e);
        }

        try {
            if ($booking->guest?->isMailable()) {
                Mail::to($booking->guest->email)->queue(new BookingConfirmed($booking->fresh() ?? $booking));
            }

            // The hotel hears about a booking it did not take itself. A
            // guest who books at eleven at night used to be discovered by
            // whoever opened the front desk next morning — or by nobody.
            if ($userId === null) {
                BookingNotice::notify($booking, BookingNotice::BOOKED);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** The reason the release job writes; reinstate() acts only on it. */
    public const HOLD_EXPIRED = 'Hold expired';

    /**
     * Bring back a booking that was released as unpaid — because the
     * payment has now arrived (§6, §8).
     *
     * The one way out of Cancelled, and deliberately not a transition:
     * the state machine has no such arrow because nothing else may take
     * it. A guest's bank holds them on its 3-D Secure page for longer
     * than the hold lasts; the release job cancels the booking; a minute
     * later the money lands. If every night is still free the stay is
     * simply theirs. If not, NoAvailabilityException tells the caller to
     * refund — never to confirm into a full house.
     *
     * @throws NoAvailabilityException when any night has been sold since
     */
    public function reinstate(Booking $booking, string $reason): Booking
    {
        $booking = DB::transaction(function () use ($booking, $reason): Booking {
            /** @var Booking $booking */
            $booking = Booking::query()->lockForUpdate()->findOrFail($booking->id);

            if ($booking->status !== BookingStatus::Cancelled
                || $booking->confirmed_at !== null
                || $booking->cancellation_reason !== self::HOLD_EXPIRED) {
                throw new InvalidArgumentException("Booking {$booking->reference} was not released as unpaid and cannot be reinstated.");
            }

            $nights = $booking->holds()->get()->groupBy(static fn (BookingHold $hold): string => $hold->date->toDateString());

            foreach ($nights as $date => $holds) {
                /** @var Availability|null $row */
                $row = Availability::query()
                    ->where('room_type_id', $holds->first()->room_type_id)
                    ->where('date', $date)
                    ->lockForUpdate()
                    ->first();

                $units = (int) $holds->sum('units');

                if ($row === null || $row->closed || $row->unitsLeft() < $units) {
                    throw new NoAvailabilityException((string) $date);
                }

                $row->update(['booked' => $row->booked + $units]);
            }

            $booking->forceFill([
                'status' => BookingStatus::Confirmed,
                'confirmed_at' => now(),
                'cancelled_at' => null,
                'cancellation_reason' => null,
                'refund_due' => 0,
                'balance_due' => max(0, $booking->total - $booking->paid_amount),
            ])->save();

            // The promo code's use was handed back when the hold lapsed.
            $redemption = $booking->redemption()->whereNotNull('released_at')->first();

            if ($redemption !== null) {
                $redemption->forceFill(['released_at' => null])->save();
                $redemption->promoCode?->increment('usage_count');
            }

            $this->recordHistory($booking, BookingStatus::Cancelled, BookingStatus::Confirmed, $reason);

            return $booking;
        }, attempts: 3);

        app(Webhooks::class)->emit('booking.updated', $this->webhookPayload($booking));

        $this->afterConfirmation($booking, null);

        return $booking;
    }

    /**
     * Money back where it needs no decision, and word to both sides.
     *
     * After the commit, and each part on its own: a mail server that is
     * down must not undo a cancellation the guest has already been shown.
     */
    protected function afterCancellation(Booking $booking, BookingStatus $from, ?int $userId): void
    {
        // An expired hold was never a stay: nothing was confirmed, so
        // there is nothing to confirm the end of. (The guest gets the
        // "finish your booking" reminder instead, where the hotel sends it.)
        if ($from === BookingStatus::Pending) {
            return;
        }

        $restored = 0;

        try {
            $restored = app(PaymentService::class)->settleCancellation($booking);
            $booking = $booking->fresh() ?? $booking;
        } catch (Throwable $e) {
            report($e);
        }

        try {
            if ($booking->guest?->isMailable()) {
                Mail::to($booking->guest->email)->queue(new BookingCancelled($booking, $restored));
            }

            // Not when the desk did it: they know.
            if ($userId === null) {
                BookingNotice::notify($booking, BookingNotice::CANCELLED, $restored);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * held → booked / held → none / booked → none, on locked rows.
     *
     * The held→booked path is what the late payment webhook rides (§6):
     * if the release command already freed the hold, inventory is
     * RE-ACQUIRED under the lock — never trusted to have survived. When it
     * is genuinely gone, NoAvailabilityException tells the caller to
     * refund, not to confirm.
     */
    protected function applyInventoryDiff(Booking $booking, string $from, string $to): void
    {
        if ($from === $to) {
            return;
        }

        // Group per night: multi-room bookings hold >1 unit per date.
        $holds = $booking->holds()->get()->groupBy(static fn (BookingHold $hold): string => $hold->date->toDateString());

        foreach ($holds as $date => $nightHolds) {
            /** @var Availability|null $row */
            $row = Availability::query()
                ->where('room_type_id', $nightHolds->first()->room_type_id)
                ->where('date', $date)
                ->lockForUpdate()
                ->first();

            $live = $nightHolds->whereNull('released_at');
            $liveUnits = (int) $live->sum('units');
            $totalUnits = (int) $nightHolds->sum('units');

            if ($row === null) {
                continue; // horizon has moved past this date; nothing to adjust
            }

            match (true) {
                // pending → confirmed: convert what is still held, re-acquire
                // what the release command already freed.
                $from === 'held' && $to === 'booked' => (function () use ($row, $liveUnits, $totalUnits, $date): void {
                    $reacquire = $totalUnits - $liveUnits;

                    if ($reacquire > 0 && $row->unitsLeft() < $reacquire) {
                        throw new NoAvailabilityException((string) $date);
                    }

                    $row->update([
                        'held' => $row->held - $liveUnits,
                        'booked' => $row->booked + $totalUnits,
                    ]);
                })(),

                // pending → cancelled: release only what is still counted.
                $from === 'held' && $to === 'none' => $row->update(['held' => $row->held - $liveUnits]),

                // confirmed/checked_in/… → cancelled.
                $from === 'booked' && $to === 'none' => $row->update(['booked' => max(0, $row->booked - $totalUnits)]),

                default => throw new InvalidArgumentException("No inventory path {$from} → {$to}."),
            };

            if ($live->isNotEmpty()) {
                BookingHold::query()
                    ->whereIn('id', $live->pluck('id'))
                    ->update(['released_at' => now()]);
            }
        }
    }

    /**
     * What is collected at booking (§8).
     *
     * @param  int  $roomPrice  the accommodation price after discounts, cleaning fee included, in minor units
     */
    public static function depositDue(int $roomPrice, int $cityTax): int
    {
        if (! (bool) config('doba.features.deposit_only', true)) {
            return $roomPrice + $cityTax;   // everything, now
        }

        $bps = max(0, min(10000, (int) config('doba.payment.deposit_bps', 10000)));

        return (int) round($roomPrice * $bps / 10000);
    }

    /**
     * What a returning guest gets off, in minor units.
     *
     * stays_count is incremented on confirmation, so at placement it is
     * exactly the number of stays completed BEFORE this one — no
     * off-by-one, and a first-timer whose booking is still pending has
     * not become a regular by sitting on the checkout page.
     */
    public static function loyaltyDiscount(Guest $guest, int $subtotal): int
    {
        $bps = (int) config('doba.loyalty.discount_bps', 0);
        $minStays = max(1, (int) config('doba.loyalty.min_stays', 1));

        if ($bps <= 0 || $guest->isAnonymised() || $guest->stays_count < $minStays) {
            return 0;
        }

        return (int) round($subtotal * $bps / 10000);
    }

    /**
     * The municipal visitor's tax for a stay, in minor units.
     */
    public static function cityTax(int $adults, int $children, int $nights): int
    {
        $rate = (int) config('doba.taxes.city_tax_per_person_night', 0);

        if ($rate <= 0) {
            return 0;
        }

        $people = $adults + (config('doba.taxes.city_tax_children_exempt', true) ? 0 : $children);

        return $rate * $people * $nights;
    }

    /**
     * @return Collection<int,Availability>
     */
    protected function lockNights(RoomType $roomType, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return Availability::query()
            ->where('room_type_id', $roomType->id)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('date')
            ->lockForUpdate()
            ->get();
    }

    protected function recordHistory(Booking $booking, ?BookingStatus $from, BookingStatus $to, ?string $reason = null, ?int $userId = null): void
    {
        $booking->statusHistory()->create([
            'from_status' => $from,
            'to_status' => $to,
            'user_id' => $userId,
            'reason' => $reason,
            'created_at' => now(),
        ]);
    }
}
