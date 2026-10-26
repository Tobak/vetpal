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

        $upcoming = $repo->upcoming(new DateTimeImmutable('2026-10-19'), 10);
        $this->assertSame(['2026-10-19 00:00:00', '2026-10-26 00:00:00'], $upcoming->map(fn ($a) => $a->start_time->format('Y-m-d H:i:s'))->all());
        $this->assertCount(1, $repo->upcoming(new DateTimeImmutable('2026-10-19'), 1));
    }
}
