<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class SearchControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
    }

    public function test_it_answers_the_records_matching_what_was_typed(): void
    {
        $patient = $this->makePatient();

        $this->api()->getJson('/api/search?q='.urlencode('Λούν'))->assertOk()
            ->assertJsonPath('hits.0.table', 'patients')
            ->assertJsonPath('hits.0.id', $patient->patient_id)
            ->assertJsonPath('hits.0.label', 'Λούνα — Μαρία Παπαδοπούλου');
    }

    /** The same question with the keyboard in the other layout (App\Support\Greeklish). */
    public function test_it_answers_greek_records_to_latin_letters(): void
    {
        $patient = $this->makePatient();

        $this->api()->getJson('/api/search?q=louna')->assertOk()
            ->assertJsonPath('hits.0.id', $patient->patient_id)
            ->assertJsonPath('hits.0.label', 'Λούνα — Μαρία Παπαδοπούλου');
    }

    public function test_one_letter_and_no_letter_answer_nothing(): void
    {
        $this->makePatient();

        $this->api()->getJson('/api/search?q='.urlencode('Λ'))->assertOk()->assertExactJson(['hits' => []]);
        $this->api()->getJson('/api/search')->assertOk()->assertExactJson(['hits' => []]);
    }

    public function test_it_needs_a_signed_in_user(): void
    {
        $this->getJson('/api/search?q='.urlencode('Λούν'))->assertUnauthorized();
    }

    public function test_it_shows_nothing_of_another_clinic(): void
    {
        $other = $this->otherClinic();
        Tenant::act($other->id, function () {
            $owner = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'phone' => '306900000009']);
            $this->create('patients', ['owner_id' => $owner->owner_id, 'name' => 'Λούνα', 'species_id' => $this->speciesId('Dog')]);
        });

        $this->api()->getJson('/api/search?q='.urlencode('Λούνα'))->assertOk()->assertExactJson(['hits' => []]);
    }
}
