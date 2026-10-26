<?php

namespace Tests\Unit\Models;

use App\Models\Breed;
use App\Models\Species;

class SpeciesTest extends ModelTestCase
{
    public function test_is_a_clinic_model_with_a_string_id(): void
    {
        $this->assertClinicModel(new Species, 'species', 'species_id');
    }

    public function test_relations(): void
    {
        $model = new Species;
        $this->assertHasMany($model, 'breeds', Breed::class, 'species_id');
    }
}
