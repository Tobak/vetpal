<?php

namespace Tests\Feature\Models;

use App\Models\Appointment;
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

    /** A deleted vet leaves the clinic's appointments standing, with no vet on them ('set null'). */
    public function test_a_deleted_vet_leaves_their_appointments(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $vet = $this->create('veterinarians', ['name' => 'Δρ. Τεστ']);
        $appointment = $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-10-20 09:00:00',
            'status' => 'scheduled', 'veterinarian_id' => $vet->veterinarian_id, 'room_id' => $this->roomId()]);

        Veterinarian::find($vet->veterinarian_id)->delete();

        $left = Appointment::find($appointment->appointment_id);
        $this->assertNotNull($left);
        // Both halves of the link are cleared: the code and the copy of the user
        // beside it (App\Support\Tenant::CLEARED_LINKS).
        $this->assertNull($left->veterinarian_id);
        $this->assertNull($left->veterinarian_user_id);
        // What the appointment was booked into is untouched.
        $this->assertSame($this->roomId(), $left->room_id);
    }
}
