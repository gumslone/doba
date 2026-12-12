<?php

declare(strict_types=1);

use App\Domain\Booking\BookingService;
use App\Domain\Booking\NoAvailabilityException;
use App\Enums\BookingStatus;
use App\Models\Availability;
use App\Models\Booking;
use App\Models\Extra;
use App\Models\Invoice;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Bookings the desk makes and changes (§12).
 */
function deskRoom(int $units = 2): RoomType
{
    $roomType = RoomType::query()->firstOr(fn () => RoomType::create([
        'code' => 'DBL', 'base_occupancy' => 2, 'max_occupancy' => 3,
        'max_adults' => 3, 'max_children' => 2,
        'default_rate' => 10000, 'total_units' => $units,
    ]));

    foreach (range(0, 30) as $i) {
        Availability::firstOrCreate(
            ['room_type_id' => $roomType->id, 'date' => CarbonImmutable::today(config('doba.timezone'))->addDays($i)->toDateString()],
            ['allotment' => $units],
        );
    }

    return $roomType;
}

function deskNight(string $date): Availability
{
    return Availability::query()->where('date', $date)->sole();
}

beforeEach(function (): void {
    $this->admin = User::factory()->create();
    $this->today = CarbonImmutable::today(config('doba.timezone'));
});

it('takes a phone booking at the desk, confirmed, through the same engine', function (): void {
    deskRoom();

    $this->actingAs($this->admin)->post('/admin/bookings', [
        'room_type_id' => RoomType::sole()->id,
        'check_in' => $this->today->addDays(3)->toDateString(),
        'check_out' => $this->today->addDays(5)->toDateString(),
        'adults' => 2,
        'first_name' => 'Anna', 'last_name' => 'Kowalska',
        'phone' => '+48 600 000 000',
        'source' => 'phone',
        'internal_notes' => 'Wants a quiet room.',
        'confirm' => '1',
    ])->assertRedirect();

    $booking = Booking::sole();

    // Booked, not held: a promise made on the phone is a promise.
    expect($booking->status)->toBe(BookingStatus::Confirmed)
        ->and($booking->source)->toBe('phone')
        ->and($booking->internal_notes)->toBe('Wants a quiet room.')
        ->and($booking->total)->toBe(20000)
        ->and(deskNight($this->today->addDays(3)->toDateString())->booked)->toBe(1)
        // No email given: one was minted that can never receive anything.
        ->and($booking->guest->email)->toEndWith('@no-email.invalid');
});

it('refuses a desk booking the calendar cannot take, saying which night', function (): void {
    deskRoom(units: 1);
    $room = RoomType::sole();

    // The one unit is sold for night +4.
    app(BookingService::class)->place($room, $this->today->addDays(4), $this->today->addDays(5),
        ['email' => 'x@example.com', 'first_name' => 'X', 'last_name' => 'Y'], adults: 2);

    $this->actingAs($this->admin)->post('/admin/bookings', [
        'room_type_id' => $room->id,
        'check_in' => $this->today->addDays(3)->toDateString(),
        'check_out' => $this->today->addDays(6)->toDateString(),
        'adults' => 2, 'first_name' => 'A', 'last_name' => 'B', 'source' => 'phone',
    ])->assertSessionHasErrors('check_in');

    expect(Booking::query()->count())->toBe(1);
});

it('moves a stay to new dates, releasing and taking nights under lock', function (): void {
    config()->set('doba.taxes.city_tax_per_person_night', 100);
    $room = deskRoom();

    $booking = app(BookingService::class)->place($room, $this->today->addDays(3), $this->today->addDays(5),
        ['email' => 'a@example.com', 'first_name' => 'A', 'last_name' => 'B'], adults: 2);
    app(BookingService::class)->transition($booking, BookingStatus::Confirmed, 'test');

    // Shift a day later and a night longer: +3..+5 becomes +4..+7.
    $moved = app(BookingService::class)->changeStay($booking, $this->today->addDays(4), $this->today->addDays(7));

    expect($moved->check_in->toDateString())->toBe($this->today->addDays(4)->toDateString())
        ->and($moved->nights)->toBe(3)
        // Night +3 released, +4 kept, +5 and +6 taken.
        ->and(deskNight($this->today->addDays(3)->toDateString())->booked)->toBe(0)
        ->and(deskNight($this->today->addDays(4)->toDateString())->booked)->toBe(1)
        ->and(deskNight($this->today->addDays(6)->toDateString())->booked)->toBe(1)
        // Re-priced for three nights, tax for two adults × three nights.
        ->and($moved->subtotal)->toBe(30000)
        ->and($moved->city_tax)->toBe(600)
        ->and($moved->total)->toBe(30600)
        ->and($moved->rooms->first()->nights()->count())->toBe(3);
});

