<?php

namespace Tests\Unit\Models;

use App\Models\Appointment;
use App\Models\ClinicalRecord;
use App\Models\Patient;

class ClinicalRecordTest extends ModelTestCase
{
    public function test_is_a_clinic_model_with_a_string_id(): void
    {
        $this->assertClinicModel(new ClinicalRecord, 'clinical_history', 'record_id');
    }

    public function test_relations(): void
    {
        $model = new ClinicalRecord;
        $this->assertBelongsTo($model, 'patient', Patient::class, 'patient_id');
        $this->assertBelongsTo($model, 'appointment', Appointment::class, 'appointment_id');
    }

    public function test_date_columns_are_cast(): void
    {
        foreach (['visit_date' => 'date:Y-m-d'] as $column => $cast) {
            $this->assertSame($cast, (new ClinicalRecord)->getCasts()[$column] ?? null, $column);
        }
    }
}
