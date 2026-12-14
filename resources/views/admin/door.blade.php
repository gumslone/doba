{{--
    The small screens in front of the panel that are not the login itself:
    asking for a new password, choosing one, accepting an invitation.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    {{-- The address of this page can carry a one-time token. It is not
         sent on to anywhere the page links to. --}}
    <meta name="referrer" content="no-referrer">
    <title>{{ $title }} · Doba</title>
    @vite(['resources/css/app.css'])
</head>
<body class="doba-admin flex min-h-screen items-center justify-center bg-neutral-100">
    <div class="w-full max-w-sm rounded-lg border border-neutral-200 bg-white p-8">
        <h1 class="text-lg font-semibold">{{ $title }}</h1>
        @yield('content')
        <p class="mt-6 text-center text-sm">
            <a href="/admin/login" class="text-neutral-500 underline hover:text-neutral-900">{{ __('admin.back_to_login') }}</a>
        </p>
    </div>
</body>
</html>