it('changes nothing at all when a gained night is sold out', function (): void {
    $room = deskRoom(units: 1);

    $booking = app(BookingService::class)->place($room, $this->today->addDays(3), $this->today->addDays(5),
        ['email' => 'a@example.com', 'first_name' => 'A', 'last_name' => 'B'], adults: 2);
    app(BookingService::class)->transition($booking, BookingStatus::Confirmed, 'test');

    // Somebody else holds night +6.
    app(BookingService::class)->place($room, $this->today->addDays(6), $this->today->addDays(7),
        ['email' => 'b@example.com', 'first_name' => 'B', 'last_name' => 'C'], adults: 2);

    expect(fn () => app(BookingService::class)->changeStay($booking, $this->today->addDays(4), $this->today->addDays(7)))
        ->toThrow(NoAvailabilityException::class);

    // The transaction rolled everything back: the stay is exactly as it
    // was, night +3 still booked, nothing released halfway.
    $fresh = $booking->fresh();

    expect($fresh->check_in->toDateString())->toBe($this->today->addDays(3)->toDateString())
        ->and($fresh->total)->toBe(20000)
        ->and(deskNight($this->today->addDays(3)->toDateString())->booked)->toBe(1)
        ->and(deskNight($this->today->addDays(4)->toDateString())->booked)->toBe(1);
});

it('refuses to move a stay that has ended or was cancelled', function (): void {
    $room = deskRoom();

    $booking = app(BookingService::class)->place($room, $this->today->addDays(3), $this->today->addDays(5),
        ['email' => 'a@example.com', 'first_name' => 'A', 'last_name' => 'B'], adults: 2);
    app(BookingService::class)->transition($booking, BookingStatus::Cancelled, 'test');

    expect(fn () => app(BookingService::class)->changeStay($booking, $this->today->addDays(4), $this->today->addDays(6)))
        ->toThrow(InvalidArgumentException::class);
});

it('edits from the desk page and keeps notes when only notes change', function (): void {
    $room = deskRoom();

    $booking = app(BookingService::class)->place($room, $this->today->addDays(3), $this->today->addDays(5),
        ['email' => 'a@example.com', 'first_name' => 'A', 'last_name' => 'B'], adults: 2);
    app(BookingService::class)->transition($booking, BookingStatus::Confirmed, 'test');

    $this->actingAs($this->admin)->get('/admin/bookings/'.$booking->id.'/edit')->assertOk()->assertSee($booking->reference);

    $this->actingAs($this->admin)->put('/admin/bookings/'.$booking->id, [
        'check_in' => $this->today->addDays(3)->toDateString(),
        'check_out' => $this->today->addDays(5)->toDateString(),
        'adults' => 2, 'children' => 0,
        'arrival_time' => '18:30',
        'guest_notes' => 'Late arrival',
        'internal_notes' => 'VIP',
    ])->assertSessionHas('saved');

    $fresh = $booking->fresh();

    expect($fresh->arrival_time)->toBe('18:30')
        ->and($fresh->internal_notes)->toBe('VIP')
        ->and($fresh->total)->toBe(20000);
});

it('keeps desk bookings behind the admin session', function (): void {
    deskRoom();

    $this->get('/admin/bookings/create')->assertRedirect('/admin/login');
    $this->post('/admin/bookings', [])->assertRedirect('/admin/login');
});

/** A confirmed desk stay on the shared room type, `$from` days out. */
function movedStay(int $from, int $nights, string $email): Booking
{
    $today = CarbonImmutable::today(config('doba.timezone'));

    $booking = app(BookingService::class)->place(
        deskRoom(), $today->addDays($from), $today->addDays($from + $nights),
        ['email' => $email, 'first_name' => 'Mona', 'last_name' => 'Moved'], adults: 2,
    );

    return app(BookingService::class)->transition($booking, BookingStatus::Confirmed, 'test')->fresh();
}

it('does not free another guest\'s night when a moved stay is later cancelled', function (): void {
    $service = app(BookingService::class);

    // A: nights 10–13 on a two-unit type, then shortened to 10–11.
    $a = movedStay(10, 4, 'a@example.com');
    $a = $service->changeStay($a, $this->today->addDays(10), $this->today->addDays(12));

    // B and C fill nights 12 and 13.
    movedStay(12, 2, 'b@example.com');
    movedStay(12, 2, 'c@example.com');

    $night = $this->today->addDays(12)->toDateString();
    expect(deskNight($night)->booked)->toBe(2);

    // A cancels. The hold rows it had left behind on 12 and 13 used to be
    // read as "this stay occupies those nights", and released them again:
    // a full house with one room back on sale.
    $service->transition($a, BookingStatus::Cancelled, 'test');

    expect(deskNight($night)->booked)->toBe(2)
        ->and(deskNight($this->today->addDays(13)->toDateString())->booked)->toBe(2)
        ->and(deskNight($this->today->addDays(10)->toDateString())->booked)->toBe(0)
        ->and($a->holds()->pluck('date')->map(fn ($d) => (string) substr((string) $d, 0, 10))->sort()->values()->all())
        ->toBe([$this->today->addDays(10)->toDateString(), $this->today->addDays(11)->toDateString()]);
});

