<?php

namespace Tests\Unit\Models;

use App\Models\Breed;
use App\Models\Species;

class BreedTest extends ModelTestCase
{
    public function test_is_a_clinic_model_with_a_string_id(): void
    {
        $this->assertClinicModel(new Breed, 'breeds', 'breed_id');
    }

    public function test_relations(): void
    {
        $model = new Breed;
        $this->assertBelongsTo($model, 'species', Species::class, 'species_id');
    }
}
