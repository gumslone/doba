<x-mail::message>
# {{ __('mail.staff_'.$kind.'_heading') }}

@foreach ($lines as $line)
{{ $line }}

@endforeach
<x-mail::button :url="$url">
{{ __('mail.staff_'.$kind.'_button') }}
</x-mail::button>

{{ $footnote }}
</x-mail::message>