it('keeps the price of the nights a stay keeps, and prices only the ones it gains', function (): void {
    $service = app(BookingService::class);
    $booking = movedStay(15, 2, 'price@example.com');

    // The rate goes up after the guest booked.
    deskRoom()->update(['default_rate' => 15000]);

    $changed = $service->changeStay($booking, $this->today->addDays(15), $this->today->addDays(18), adults: 2, children: 1);

    // Two nights at the 100.00 they agreed to, one new night at 150.00.
    expect($changed->subtotal)->toBe(10000 + 10000 + 15000)
        ->and($changed->children)->toBe(1);
});

it('re-adds up per-night extras, replaces the invoice and frees a door somebody else holds', function (): void {
    $service = app(BookingService::class);
    $breakfast = Extra::create(['code' => 'BRK', 'price' => 1500, 'applies_per' => 'person_night', 'tax_rate' => 700, 'max_quantity' => 1, 'is_active' => true]);

    // Booked with breakfast, as the checkout does it: extras, then confirmed.
    $booking = $service->place(deskRoom(), $this->today->addDays(20), $this->today->addDays(22),
        ['email' => 'extras@example.com', 'first_name' => 'Mona', 'last_name' => 'Moved'], adults: 2);
    $service->addExtras($booking, [$breakfast->id => 1]);
    $booking = $service->transition($booking->fresh(), BookingStatus::Confirmed, 'test')->fresh();

    expect($booking->invoice->gross_total)->toBe(20000 + 6000);

    // Door 201 is theirs for nights 20–21; another stay holds it for 22–23.
    $door = Room::create(['room_type_id' => deskRoom()->id, 'number' => '201']);
    $booking->rooms()->update(['room_id' => $door->id]);
    $other = movedStay(22, 2, 'next@example.com');
    $other->rooms()->update(['room_id' => $door->id]);

    $this->actingAs($this->admin)->put("/admin/bookings/{$booking->id}", [
        'check_in' => $this->today->addDays(20)->toDateString(),
        'check_out' => $this->today->addDays(24)->toDateString(),
        'adults' => 2, 'children' => 0,
    ])->assertSessionHas('saved', __('admin.booking_saved').' '.__('admin.booking_door_released'));

    $booking->refresh();

    // Breakfast for two, four mornings — not the two it was booked for.
    expect($booking->extras_total)->toBe(1500 * 2 * 4)
        ->and($booking->total)->toBe(40000 + 12000)
        // One key, one party.
        ->and($booking->rooms()->first()->room_id)->toBeNull()
        ->and($other->rooms()->first()->room_id)->toBe($door->id);

    // The invoice the guest holds described a stay that no longer exists:
    // reversed, and a new one in the same series says what the booking says.
    $invoices = Invoice::query()->where('booking_id', $booking->id)->orderBy('id')->get();

    expect($invoices->pluck('kind')->all())->toBe(['invoice', 'credit_note', 'invoice'])
        ->and($invoices[1]->gross_total)->toBe(-26000)
        ->and($invoices[2]->gross_total)->toBe($booking->total)
        ->and($booking->invoice->id)->toBe($invoices[2]->id);
});

it('finds a booking by its reference, the guest\'s name or their email', function (): void {
    $anna = movedStay(5, 2, 'anna.kowalska@example.com');
    $other = movedStay(9, 2, 'someone.else@example.com');

    $list = fn (array $query) => $this->actingAs($this->admin)->get('/admin/bookings?'.http_build_query($query))->assertOk();

    // A caller reads out their reference: there used to be nowhere to type it.
    $list(['q' => $anna->reference])->assertSee($anna->reference)->assertDontSee($other->reference);
    $list(['q' => 'kowalska'])->assertSee($anna->reference)->assertDontSee($other->reference);
    $list(['q' => 'Moved'])->assertSee($anna->reference)->assertSee($other->reference);
    $list(['q' => '100%_'])->assertSee(__('admin.bookings_none'));

    // And the list nobody could make: guests the hotel still owes.
    $other->forceFill(['status' => 'cancelled', 'refund_due' => 20000])->save();

    $list(['status' => 'refund'])->assertSee($other->reference)->assertDontSee($anna->reference);
    $list(['status' => 'confirmed'])->assertSee($anna->reference)->assertDontSee($other->reference);

    auth()->logout();
    $this->get('/admin/bookings')->assertRedirect('/admin/login');
});
