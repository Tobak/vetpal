{{-- A message the clinic wrote itself (App\Mail\OwnerMessage): the lines are the clinic's own words,
     escaped and never translated; only the subcopy is ours. --}}
<x-mail::message>
@foreach ($lines as $line)
{{ $line }}

@endforeach
<x-slot:subcopy>
{{ $footer }}
</x-slot:subcopy>
</x-mail::message>
