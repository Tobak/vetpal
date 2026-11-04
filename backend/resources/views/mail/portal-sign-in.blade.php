{{-- An address confirmed by an owner who already reads the portal; every word comes from App\Mail\PortalSignIn::words(), already in the language it is sent in. --}}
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

{{-- The same address in full, for a reader that shows no buttons. --}}
[{{ $link }}]({{ $link }})
</x-slot:subcopy>
</x-mail::message>
