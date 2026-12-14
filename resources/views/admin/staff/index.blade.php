@extends('admin.layout', ['title' => __('admin.staff')])

@section('content')
    <h1 class="mb-2 text-2xl font-semibold">{{ __('admin.staff') }}</h1>
    <p class="mb-6 max-w-2xl text-sm text-neutral-600">{{ __('admin.staff_intro') }}</p>

    <section class="mb-8 rounded border border-neutral-200 bg-white">
        <ul class="divide-y divide-neutral-100">
            @foreach ($staff as $person)
                @php $self = $person->is(auth()->user()); @endphp
                <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-4 text-sm">
                    <div class="min-w-0">
                        <p @class(['font-medium', 'text-neutral-400 line-through' => $person->disabled_at !== null])>
                            {{ $person->name }}
                            @if ($self) <span class="font-normal text-neutral-500">· {{ __('admin.staff_you') }}</span> @endif
                        </p>
                        <p class="truncate text-neutral-500">{{ $person->email }}</p>
                        <p class="mt-1 flex flex-wrap gap-1.5 text-xs">
                            @if ($person->disabled_at !== null)
                                <span class="rounded bg-neutral-200 px-1.5 py-0.5 text-neutral-700">{{ __('admin.staff_state_disabled') }}</span>
                            @elseif ($person->invited_at !== null)
                                <span class="rounded bg-amber-100 px-1.5 py-0.5 text-amber-900">{{ __('admin.staff_state_invited') }}</span>
                            @endif
                            @if ($person->hasTwoFactor())
                                <span class="rounded bg-green-100 px-1.5 py-0.5 text-green-800">{{ __('admin.staff_state_2fa') }}</span>
                            @endif
                        </p>
                    </div>

                    @if ($self)
                        <span class="text-neutral-500">{{ $person->role->label() }}</span>
                    @else
                        <div class="flex flex-wrap items-center gap-3">
                            <form method="POST" action="/admin/staff/{{ $person->id }}" class="flex items-center gap-2">
                                @csrf
                                <input type="hidden" name="name" value="{{ $person->name }}">
                                <label class="sr-only" for="role-{{ $person->id }}">{{ __('admin.staff_role') }}</label>
                                <select id="role-{{ $person->id }}" name="role" data-submit-on-change class="rounded border border-neutral-300 px-2 py-1 text-xs">
                                    @foreach ($roles as $role)
                                        <option value="{{ $role->value }}" @selected($person->role === $role)>{{ $role->label() }}</option>
                                    @endforeach
                                </select>
                                <noscript><button type="submit" class="text-xs underline">{{ __('admin.save') }}</button></noscript>
                            </form>

                            @if ($person->invited_at !== null && $person->disabled_at === null)
                                <form method="POST" action="/admin/staff/{{ $person->id }}/invite">
                                    @csrf
                                    <button type="submit" class="text-xs text-neutral-500 underline hover:text-neutral-900">{{ __('admin.staff_resend') }}</button>
                                </form>
                            @endif

                            @if ($person->hasTwoFactor())
                                <form method="POST" action="/admin/staff/{{ $person->id }}/2fa"
                                      data-confirm="{{ __('admin.staff_2fa_confirm', ['name' => $person->name]) }}">
                                    @csrf
                                    <button type="submit" class="text-xs text-neutral-500 underline hover:text-neutral-900">{{ __('admin.staff_2fa_reset_button') }}</button>
                                </form>
                            @endif

                            @if ($person->disabled_at === null)
                                <form method="POST" action="/admin/staff/{{ $person->id }}/disable"
                                      data-confirm="{{ __('admin.staff_disable_confirm', ['name' => $person->name]) }}">
                                    @csrf
                                    <button type="submit" class="text-xs text-neutral-400 hover:text-red-600">{{ __('admin.staff_disable') }}</button>
                                </form>
                            @else
                                <form method="POST" action="/admin/staff/{{ $person->id }}/enable">
                                    @csrf
                                    <button type="submit" class="text-xs text-neutral-500 underline hover:text-neutral-900">{{ __('admin.staff_enable') }}</button>
                                </form>
                            @endif
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>

        <form method="POST" action="/admin/staff" class="flex flex-wrap items-end gap-3 border-t border-neutral-200 px-5 py-4">
            @csrf
            <div>
                <label for="staff-name" class="block text-xs text-neutral-500">{{ __('admin.staff_name') }}</label>
                <input id="staff-name" name="name" required maxlength="120" value="{{ old('name') }}" class="mt-1 w-44 rounded border border-neutral-300 px-2 py-1.5 text-sm">
            </div>
            <div>
                <label for="staff-email" class="block text-xs text-neutral-500">{{ __('admin.email') }}</label>
                <input id="staff-email" type="email" name="email" required maxlength="190" value="{{ old('email') }}" class="mt-1 w-56 rounded border border-neutral-300 px-2 py-1.5 text-sm">
            </div>
            <div>
                <label for="staff-role" class="block text-xs text-neutral-500">{{ __('admin.staff_role') }}</label>
                <select id="staff-role" name="role" class="mt-1 rounded border border-neutral-300 px-2 py-1.5 text-sm">
                    @foreach ($roles as $role)
                        <option value="{{ $role->value }}" @selected(old('role', 'reception') === $role->value)>{{ $role->label() }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="rounded border border-neutral-300 px-3 py-1.5 text-sm">{{ __('admin.staff_invite') }}</button>
        </form>
    </section>

    <section class="rounded border border-neutral-200 bg-white px-5 py-4 text-sm">
        <h2 class="font-medium">{{ __('admin.staff_roles_title') }}</h2>
        <dl class="mt-3 space-y-2">
            @foreach ($roles as $role)
                <div>
                    <dt class="inline font-medium">{{ $role->label() }}:</dt>
                    <dd class="inline text-neutral-600">{{ __('admin.role_'.$role->value.'_can') }}</dd>
                </div>
            @endforeach
        </dl>
    </section>
@endsection
