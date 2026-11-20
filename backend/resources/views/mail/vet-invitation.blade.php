{{-- What an appointment's vet is sent with the invitation attached; every word comes from App\Mail\VetInvitation::words(), already in the clinic's language. --}}
<x-mail::message>
{{ $greeting }}

@foreach ($lines as $line)
{{ $line }}

@endforeach
<x-mail::panel>
@foreach ($details as $detail)
{{ $detail }}<br>
@endforeach
</x-mail::panel>

{{ $after }}

{{ $regards }}

**{{ $clinic }}**

<x-slot:subcopy>
{{ $footer }}
</x-slot:subcopy>
</x-mail::message>
