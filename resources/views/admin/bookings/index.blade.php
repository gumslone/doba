@extends('admin.layout', ['title' => __('admin.bookings')])

@section('content')
    @php use App\Support\Money; @endphp

    <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">{{ __('admin.bookings') }}</h1>
            <p class="mt-1 text-sm text-neutral-600">{{ __('admin.bookings_intro') }}</p>
        </div>

        <a href="/admin/bookings/create" class="rounded bg-neutral-900 px-4 py-2 text-sm text-white">{{ __('admin.new_booking') }}</a>
    </div>

    <form method="GET" action="/admin/bookings" class="mb-6 flex flex-wrap items-end gap-3">
        <div class="grow">
            <label for="q" class="block text-sm font-medium">{{ __('admin.bookings_search') }}</label>
            <input type="search" id="q" name="q" value="{{ $q }}" class="mt-1 w-full max-w-md rounded border border-neutral-300 px-3 py-2">
        </div>
        <div>
            <label for="status" class="block text-sm font-medium">{{ __('admin.bookings_status') }}</label>
            <select id="status" name="status" class="mt-1 rounded border border-neutral-300 px-3 py-2">
                <option value="">{{ __('admin.bookings_any_status') }}</option>
                @foreach ($statuses as $value)
                    <option value="{{ $value }}" @selected($status === $value)>{{ __('admin.status_'.$value) }}</option>
                @endforeach
                <option value="refund" @selected($status === 'refund')>{{ __('admin.bookings_refund_owed') }}</option>
            </select>
        </div>
        <button type="submit" class="rounded border border-neutral-300 px-4 py-2 text-sm">{{ __('admin.bookings_show') }}</button>
    </form>

    <div class="overflow-x-auto rounded border border-neutral-200 bg-white">
        <table class="w-full text-sm">
            <thead class="border-b border-neutral-200 text-left text-neutral-500">
                <tr>
                    <th class="px-4 py-3">{{ __('admin.bookings_reference') }}</th>
                    <th class="px-4 py-3">{{ __('admin.guest') }}</th>
                    <th class="px-4 py-3">{{ __('admin.bookings_stay') }}</th>
                    <th class="px-4 py-3">{{ __('admin.bookings_status') }}</th>
                    <th class="px-4 py-3 text-right">{{ __('admin.total') }}</th>
                    <th class="px-4 py-3 text-right">{{ __('admin.balance') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($bookings as $booking)
                    <tr class="border-b border-neutral-100 last:border-0">
                        <td class="px-4 py-3">
                            <a href="/admin/bookings/{{ $booking->id }}/edit" class="font-mono font-medium underline-offset-2 hover:underline">{{ $booking->reference }}</a>
                        </td>
                        <td class="px-4 py-3">{{ $booking->guest?->last_name }}, {{ $booking->guest?->first_name }}</td>
                        <td class="px-4 py-3">
                            {{ $booking->check_in->translatedFormat('j M Y') }} – {{ $booking->check_out->translatedFormat('j M Y') }}
                            <span class="block text-xs text-neutral-500">{{ $booking->rooms->map(fn ($room) => $room->roomType?->t('name'))->filter()->unique()->implode(', ') }}</span>
                        </td>
                        <td class="px-4 py-3">{{ __('admin.status_'.$booking->status->value) }}</td>
                        <td class="px-4 py-3 text-right">{{ Money::format($booking->total) }}</td>
                        <td class="px-4 py-3 text-right">
                            @if ($booking->refund_due > 0)
                                <span class="rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-900">{{ __('admin.bookings_refund_owed') }}: {{ Money::format($booking->refund_due) }}</span>
                            @else
                                {{ Money::format($booking->balance_due) }}
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-6 text-neutral-500">{{ __('admin.bookings_none') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-6">{{ $bookings->links() }}</div>
@endsection
