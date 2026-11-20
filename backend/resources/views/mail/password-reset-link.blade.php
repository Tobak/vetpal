{{-- A clinic account's forgotten password; every word comes from App\Mail\PasswordResetLink::words(), already in the language it is sent in. --}}
<x-mail::message>
{{ $greeting }}

@foreach ($lines as $line)
{{ $line }}

@endforeach
<x-mail::button :url="$link">
{{ $button }}
</x-mail::button>

{{ $regards }}

**{{ config('app.name') }}**

<x-slot:subcopy>
{{ $footer }}

{{-- The same link in full, for a reader that shows no buttons. --}}
[{{ $link }}]({{ $link }})
</x-slot:subcopy>
</x-mail::message>
