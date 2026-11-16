{{-- An owner has asked the clinic for an appointment (App\Mail\AppointmentRequested): every line is
     ours and translated, except the reason, which is the owner's own words and only escaped. --}}
<x-mail::message>
# {{ $heading }}

@foreach ($lines as $line)
{{ $line }}

@endforeach
@if ($reason !== '')
**{{ __('Reason') }}:** {{ $reason }}
@endif
<x-slot:subcopy>
{{ $footer }}
</x-slot:subcopy>
</x-mail::message>
