<?php

namespace Tests\Feature\Repositories;

use App\Repositories\AppointmentRepository;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class AppointmentRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_between_and_upcoming_load_patient_and_vet_names(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $vet = $this->create('veterinarians', ['name' => 'Δρ. Τεστ', 'status' => 'active']);
        foreach ([['2026-10-18 23:59:00', 'scheduled'], ['2026-10-19 00:00:00', 'scheduled'], ['2026-10-25 23:59:00', 'cancelled'], ['2026-10-26 00:00:00', 'scheduled']] as [$t, $s]) {
            $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => $t, 'status' => $s, 'veterinarian_id' => $vet->veterinarian_id]);
        }
        $repo = new AppointmentRepository;

        $week = $repo->between(new DateTimeImmutable('2026-10-19'), new DateTimeImmutable('2026-10-26'), null);
        $this->assertSame(['2026-10-19 00:00:00', '2026-10-25 23:59:00'], $week->map(fn ($a) => $a->start_time->format('Y-m-d H:i:s'))->all());
        $this->assertSame('Λούνα', $week[0]->patient->name);
        $this->assertSame('Δρ. Τεστ', $week[0]->veterinarian->name);
        $this->assertCount(0, $repo->between(new DateTimeImmutable('2026-10-19'), new DateTimeImmutable('2026-10-26'), 'V999'));

        // A window with both ends on it [305], the cancelled one left out of it
        // as it is left out of `between`.
        $upcoming = $repo->upcoming(new DateTimeImmutable('2026-10-19'), new DateTimeImmutable('2026-10-26 23:59:59'));
        $this->assertSame(['2026-10-19 00:00:00', '2026-10-26 00:00:00'], $upcoming->map(fn ($a) => $a->start_time->format('Y-m-d H:i:s'))->all());
        $this->assertSame('Λούνα', $upcoming[0]->patient->name);
        // The last moment of a day is the day's; the day after it is not.
        $this->assertCount(1, $repo->upcoming(new DateTimeImmutable('2026-10-19'), new DateTimeImmutable('2026-10-19 23:59:59')));
        $this->assertCount(0, $repo->upcoming(new DateTimeImmutable('2026-10-20'), new DateTimeImmutable('2026-10-25 23:59:59')));
    }

    public function test_between_names_the_room_and_narrows_to_one(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $surgery = $this->create('rooms', ['name' => 'Χειρουργείο']);
        foreach ([$this->roomId(), $surgery->room_id] as $i => $room) {
            $this->create('appointments', ['patient_id' => $patient->patient_id, 'room_id' => $room,
                'start_time' => '2026-10-20 1'.$i.':00:00', 'status' => 'scheduled']);
        }
        $repo = new AppointmentRepository;
        [$from, $to] = [new DateTimeImmutable('2026-10-19'), new DateTimeImmutable('2026-10-26')];

        $this->assertSame(['Room 1', 'Χειρουργείο'], $repo->between($from, $to, null)->map(fn ($a) => $a->room->name)->all());
        $this->assertSame(['Χειρουργείο'], $repo->between($from, $to, null, $surgery->room_id)->map(fn ($a) => $a->room->name)->all());
    }

    /** The overlap test itself, against the database that does the arithmetic. */
    public function test_clashes_in_finds_the_bookings_holding_the_room(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $room = $this->roomId();
        $book = fn (string $start, ?string $end, string $status = 'scheduled') => $this->create('appointments',
            ['patient_id' => $patient->patient_id, 'room_id' => $room, 'start_time' => $start, 'end_time' => $end, 'status' => $status]);
        $mine = $book('2026-11-02 10:00:00', '2026-11-02 10:30:00');
        $book('2026-11-02 09:00:00', '2026-11-02 10:00:00');   // ends where mine starts
        $book('2026-11-02 10:30:00', '2026-11-02 11:00:00');   // starts where mine ends
        $book('2026-11-02 10:15:00', null);                    // half an hour from 10:15: in the way
        $book('2026-11-02 10:20:00', '2026-11-02 10:25:00', 'cancelled');
        $overlapping = $book('2026-11-02 09:45:00', '2026-11-02 10:05:00');

        $found = (new AppointmentRepository)->clashesIn($room, '2026-11-02 10:00:00', '2026-11-02 10:30:00', $mine->appointment_id, 30);

        $this->assertSame([$overlapping->appointment_id, '2026-11-02 09:45:00'],
            [$found[0]->appointment_id, $found[0]->start_time->format('Y-m-d H:i:s')]);
        $this->assertSame(['2026-11-02 09:45:00', '2026-11-02 10:15:00'],
            $found->map(fn ($a) => $a->start_time->format('Y-m-d H:i:s'))->all());
        $this->assertSame('Λούνα', $found[0]->patient->name);
    }
}
