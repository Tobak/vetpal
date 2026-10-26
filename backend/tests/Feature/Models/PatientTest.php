<?php

namespace Tests\Feature\Models;

use App\Models\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class PatientTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_loads_owner_species_breed_and_appointments(): void
    {
        $this->seedClinic();
        $row = $this->makePatient(['breed_id' => $this->breedId('Dog', 'Labrador'), 'date_of_birth' => '2021-04-12']);
        $this->create('appointments', ['patient_id' => $row->patient_id, 'start_time' => '2026-10-20 09:00:00', 'status' => 'scheduled']);

        $patient = Patient::with(['owner', 'species', 'breed', 'appointments'])->find($row->patient_id);
        $this->assertSame('Μαρία Παπαδοπούλου', $patient->owner->name);
        $this->assertSame('Σκύλος', $patient->species->name);
        $this->assertSame('Λαμπραντόρ', $patient->breed->name);
        $this->assertCount(1, $patient->appointments);
        $this->assertSame('2021-04-12', $patient->toArray()['date_of_birth']);
    }
}
