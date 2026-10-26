<?php

namespace Tests\Unit\Models;

use App\Models\Appointment;
use App\Models\Veterinarian;

class VeterinarianTest extends ModelTestCase
{
    public function test_is_a_clinic_model_with_a_string_id(): void
    {
        $this->assertClinicModel(new Veterinarian, 'veterinarians', 'veterinarian_id');
    }

    public function test_relations(): void
    {
        $model = new Veterinarian;
        $this->assertHasMany($model, 'appointments', Appointment::class, 'veterinarian_id');
    }
}
