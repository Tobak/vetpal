<?php

namespace Tests\Feature\Models;

use App\Models\Owner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class OwnerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_loads_its_patients(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $owner = Owner::find($patient->owner_id);

        $this->assertSame('Μαρία Παπαδοπούλου', $owner->name);
        $this->assertSame([$patient->patient_id], $owner->patients->pluck('patient_id')->all());
    }
}
