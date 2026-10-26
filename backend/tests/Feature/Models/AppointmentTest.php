<?php

namespace Tests\Feature\Models;

use App\Models\Appointment;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class AppointmentTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_loads_patient_and_vet_and_keeps_the_local_clock_time(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $vet = $this->create('veterinarians', ['name' => 'Δρ. Τεστ', 'status' => 'active']);
        $row = $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-10-20 09:30:00', 'status' => 'scheduled', 'veterinarian_id' => $vet->veterinarian_id]);

        $appointment = Appointment::with(['patient', 'veterinarian'])->find($row->appointment_id);
        $this->assertSame('Λούνα', $appointment->patient->name);
        $this->assertSame('Δρ. Τεστ', $appointment->veterinarian->name);
        $this->assertInstanceOf(CarbonInterface::class, $appointment->start_time);
        $this->assertSame('2026-10-20 09:30:00', $appointment->toArray()['start_time']);
        $this->assertNull($appointment->end_time);
    }
}
