@extends('admin.layout', ['title' => __('admin.seasons')])

@section('content')
    <h1 class="mb-2 text-2xl font-semibold">{{ __('admin.seasons') }}</h1>
    <p class="mb-6 max-w-2xl text-sm text-neutral-600">{{ __('admin.seasons_intro') }}</p>

    <section class="rounded border border-neutral-200 bg-white">
        <ul class="divide-y divide-neutral-100">
            @forelse ($seasons as $season)
                <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-4 text-sm">
                    <div>
                        <a href="/admin/seasons/{{ $season->id }}/edit" class="font-medium hover:underline">{{ $season->name }}</a>
                        <p class="text-neutral-500">
                            {{ $season->starts_on->translatedFormat('j M Y') }} – {{ $season->ends_on->translatedFormat('j M Y') }}
                            @if ($season->priority > 0) · {{ __('admin.season_priority') }} {{ $season->priority }} @endif
                            @if ($season->rates->isEmpty())
                                · <span class="text-amber-700">{{ __('admin.season_no_prices') }}</span>
                            @endif
                        </p>
                    </div>

                    <form method="POST" action="/admin/seasons/{{ $season->id }}"
                          data-confirm="{{ __('admin.season_delete_confirm', ['name' => $season->name]) }}">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="text-xs text-neutral-400 hover:text-red-600">{{ __('admin.delete') }}</button>
                    </form>
                </li>
            @empty
                <li class="px-5 py-4 text-sm text-neutral-500">{{ __('admin.seasons_none') }}</li>
            @endforelse
        </ul>

        <form method="POST" action="/admin/seasons" class="flex flex-wrap items-end gap-3 border-t border-neutral-200 px-5 py-4">
            @csrf
            @include('admin.seasons._fields', ['season' => null])
            <button type="submit" class="rounded border border-neutral-300 px-3 py-1.5 text-sm">{{ __('admin.season_add') }}</button>
        </form>
    </section>

    <p class="mt-4 max-w-2xl text-xs text-neutral-500">{{ __('admin.season_priority_hint') }}</p>
@endsection
