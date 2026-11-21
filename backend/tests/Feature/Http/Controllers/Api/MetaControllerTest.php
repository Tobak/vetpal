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
            ->assertJsonPath('tables.appointments.fields.status.options.no_show', 'No-show')
            // The two halves of a flag the browser obeys: the entries' list draws
            // no «Related» column, and the payments it would have linked to are
            // still the entry's child (its card lists them).
            ->assertJsonPath('tables.ledger_entries.related', false)
            ->assertJsonPath('tables.ledger_entries.children.payments', 'entry_id')
            // The menu group is the only thing that gathers the clinic's own
            // lists under one heading in the navbar (Meta.names('clinic')), so
            // the two of them carry it from here.
            ->assertJsonPath('tables.veterinarians.group', 'clinic')
            ->assertJsonPath('tables.rooms.group', 'clinic');
    }

    public function test_only_what_a_merge_can_do_is_mergeable(): void
    {
        $this->seedClinic();
        $this->api()->getJson('/api/meta')->assertOk()
            ->assertJsonPath('tables.species.mergeable', true)
            ->assertJsonPath('tables.rooms.mergeable', true)
            // A reference list the merge has no plan for: no Merge box on its card.
            ->assertJsonPath('tables.cages.lookup', true)
            ->assertJsonMissingPath('tables.cages.mergeable');
    }

    public function test_requires_login(): void
    {
        $this->getJson('/api/meta')->assertUnauthorized();
    }
}
