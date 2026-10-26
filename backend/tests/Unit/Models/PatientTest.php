<?php

namespace Tests\Unit\Models;

use App\Models\Appointment;
use App\Models\Breed;
use App\Models\Owner;
use App\Models\Patient;
use App\Models\Species;

class PatientTest extends ModelTestCase
{
    public function test_is_a_clinic_model_with_a_string_id(): void
    {
        $this->assertClinicModel(new Patient, 'patients', 'patient_id');
    }

    public function test_relations(): void
    {
        $model = new Patient;
        $this->assertBelongsTo($model, 'owner', Owner::class, 'owner_id');
        $this->assertBelongsTo($model, 'species', Species::class, 'species_id');
        $this->assertBelongsTo($model, 'breed', Breed::class, 'breed_id');
        $this->assertHasMany($model, 'appointments', Appointment::class, 'patient_id');
    }

    public function test_date_columns_are_cast(): void
    {
        foreach (['date_of_birth' => 'date:Y-m-d'] as $column => $cast) {
            $this->assertSame($cast, (new Patient)->getCasts()[$column] ?? null, $column);
        }
    }
}
