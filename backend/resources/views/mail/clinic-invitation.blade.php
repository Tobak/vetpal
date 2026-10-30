{{-- Asking someone to join a clinic; every word comes from App\Mail\ClinicInvitation::words(), already in the clinic's language. --}}
<x-mail::message>
{{ $greeting }}

@foreach ($lines as $line)
{{ $line }}

@endforeach
<x-mail::button :url="$link">
{{ $button }}
</x-mail::button>

{{ $regards }}

**{{ $clinic }}**

<x-slot:subcopy>
{{ $footer }}

{{-- The same link in full, for a reader that shows no buttons. --}}
[{{ $link }}]({{ $link }})
</x-slot:subcopy>
</x-mail::message>
