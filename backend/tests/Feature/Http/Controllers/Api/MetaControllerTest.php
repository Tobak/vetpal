<?php

namespace Tests\Feature\Http\Controllers\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class MetaControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_meta_describes_tables_for_the_app(): void
    {
        $this->seedClinic();
        $this->api()->getJson('/api/meta')->assertOk()
            ->assertJsonPath('pageSize', 25)
            ->assertJsonPath('tables.patients.pk', 'patient_id')
            ->assertJsonPath('tables.patients.fields.breed_id.depends', 'species_id')
            ->assertJsonPath('tables.patients.children.appointments', 'patient_id')
            ->assertJsonPath('tables.appointments.fields.status.options.no_show', 'No-show');
    }

    public function test_requires_login(): void
    {
        $this->getJson('/api/meta')->assertUnauthorized();
    }
}
