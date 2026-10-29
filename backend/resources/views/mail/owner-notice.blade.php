{{-- What an animal's owner is sent; every word of it comes from App\Mail\OwnerNotice::words(), already in the clinic's language. --}}
<x-mail::message>
{{ $greeting }}

@foreach ($lines as $line)
{{ $line }}

@endforeach
{{ $regards }}

**{{ $clinic }}**

<x-slot:subcopy>
{{ $footer }}
</x-slot:subcopy>
</x-mail::message>
