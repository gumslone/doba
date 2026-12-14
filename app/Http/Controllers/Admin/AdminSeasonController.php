<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\RoomType;
use App\Models\Season;
use App\Models\SeasonRate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Seasons (§5, §7): "July and August cost this much, more on Saturdays",
 * said once instead of typed into sixty-two calendar cells.
 *
 * The rate engine has read seasons since the first release; what was
 * missing was anywhere to write them. The screen shows a season as what a
 * hotelier thinks it is — a price for each night of the week, per room
 * type — and stores it as the engine wants it, one row per set of
 * weekdays that share a price.
 */
class AdminSeasonController extends Controller
{
    public function index(): View
    {
        return view('admin.seasons.index', [
            'seasons' => Season::query()->with('rates')->orderBy('starts_on')->orderBy('id')->get(),
            'roomTypes' => RoomType::query()->count(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $season = Season::query()->create($this->validated($request));

        // Straight to its prices: a season without any changes nothing.
        return redirect('/admin/seasons/'.$season->id.'/edit')->with('saved', __('admin.season_created'));
    }

    public function edit(Season $season): View
    {
        $roomTypes = RoomType::query()->orderBy('sort_order')->orderBy('id')->get();
        $season->load('rates');

        // Any Monday will do; the next six days are the rest of the week.
        $monday = CarbonImmutable::now()->startOfWeek(CarbonInterface::MONDAY);
        $prices = [];

        foreach ($roomTypes as $roomType) {
            for ($day = 1; $day <= 7; $day++) {
                $prices[$roomType->id][$day] = $season->priceFor($roomType, $monday->addDays($day - 1));
            }
        }

        return view('admin.seasons.edit', [
            'season' => $season,
            'roomTypes' => $roomTypes,
            'prices' => $prices,
            'monday' => $monday,
        ]);
    }

    public function update(Request $request, Season $season): RedirectResponse
    {
        $validated = $this->validated($request) + $request->validate([
            'prices' => ['nullable', 'array'],
            'prices.*' => ['array'],
            // Typed the way the availability calendar takes it: 120 or 119.50.
            'prices.*.*' => ['nullable', 'numeric', 'min:0', 'max:99999'],
        ]);

        $roomTypes = RoomType::query()->pluck('id')->all();

        DB::transaction(function () use ($season, $validated, $roomTypes): void {
            $season->update([
                'name' => $validated['name'],
                'starts_on' => $validated['starts_on'],
                'ends_on' => $validated['ends_on'],
                'priority' => $validated['priority'],
            ]);

            foreach ($roomTypes as $roomTypeId) {
                // Weekdays that share a price become one row.
                $masks = [];

                for ($day = 1; $day <= 7; $day++) {
                    $typed = $validated['prices'][$roomTypeId][$day] ?? null;

                    if ($typed === null || $typed === '') {
                        continue;
                    }

                    $minor = (int) round(((float) $typed) * 100);
                    $masks[$minor] = ($masks[$minor] ?? 0) | (1 << ($day - 1));
                }

                $season->rates()->where('room_type_id', $roomTypeId)->delete();

                foreach ($masks as $minor => $mask) {
                    SeasonRate::query()->create([
                        'season_id' => $season->id,
                        'room_type_id' => $roomTypeId,
                        'weekday_mask' => $mask,
                        'price' => $minor,
                    ]);
                }
            }
        });

        return redirect('/admin/seasons/'.$season->id.'/edit')->with('saved', __('admin.saved'));
    }

    public function destroy(Season $season): RedirectResponse
    {
        // Its prices go with it (cascade); bookings already made keep
        // the price they were sold at.
        $season->delete();

        return redirect('/admin/seasons')->with('saved', __('admin.season_deleted', ['name' => $season->name]));
    }

    /**
     * @return array{name:string,starts_on:string,ends_on:string,priority:int}
     */
    private function validated(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ]);

        return [
            'name' => (string) $validated['name'],
            'starts_on' => (string) $validated['starts_on'],
            'ends_on' => (string) $validated['ends_on'],
            'priority' => (int) ($validated['priority'] ?? 0),
        ];
    }
}
