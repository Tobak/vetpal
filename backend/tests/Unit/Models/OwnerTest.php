<?php

namespace Tests\Unit\Models;

use App\Models\Owner;
use App\Models\Patient;

class OwnerTest extends ModelTestCase
{
    public function test_is_a_clinic_model_with_a_string_id(): void
    {
        $this->assertClinicModel(new Owner, 'owners', 'owner_id');
    }

    public function test_relations(): void
    {
        $model = new Owner;
        $this->assertHasMany($model, 'patients', Patient::class, 'owner_id');
    }
}
