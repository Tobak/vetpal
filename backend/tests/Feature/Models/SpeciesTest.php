<?php

namespace Tests\Feature\Models;

use App\Models\Species;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class SpeciesTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_loads_its_breeds(): void
    {
        $this->seedClinic();
        $dog = Species::find($this->speciesId('Dog'));

        $this->assertSame('Σκύλος', $dog->name);
        $this->assertContains('Λαμπραντόρ', $dog->breeds->pluck('name'));
        $this->assertNotContains('Περσική', $dog->breeds->pluck('name'));
    }
}
