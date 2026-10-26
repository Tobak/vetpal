<?php

namespace Tests\Unit\Models;

use App\Models\Appointment;
use App\Models\Patient;
use App\Models\Veterinarian;

class AppointmentTest extends ModelTestCase
{
    public function test_is_a_clinic_model_with_a_string_id(): void
    {
        $this->assertClinicModel(new Appointment, 'appointments', 'appointment_id');
    }

    public function test_relations(): void
    {
        $model = new Appointment;
        $this->assertBelongsTo($model, 'patient', Patient::class, 'patient_id');
        $this->assertBelongsTo($model, 'veterinarian', Veterinarian::class, 'veterinarian_id');
    }

    public function test_date_columns_are_cast(): void
    {
        foreach (['start_time' => 'datetime:Y-m-d H:i:s', 'end_time' => 'datetime:Y-m-d H:i:s'] as $column => $cast) {
            $this->assertSame($cast, (new Appointment)->getCasts()[$column] ?? null, $column);
        }
    }
}
