<?php

declare(strict_types=1);

use App\Domain\Pricing\RateResolver;
use App\Enums\Role;
use App\Models\RoomType;
use App\Models\Season;
use App\Models\SeasonRate;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Seasons (§5, §7): somewhere to write the prices the rate engine has
 * always been able to read.
 */
function seasonRoom(string $code = 'DBL', int $rate = 10000): RoomType
{
    $roomType = RoomType::create([
        'code' => $code,
        'base_occupancy' => 2,
        'max_occupancy' => 2,
        'default_rate' => $rate,
        'total_units' => 4,
    ]);

    $roomType->translations()->create(['locale' => 'en', 'slug' => strtolower($code), 'name' => $code.' room']);

    return $roomType;
}

beforeEach(function (): void {
    $this->owner = User::factory()->create();
    $this->room = seasonRoom();
    // 2027-07-05 is a Monday.
    $this->monday = CarbonImmutable::parse('2027-07-05');
});

it('keeps seasons behind the login, and away from the desk', function (): void {
    $this->get('/admin/seasons')->assertRedirect('/admin/login');

    $reception = User::factory()->create();
    $reception->forceFill(['role' => Role::Reception])->save();

    $this->actingAs($reception)->get('/admin/seasons')->assertRedirect('/admin/front-desk');
    $this->actingAs($reception)->post('/admin/seasons', [])->assertForbidden();
});

it('creates a season and goes straight to its prices', function (): void {
    $this->actingAs($this->owner)->get('/admin/seasons')->assertOk()->assertSee(__('admin.seasons_none'));

    $this->actingAs($this->owner)
        ->post('/admin/seasons', ['name' => 'Summer', 'starts_on' => '2027-07-01', 'ends_on' => '2027-08-31'])
        ->assertRedirect('/admin/seasons/'.Season::query()->sole()->id.'/edit');

    $this->actingAs($this->owner)->get('/admin/seasons')->assertOk()->assertSee('Summer')->assertSee(__('admin.season_no_prices'));
});

it('refuses a season that ends before it starts', function (): void {
    $this->actingAs($this->owner)
        ->post('/admin/seasons', ['name' => 'Backwards', 'starts_on' => '2027-08-31', 'ends_on' => '2027-07-01'])
        ->assertSessionHasErrors('ends_on');

    expect(Season::query()->count())->toBe(0);
});

it('stores a price per night of the week, and the engine charges it', function (): void {
    $season = Season::create(['name' => 'Summer', 'starts_on' => '2027-07-01', 'ends_on' => '2027-08-31', 'priority' => 0]);

    // 120 Monday to Thursday, 150.50 Friday and Saturday, nothing said about Sunday.
    $this->actingAs($this->owner)->put('/admin/seasons/'.$season->id, [
        'name' => 'Summer', 'starts_on' => '2027-07-01', 'ends_on' => '2027-08-31', 'priority' => 3,
        'prices' => [$this->room->id => [1 => '120', 2 => '120', 3 => '120', 4 => '120', 5 => '150.50', 6 => '150.50', 7 => '']],
    ])->assertRedirect('/admin/seasons/'.$season->id.'/edit');

    // Weekdays that share a price are one row, not four.
    $rates = SeasonRate::query()->orderBy('price')->get();
    expect($rates)->toHaveCount(2)
        ->and($rates[0]->price)->toBe(12000)
        ->and($rates[0]->weekday_mask)->toBe(SeasonRate::MONDAY | SeasonRate::TUESDAY | SeasonRate::WEDNESDAY | SeasonRate::THURSDAY)
        ->and($rates[1]->price)->toBe(15050)
        ->and($rates[1]->weekday_mask)->toBe(SeasonRate::FRIDAY | SeasonRate::SATURDAY)
        ->and($season->refresh()->priority)->toBe(3);

    $resolver = new RateResolver;
    expect($resolver->nightlyPrice($this->room, $this->monday))->toBe(12000)
        ->and($resolver->nightlyPrice($this->room, $this->monday->addDays(4)))->toBe(15050)
        // Sunday was left empty: the room type's own rate.
        ->and($resolver->nightlyPrice($this->room, $this->monday->addDays(6)))->toBe(10000)
        // And a night outside the season.
        ->and($resolver->nightlyPrice($this->room, CarbonImmutable::parse('2027-09-06')))->toBe(10000);

    // The form shows back what was typed.
    $this->actingAs($this->owner)->get('/admin/seasons/'.$season->id.'/edit')->assertOk()
        ->assertSee('name="prices['.$this->room->id.'][5]"', false)
        ->assertSee('value="150.50"', false)
        ->assertSee('value="120.00"', false);
});

