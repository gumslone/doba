<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Availability\AvailabilityService;
use App\Domain\Booking\BookingService;
use App\Domain\Booking\NoAvailabilityException;
use App\Domain\Booking\PromoCodeException;
use App\Domain\Guests\OnlineCheckIn;
use App\Domain\Invoicing\InvoiceRenderer;
use App\Domain\Payments\GatewayRegistry;
use App\Domain\Payments\PaymentService;
use App\Domain\Vouchers\VoucherException;
use App\Domain\Vouchers\VoucherService;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Http\Middleware\CaptureReferral;
use App\Http\Requests\StoreBookingRequest;
use App\Models\Booking;
use App\Models\BookingRegistration;
use App\Models\PromoCode;
use App\Models\Review;
use App\Models\RoomType;
use App\Support\Countries;
use App\Support\Hotel\HotelSettings;
use App\Support\Money;
use App\Support\Routing\Localization;
use App\Support\Seo\Seo;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * The guest funnel: search → checkout → hold → pay → confirmation.
 *
 * Every step is a thin layer over the domain services (§17's one rule).
 * Nothing here decides availability, price or status for itself — it
 * translates HTTP into calls on AvailabilityService, BookingService and
 * PaymentService and renders what comes back.
 *
 * The whole funnel is noindex: robots.txt already disallows it, but a
 * crawler that ignores robots and walks the checkout would manufacture
 * holds against real inventory.
 */
class BookingController extends Controller
{
    public function search(Request $request, AvailabilityService $availability, Seo $seo, HotelSettings $hotel): View
    {
        $stay = $this->stayFrom($request);

        // The funnel is noindex, so these alternates are not for crawlers —
        // they keep the header's language switcher working mid-booking,
        // carrying the chosen dates across the switch.
        $seo->title(__('booking.search_title'))
            ->description(__('booking.search_title').' · '.$hotel->name)
            ->noindex()
            ->alternates(Localization::alternates(
                'booking.search',
                $stay === null ? [] : $this->stayQuery($stay)
            ));

        $error = $stay === null
            ? null
            : $availability->validateStay($stay['check_in'], $stay['check_out']);

        $offers = ($stay !== null && $error === null)
            ? $availability->search($stay['check_in'], $stay['check_out'], $stay['adults'], $stay['children'])
            : [];

        if ($stay !== null && $stay['units'] > 1) {
            // Two rooms wanted: a category with one left is not an offer.
            $offers = array_values(array_filter($offers, static fn (array $o): bool => $o['units_left'] >= $stay['units']));
        }

        return view('booking.search', [
            'stay' => $stay,
            'error' => $error,
            'offers' => $offers,
            'hotel' => $hotel,
        ]);
    }

    public function checkout(Request $request, AvailabilityService $availability, Seo $seo): View|RedirectResponse
    {
        $stay = $this->stayFrom($request);
        $roomType = RoomType::query()->active()->find($request->integer('room_type'));

        if ($stay === null || $roomType === null) {
            return redirect(Localization::route('booking.search'));
        }

        $seo->title(__('booking.checkout_title'))
            ->noindex()
            ->alternates(Localization::alternates(
                'booking.checkout',
                $this->stayQuery($stay) + ['room_type' => $roomType->id]
            ));

        // Re-checked here, not trusted from the search page: the guest may
        // have sat on the results for an hour, and the funnel must never
        // offer a room the engine would refuse.
        if ($availability->validateStay($stay['check_in'], $stay['check_out']) !== null
            || ! $availability->isBookable($roomType, $stay['check_in'], $stay['check_out'], $stay['units'], $stay['adults'], $stay['children'])) {
            return redirect(Localization::route('booking.search', $this->stayQuery($stay)))
                ->with('booking_error', __('booking.error_gone'));
        }

        // Priced for the people who are coming, one unit's worth: a third
        // adult in a double pays the extra-person price.
        [$unitAdults, $unitChildren] = RoomType::partyPerUnit($stay['adults'], $stay['children'], $stay['units']);

        $plans = $availability->ratePlansFor($roomType, $stay['check_in'], $stay['check_out'], $unitAdults, $unitChildren);

        // The plan the guest picked on the room page, if it is still
        // eligible; otherwise the cheapest one. Never trust the query
        // string to name a plan the engine would refuse.
        //
        // old() first: a guest sent back with an error keeps the rate they
        // had chosen, and the total beside the button stays the right one.
        $wanted = (int) (old('rate_plan') ?? $request->integer('rate_plan'));
        $selected = collect($plans)->firstWhere('plan.id', $wanted) ?? ($plans[0] ?? null);

        return view('booking.checkout', [
            'stay' => $stay,
            'roomType' => $roomType,
            'plans' => $plans,
            'selected' => $selected,
            // Per room, times the rooms asked for: what the guest will pay.
            'total' => ($selected['total']
                ?? $availability->stayPrice($roomType, $stay['check_in'], $stay['check_out'], null, $unitAdults, $unitChildren)) * $stay['units'],
            // FEATURE_EXTRAS off: nothing to add, so the fieldset never
            // renders — the view already skips an empty list.
            'extras' => (bool) config('doba.features.extras') ? $roomType->availableExtras() : collect(),
        ]);
    }

    /**
     * Create the hold + pending booking, attach extras, and start payment.
     */
    public function store(
        StoreBookingRequest $request,
        BookingService $bookings,
        PaymentService $payments,
        AvailabilityService $availability,
    ): RedirectResponse {
        $validated = $request->validated();

        $stay = $this->stayFrom($request);
        $roomType = RoomType::query()->active()->findOrFail($validated['room_type']);

        if ($stay === null || $availability->validateStay($stay['check_in'], $stay['check_out']) !== null) {
            return redirect(Localization::route('booking.search'))
                ->with('booking_error', __('booking.error_range'));
        }

        // The same question the checkout page asked before it showed the
        // form — asked again, because the form is only a suggestion. A
        // POST written by hand used to skip all of it: one night in a flat
        // let for a week, sixteen people in a room for five, arrival on a
        // day closed to arrivals. place() checks only that units are free —
        // and still answers for that, with its own "just taken" message.
        if (! $availability->allowsStay($roomType, $stay['check_in'], $stay['check_out'], $stay['units'], $stay['adults'], $stay['children'])) {
            return redirect(Localization::route('booking.search', $this->stayQuery($stay)))
                ->with('booking_error', __('booking.error_gone'));
        }

        // Re-resolved server-side: a posted plan id is a request, not a
        // fact, and an ineligible plan must never set the price.
        $eligible = collect($availability->ratePlansFor($roomType, $stay['check_in'], $stay['check_out']));
        $ratePlan = $eligible->firstWhere('plan.id', (int) ($validated['rate_plan'] ?? 0))['plan'] ?? null;

        // Where the hotel sells rate plans, a booking is on one of them.
        // Leaving the field out used to book at the base price with no
        // cancellation terms at all — refundable for ever, even at a
        // hotel whose only rate is non-refundable.
        if ($ratePlan === null && $eligible->isNotEmpty()) {
            return redirect(Localization::route('booking.checkout', $this->stayQuery($stay) + ['room_type' => $roomType->id]))
                ->withInput()
                ->with('booking_error', __('booking.error_rate'));
        }

        // Same treatment as the rate plan: a posted code is a request, not
        // a discount. It is looked up here and re-validated under lock
        // inside place(), so nothing the browser sends decides a price.
        $promoCode = null;

        // A code typed into a hotel that does not offer codes is ignored,
        // not rejected: the field is hidden, so the only way it arrives
        // is a stale form or a script, and neither deserves an error page.
        if ((bool) config('doba.features.promo_codes') && ($code = trim((string) ($validated['promo_code'] ?? '')))) {
            $promoCode = PromoCode::findByCode($code);

            // Spelled out rather than ?? : a valid code returns null from
            // rejectionReason, and coalescing that into "not found" would
            // reject every good code ever typed.
            $rejection = $promoCode === null
                ? 'promo.error_invalid'
                : $promoCode->rejectionReason(
                    $stay['check_in'],
                    (int) $stay['check_in']->diffInDays($stay['check_out']),
                    null,   // not priced yet; place() checks the minimum
                    [$roomType->id],
                );

            if ($rejection !== null) {
                // Straight back to checkout with the reason and everything
                // they typed — a code that fails must not cost the guest
                // the form they just filled in.
                return redirect(Localization::route('booking.checkout', $this->stayQuery($stay) + ['room_type' => $roomType->id]))
                    ->withInput()
                    ->with('booking_error', __($rejection));
            }
        }

        try {
            $booking = $bookings->place(
                $roomType,
                $stay['check_in'],
                $stay['check_out'],
                [
                    'email' => $validated['email'],
                    'first_name' => $validated['first_name'],
                    'last_name' => $validated['last_name'],
                    'phone' => $validated['phone'] ?? null,
                    'country' => $validated['country'] ?? null,
                    'marketing_consent' => (bool) ($validated['marketing_consent'] ?? false),
                ],
                adults: $stay['adults'],
                children: $stay['children'],
                units: $stay['units'],
                sessionId: $request->session()->getId(),
                ratePlan: $ratePlan,
                promoCode: $promoCode,
                // The hotel's own site: the one place a returning guest
                // earns their discount (§7).
                applyLoyalty: true,
            );
        } catch (PromoCodeException $e) {
            // Used up between the guest typing it and finishing checkout.
            return redirect(Localization::route('booking.checkout', $this->stayQuery($stay) + ['room_type' => $roomType->id]))
                ->withInput()
                ->with('booking_error', __($e->reasonKey));
        } catch (NoAvailabilityException) {
            // Someone else took the last room while this guest typed.
            return redirect(Localization::route('booking.search', $this->stayQuery($stay)))
                ->with('booking_error', __('booking.error_just_taken'));
        }

        // Who sent this guest, if anyone did (§21). Stamped on the
        // booking so the channel-mix report can answer the only question
        // that decides whether a listing is worth keeping: did it bring
        // anybody? Without it the answer defaults to whoever argues
        // loudest.
        if ($referral = $request->session()->pull(CaptureReferral::SESSION_KEY)) {
            $booking->forceFill(['source' => 'ref:'.$referral])->save();
        }

        if ($notes = ($validated['guest_notes'] ?? null)) {
            $booking->forceFill(['guest_notes' => $notes])->save();
        }

        // An estimate, and stored as one. A guest who says 22:00 gets a
        // room held rather than a desk wondering at nine whether to resell
        // it.
        if ($arrival = ($validated['arrival_time'] ?? null)) {
            $booking->forceFill(['arrival_time' => $arrival])->save();
        }

        if ((bool) config('doba.features.extras') && ($extras = array_filter($validated['extras'] ?? []))) {
            $bookings->addExtras($booking, array_map('intval', $extras));
        }

        // The deposit is charged against the current total, so payment is
        // initiated only after extras have been added.
        $payments->initiate(GatewayRegistry::default(), $booking->refresh());

        return redirect(Localization::route('booking.pay', [
            'reference' => $booking->reference,
            'token' => $booking->manage_token,
        ]));
    }

    public function pay(string $reference, string $token, Seo $seo): View|RedirectResponse
    {
        $booking = $this->findByToken($reference, $token);

        $seo->title(__('booking.pay_title'))
            ->noindex()
            ->alternates(Localization::alternates('booking.pay', compact('reference', 'token')));

        // Nothing left to pay — a refresh after payment lands here.
        if ($booking->status !== BookingStatus::Pending) {
            return redirect(Localization::route('booking.confirmation', compact('reference', 'token')));
        }

        $payment = $booking->payments()->latest('id')->first();

        return view('booking.pay', [
            'booking' => $booking->load('rooms.roomType.translations', 'extras.extra.translations'),
            'payment' => $payment,
            'gateway' => GatewayRegistry::default()->name(),
            // Where the guest continues for gateways that redirect
            // (PayPal, LiqPay, Coinbase); null for Stripe/manual.
            'approvalUrl' => $payment?->payload['approval_url'] ?? null,
            'holdExpiresAt' => $booking->holds()->unreleased()->min('expires_at'),
        ]);
    }

    /**
     * Authorised by the manage token, like every other page about one
     * booking. It used to take the reference alone — and a reference is
     * PREFIX-YEAR-0001, 0002, 0003: every guest's email address, dates
     * and price, to anyone who could count.
     */
    public function confirmation(string $reference, string $token, Seo $seo, PaymentService $payments): View
    {
        $booking = $this->findByToken($reference, $token);

        $this->finishReturn($booking, $payments);
        $booking->refresh();

        $seo->title(__('booking.confirmation_title'))
            ->noindex()
            ->alternates(Localization::alternates('booking.confirmation', compact('reference', 'token')));

        return view('booking.confirmation', [
            'booking' => $booking->load('rooms.roomType.translations', 'extras.extra.translations', 'guest', 'invoice', 'registration'),
        ]);
    }

    /**
     * The guest's self-service view (§11): no login, authorised by the
     * 40-character manage_token in the URL.
     */
    public function manage(string $reference, string $token, Seo $seo): View
    {
        $seo->title(__('booking.manage_title'))
            ->noindex()
            ->alternates(Localization::alternates('booking.manage', compact('reference', 'token')));

        $booking = $this->findByToken($reference, $token);

        $this->finishReturn($booking, app(PaymentService::class));

        return view('booking.manage', [
            'booking' => $booking->refresh()
                ->load('rooms.roomType.translations', 'extras.extra.translations', 'guest', 'invoice'),
            'token' => $token,
        ]);
    }

    /**
     * The guest has come back from a provider's own page.
     *
     * For PayPal this is the moment the money is actually taken: the
     * order was only approved there. Nothing is credited for arriving —
     * only for a capture the provider confirms — and a provider that is
     * slow or down must not turn the guest's own booking page into an
     * error.
     */
    protected function finishReturn(Booking $booking, PaymentService $payments): void
    {
        $pending = $booking->payments()
            ->where('status', PaymentStatus::Pending)
            ->where('type', '!=', 'refund')
            ->latest('id')
            ->first();

        if ($pending === null) {
            return;
        }

        try {
            $payments->completeReturn($pending);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The guest's own copy of their invoice.
     *
     * Gated by the same manage token as the rest of this page — the PDF
     * carries their name and address, so it can never be served from a
     * public disk or a guessable URL.
     */
    /**
     * The credit note, gated exactly like the invoice it reverses.
     */
    public function creditNote(string $reference, string $token, InvoiceRenderer $renderer): Response
    {
        $note = $this->findByToken($reference, $token)->creditNote;

        if ($note === null) {
            throw new NotFoundHttpException('No credit note has been issued for this booking.');
        }

        return response($renderer->render($note), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$note->number.'.pdf"',
        ]);
    }

    public function invoice(string $reference, string $token, InvoiceRenderer $renderer): Response
    {
        $invoice = $this->findByToken($reference, $token)->invoice;

        if ($invoice === null) {
            throw new NotFoundHttpException('No invoice has been issued for this booking.');
        }

        if ($invoice->pdf_path === null || ! Storage::disk('local')->exists($invoice->pdf_path)) {
            $renderer->store($invoice);
            $invoice->refresh();
        }

        return response(Storage::disk('local')->get($invoice->pdf_path), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$invoice->number.'.pdf"',
            // Never let a shared proxy keep a copy of somebody's invoice.
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Ask for a later checkout.
     *
     * Recorded as a request, never applied: late checkout depends on who
     * is arriving that afternoon, and a form that simply granted it would
     * be promising a room the hotel may have already sold.
     */
    /**
     * The guest settles what is still owed, from the manage page (§8).
     *
     * POST creates the payment intent, GET renders it — in that order
     * and never the other way round, because a crawler walking GET links
     * must not be able to manufacture intents at the gateway.
     */
    public function startBalancePayment(string $reference, string $token, PaymentService $payments): RedirectResponse
    {
        $booking = $this->findByToken($reference, $token);
        $manage = Localization::route('booking.manage', compact('reference', 'token'));

        try {
            $payments->initiateBalance(GatewayRegistry::default(), $booking);
        } catch (InvalidArgumentException) {
            // Already settled, cancelled meanwhile, or a desk-only
            // gateway: the manage page states the current truth.
            return redirect($manage)->with('booking_error', __('booking.error_balance_unpayable'));
        }

        return redirect(Localization::route('booking.balance', compact('reference', 'token')));
    }

    public function payBalance(string $reference, string $token, Seo $seo): View|RedirectResponse
    {
        $booking = $this->findByToken($reference, $token);

        $seo->title(__('booking.balance_title'))
            ->noindex()
            ->alternates(Localization::alternates('booking.balance', compact('reference', 'token')));

        $payment = $booking->payments()
            ->where('type', 'balance')
            ->where('status', PaymentStatus::Pending)
            ->latest('id')
            ->first();

        // Nothing owed, or nothing initiated: the manage page is the
        // honest place to stand. A refresh after paying lands here too,
        // once the webhook has credited the money.
        if ($booking->balance_due <= 0 || $payment === null) {
            return redirect(Localization::route('booking.manage', compact('reference', 'token')));
        }

        return view('booking.pay-balance', [
            'booking' => $booking->load('rooms.roomType.translations', 'guest'),
            'token' => $token,
            'payment' => $payment,
            'gateway' => $payment->gateway,
            'approvalUrl' => $payment->payload['approval_url'] ?? null,
        ]);
    }

    /**
     * The guest reviews their stay (§5, FEATURE_REVIEWS).
     *
     * Reachable only through the manage token and only once the stay is
     * over — which is what makes every review on this site verified: it
     * cannot be written by anyone who did not sleep here, and it cannot
     * be written about a night that has not happened yet.
     */
    public function storeReview(Request $request, string $reference, string $token): RedirectResponse
    {
        abort_unless((bool) config('doba.features.reviews'), 404);

        $booking = $this->findByToken($reference, $token);
        $manage = Localization::route('booking.manage', compact('reference', 'token'));

        if (! $booking->canBeReviewed()) {
            return redirect($manage)->with('booking_error', __('booking.review_not_yet'));
        }

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'title' => ['nullable', 'string', 'max:120'],
            'body' => ['required', 'string', 'min:20', 'max:4000'],
        ]);

        Review::create([
            'booking_id' => $booking->id,
            'guest_id' => $booking->guest_id,
            'rating' => (int) $validated['rating'],
            'title' => $validated['title'] ?? null,
            'body' => $validated['body'],
            // The language they wrote in, not the page they stood on.
            'locale' => $booking->locale,
        ]);

        return redirect($manage)->with('booking_notice', __('booking.review_thanks'));
    }

    /**
     * Online check-in (§12): the registration form, before arrival.
     */
    public function checkIn(string $reference, string $token, Seo $seo): View|RedirectResponse
    {
        $booking = $this->findByToken($reference, $token)->load('guest', 'registration');

        if (! OnlineCheckIn::isOpen($booking)) {
            return redirect(Localization::route('booking.manage', compact('reference', 'token')));
        }

        $seo->title(__('checkin.title'))->noindex();

        return view('booking.checkin', [
            'booking' => $booking,
            'token' => $token,
            'people' => max(1, $booking->adults + $booking->children),
            'party' => $booking->registration->party ?? [],
            'documents' => (string) config('doba.checkin.require_document', 'foreign'),
        ]);
    }

    public function storeCheckIn(Request $request, string $reference, string $token): RedirectResponse
    {
        $booking = $this->findByToken($reference, $token)->load('guest');
        $back = Localization::route('booking.manage', compact('reference', 'token'));

        if (! OnlineCheckIn::isOpen($booking)) {
            return redirect($back);
        }

        $people = max(1, $booking->adults + $booking->children);
        $codes = array_keys(Countries::names());

        $validated = $request->validate([
            'party' => ['required', 'array', 'size:'.$people],
            'party.*.first_name' => ['required', 'string', 'max:80'],
            'party.*.last_name' => ['required', 'string', 'max:80'],
            'party.*.date_of_birth' => ['required', 'date', 'before_or_equal:today', 'after:1900-01-01'],
            'party.*.nationality' => ['required', Rule::in($codes)],
            'party.0.street' => ['required', 'string', 'max:160'],
            'party.0.postal_code' => ['required', 'string', 'max:20'],
            'party.0.city' => ['required', 'string', 'max:120'],
            'party.0.country' => ['required', Rule::in($codes)],
            'party.*.document_type' => ['nullable', Rule::in(['passport', 'id_card', 'other'])],
            'party.*.document_number' => ['nullable', 'string', 'max:40'],
            'arrival_time' => ['nullable', 'date_format:H:i'],
        ]);

        $party = [];

        foreach (array_values($validated['party']) as $i => $person) {
            if (OnlineCheckIn::needsDocument($person['nationality']) && (empty($person['document_type']) || empty($person['document_number']))) {
                return back()->withInput()->withErrors(["party.$i.document_number" => __('checkin.error_document')]);
            }

            // Every key, in a fixed order, whatever the form sent: the
            // printed form reads this years later.
            $party[] = array_map(
                static fn (string $key): ?string => isset($person[$key]) && $person[$key] !== '' ? trim((string) $person[$key]) : null,
                array_combine(BookingRegistration::FIELDS, BookingRegistration::FIELDS),
            );
        }

        BookingRegistration::query()->updateOrCreate(['booking_id' => $booking->id], [
            'party' => $party,
            'submitted_at' => CarbonImmutable::now(),
            'ip_address' => $request->ip(),
        ]);

        if (($validated['arrival_time'] ?? null) !== null) {
            $booking->forceFill(['arrival_time' => $validated['arrival_time']])->save();
        }

        return redirect($back)->with('booking_notice', __('checkin.saved'));
    }

    /**
     * Pay with a gift voucher (§8): as much of it as the booking still owes.
     */
    public function redeemVoucher(Request $request, string $reference, string $token, VoucherService $vouchers): RedirectResponse
    {
        $booking = $this->findByToken($reference, $token);
        $validated = $request->validate(['voucher_code' => ['required', 'string', 'max:40']]);
        $back = Localization::route('booking.manage', compact('reference', 'token'));

        try {
            $redemption = $vouchers->redeem($validated['voucher_code'], $booking);
        } catch (VoucherException $e) {
            return redirect($back)->with('booking_error', __($e->getMessage()));
        }

        $left = (int) $redemption->voucher()->value('balance');

        return redirect($back)->with('voucher_redeemed', trim(
            __('vouchers.redeemed', ['amount' => Money::format($redemption->amount, $booking->currency)])
            .' '.($left > 0 ? __('vouchers.remaining', ['amount' => Money::format($left, $booking->currency)]) : '')
        ));
    }

    public function requestLateCheckout(Request $request, string $reference, string $token): RedirectResponse
    {
        $validated = $request->validate([
            'requested_checkout_time' => ['required', 'date_format:H:i'],
        ]);

        $booking = $this->findByToken($reference, $token);
        $url = Localization::route('booking.manage', compact('reference', 'token'));

        if (in_array($booking->status, [BookingStatus::Cancelled, BookingStatus::CheckedOut, BookingStatus::NoShow], true)) {
            return redirect($url)->with('booking_error', __('booking.error_not_changeable'));
        }

        if ($validated['requested_checkout_time'] <= (string) config('doba.checkout_until', '11:00')) {
            return redirect($url)->with('booking_error', __('booking.late_checkout_not_later'));
        }

        $booking->forceFill(['requested_checkout_time' => $validated['requested_checkout_time']])->save();

        return redirect($url)->with('booking_requested', true);
    }

    public function cancel(string $reference, string $token, BookingService $bookings): RedirectResponse
    {
        $booking = $this->findByToken($reference, $token);

        if (! $booking->status->guestMayCancel()) {
            return redirect(Localization::route('booking.manage', compact('reference', 'token')))
                ->with('booking_error', __('booking.error_not_cancellable'));
        }

        $bookings->transition($booking, BookingStatus::Cancelled, 'Cancelled by the guest');

        return redirect(Localization::route('booking.manage', compact('reference', 'token')))
            ->with('booking_cancelled', true);
    }

    protected function findByReference(string $reference): Booking
    {
        return Booking::query()->where('reference', $reference)->first()
            ?? throw new NotFoundHttpException("No booking [{$reference}].");
    }

    /**
     * Constant-time token comparison: the manage link is the only thing
     * standing between a guessed reference and someone else's booking.
     */
    protected function findByToken(string $reference, string $token): Booking
    {
        $booking = $this->findByReference($reference);

        if (! hash_equals($booking->manage_token, $token)) {
            throw new NotFoundHttpException('Invalid manage token.');
        }

        return $booking;
    }

    /**
     * @return array{check_in:CarbonImmutable,check_out:CarbonImmutable,adults:int,children:int,units:int}|null
     */
    protected function stayFrom(Request $request): ?array
    {
        // query() and a type check, not string(): a crawler's
        // `check_in[]=…` is an array, and turning one into a string was an
        // error page instead of an empty search.
        $checkIn = $request->input('check_in');
        $checkOut = $request->input('check_out');

        if (! is_string($checkIn) || ! is_string($checkOut)) {
            return null;
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $checkIn) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $checkOut)) {
            return null;
        }

        return [
            'check_in' => CarbonImmutable::parse($checkIn)->startOfDay(),
            'check_out' => CarbonImmutable::parse($checkOut)->startOfDay(),
            'adults' => max(1, min(20, self::whole($request->input('adults'), 2))),
            'children' => max(0, min(20, self::whole($request->input('children'), 0))),
            // A family wanting two rooms books once, not twice. Capped
            // low: a party needing six rooms is a group enquiry, not a
            // checkout form.
            'units' => max(1, min(5, self::whole($request->input('units'), 1))),
        ];
    }

    /** A whole number out of whatever a query string held. */
    protected static function whole(mixed $value, int $default): int
    {
        return is_scalar($value) && is_numeric($value) ? (int) $value : $default;
    }

    /**
     * @param  array{check_in:CarbonImmutable,check_out:CarbonImmutable,adults:int,children:int,units:int}  $stay
     * @return array<string,string|int>
     */
    protected function stayQuery(array $stay): array
    {
        return array_filter([
            'check_in' => $stay['check_in']->toDateString(),
            'check_out' => $stay['check_out']->toDateString(),
            'adults' => $stay['adults'],
            'children' => $stay['children'],
            // Only when it matters, so every single-room URL stays exactly
            // what it was before rooms could be counted.
            'units' => $stay['units'] > 1 ? $stay['units'] : null,
        ], static fn ($v): bool => $v !== null);
    }
}
