@extends('admin.door', ['title' => __('admin.forgot_title')])

@section('content')
    <p class="mt-3 text-sm text-neutral-600">{{ __('admin.forgot_intro') }}</p>

    <form method="POST" action="/admin/forgot">
        @csrf
        <label for="email" class="mt-6 block text-sm font-medium">{{ __('admin.email') }}</label>
        <input type="email" id="email" name="email" required autofocus value="{{ old('email') }}"
               class="mt-1 w-full rounded border border-neutral-300 px-3 py-2">
        @error('email') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror

        <button type="submit" class="mt-6 w-full rounded bg-neutral-900 px-4 py-2 text-white">
            {{ __('admin.forgot_send') }}
        </button>
    </form>
@endsection