it('replaces the prices of a room type on each save, and leaves other room types alone', function (): void {
    $other = seasonRoom('SGL', 7000);
    $season = Season::create(['name' => 'Summer', 'starts_on' => '2027-07-01', 'ends_on' => '2027-08-31', 'priority' => 0]);
    $base = ['name' => 'Summer', 'starts_on' => '2027-07-01', 'ends_on' => '2027-08-31'];

    $this->actingAs($this->owner)->put('/admin/seasons/'.$season->id, $base + ['prices' => [
        $this->room->id => array_fill(1, 7, '130'),
        $other->id => array_fill(1, 7, '90'),
    ]]);
    $this->actingAs($this->owner)->put('/admin/seasons/'.$season->id, $base + ['prices' => [
        $this->room->id => array_fill(1, 7, ''),
        $other->id => array_fill(1, 7, '95'),
    ]]);

    expect(SeasonRate::query()->where('room_type_id', $this->room->id)->count())->toBe(0)
        ->and(SeasonRate::query()->where('room_type_id', $other->id)->sole()->price)->toBe(9500)
        ->and(SeasonRate::query()->where('room_type_id', $other->id)->sole()->weekday_mask)->toBe(SeasonRate::ALL_WEEK);
});

it('lets the narrower rule win inside one season, whichever was written first', function (): void {
    // Written by hand, or by an older version: "every day" first,
    // "Saturdays" second. Saturday is the exception, not the other way.
    $season = Season::create(['name' => 'Summer', 'starts_on' => '2027-07-01', 'ends_on' => '2027-08-31', 'priority' => 0]);
    $season->rates()->create(['room_type_id' => $this->room->id, 'weekday_mask' => SeasonRate::ALL_WEEK, 'price' => 12000]);
    $season->rates()->create(['room_type_id' => $this->room->id, 'weekday_mask' => SeasonRate::SATURDAY, 'price' => 18000]);

    $resolver = new RateResolver;
    expect($resolver->nightlyPrice($this->room, $this->monday->addDays(5)))->toBe(18000)
        ->and($resolver->nightlyPrice($this->room, $this->monday))->toBe(12000);
});

it('lets the higher priority win where two seasons overlap', function (): void {
    foreach ([['Summer', '2027-07-01', '2027-08-31', 1, 12000], ['Festival week', '2027-07-05', '2027-07-11', 9, 20000]] as [$name, $from, $to, $priority, $price]) {
        Season::create(['name' => $name, 'starts_on' => $from, 'ends_on' => $to, 'priority' => $priority])
            ->rates()->create(['room_type_id' => $this->room->id, 'weekday_mask' => SeasonRate::ALL_WEEK, 'price' => $price]);
    }

    $resolver = new RateResolver;
    expect($resolver->nightlyPrice($this->room, $this->monday))->toBe(20000)
        ->and($resolver->nightlyPrice($this->room, $this->monday->addDays(7)))->toBe(12000);
});

it('deletes a season with its prices', function (): void {
    $season = Season::create(['name' => 'Summer', 'starts_on' => '2027-07-01', 'ends_on' => '2027-08-31', 'priority' => 0]);
    $season->rates()->create(['room_type_id' => $this->room->id, 'weekday_mask' => SeasonRate::ALL_WEEK, 'price' => 12000]);

    $this->actingAs($this->owner)->delete('/admin/seasons/'.$season->id)->assertRedirect('/admin/seasons');

    expect(Season::query()->count())->toBe(0)
        ->and(SeasonRate::query()->count())->toBe(0)
        ->and((new RateResolver)->nightlyPrice($this->room, $this->monday))->toBe(10000);
});
