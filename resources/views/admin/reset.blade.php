@extends('admin.door', ['title' => $heading])

@section('content')
    @isset($intro)
        <p class="mt-3 text-sm text-neutral-600">{{ $intro }}</p>
    @endisset

    <form method="POST" action="{{ $action }}">
        @csrf
        @if ($token !== null)
            <input type="hidden" name="token" value="{{ $token }}">
            <label for="email" class="mt-6 block text-sm font-medium">{{ __('admin.email') }}</label>
            <input type="email" id="email" name="email" required value="{{ old('email', $email) }}" autocomplete="username"
                   class="mt-1 w-full rounded border border-neutral-300 px-3 py-2">
            @error('email') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        @else
            {{-- For the password manager, which files the new password
                 under whatever username field it can find. --}}
            <input type="email" value="{{ $email }}" autocomplete="username" readonly hidden>
        @endif

        <label for="password" class="mt-4 block text-sm font-medium">{{ __('admin.new_password') }}</label>
        <input type="password" id="password" name="password" required minlength="12" autocomplete="new-password"
               class="mt-1 w-full rounded border border-neutral-300 px-3 py-2">
        @error('password') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror

        <label for="password_confirmation" class="mt-4 block text-sm font-medium">{{ __('admin.new_password_confirm') }}</label>
        <input type="password" id="password_confirmation" name="password_confirmation" required minlength="12" autocomplete="new-password"
               class="mt-1 w-full rounded border border-neutral-300 px-3 py-2">

        <button type="submit" class="mt-6 w-full rounded bg-neutral-900 px-4 py-2 text-white">
            {{ __('admin.reset_save') }}
        </button>
    </form>
@endsection
