<?php

namespace Tests\Feature\Models;

use App\Models\Veterinarian;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class VeterinarianTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_loads_its_appointments_and_defaults_to_active(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $vetRow = $this->create('veterinarians', ['name' => 'Δρ. Τεστ']);
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-10-20 09:00:00', 'status' => 'scheduled', 'veterinarian_id' => $vetRow->veterinarian_id]);

        $vet = Veterinarian::find($vetRow->veterinarian_id);
        $this->assertSame('active', $vet->status);
        $this->assertCount(1, $vet->appointments);
    }
}
