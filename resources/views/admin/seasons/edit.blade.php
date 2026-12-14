@extends('admin.layout', ['title' => $season->name])

@section('content')
    @php use App\Support\Money; @endphp

    <p class="mb-4 text-sm"><a href="/admin/seasons" class="text-neutral-500 hover:underline">&larr; {{ __('admin.seasons') }}</a></p>
    <h1 class="mb-6 text-2xl font-semibold">{{ $season->name }}</h1>

    <form method="POST" action="/admin/seasons/{{ $season->id }}">
        @csrf
        @method('PUT')

        <section class="mb-6 flex flex-wrap items-end gap-3 rounded border border-neutral-200 bg-white px-5 py-4">
            @include('admin.seasons._fields', ['season' => $season])
        </section>

        <section class="rounded border border-neutral-200 bg-white">
            <div class="border-b border-neutral-200 px-5 py-4">
                <h2 class="font-medium">{{ __('admin.season_prices') }}</h2>
                <p class="mt-1 max-w-2xl text-sm text-neutral-600">{{ __('admin.season_prices_hint') }}</p>
            </div>

            @if ($roomTypes->isEmpty())
                <p class="px-5 py-4 text-sm text-neutral-500">{{ __('common.no_rooms_yet') }}</p>
            @else
                <div class="overflow-x-auto">
                    <table class="text-sm">
                        <thead>
                            <tr class="text-left text-xs text-neutral-500">
                                <th class="px-5 py-3 font-normal">{{ __('admin.room_types') }}</th>
                                @for ($day = 1; $day <= 7; $day++)
                                    <th class="px-1 py-3 font-normal" id="day-{{ $day }}">{{ $monday->addDays($day - 1)->translatedFormat('D') }}</th>
                                @endfor
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-100">
                            @foreach ($roomTypes as $roomType)
                                <tr>
                                    <th scope="row" class="px-5 py-3 text-left font-medium" id="type-{{ $roomType->id }}">
                                        {{ $roomType->t('name') ?? $roomType->code }}
                                        <span class="block text-xs font-normal text-neutral-500">{{ __('admin.season_otherwise', ['price' => Money::format($roomType->default_rate)]) }}</span>
                                    </th>
                                    @for ($day = 1; $day <= 7; $day++)
                                        @php $price = $prices[$roomType->id][$day] ?? null; @endphp
                                        <td class="px-1 py-3">
                                            <input type="number" step="0.01" min="0" inputmode="decimal"
                                                   name="prices[{{ $roomType->id }}][{{ $day }}]"
                                                   aria-labelledby="type-{{ $roomType->id }} day-{{ $day }}"
                                                   value="{{ old('prices.'.$roomType->id.'.'.$day, $price === null ? '' : Money::decimal($price)) }}"
                                                   class="w-20 rounded border border-neutral-300 px-2 py-1.5 text-sm">
                                        </td>
                                    @endfor
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <button type="submit" class="mt-6 rounded bg-neutral-900 px-4 py-2 text-sm text-white">{{ __('admin.save') }}</button>
    </form>
@endsection
