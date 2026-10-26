<?php

namespace Tests\Feature\Models;

use App\Models\Breed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class BreedTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_loads_its_species(): void
    {
        $this->seedClinic();
        $breed = Breed::find($this->breedId('Cat', 'Persian'));

        $this->assertSame('Περσική', $breed->name);
        $this->assertSame('Γάτα', $breed->species->name);
    }
}
