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

        $this->api()->getJson('/api/search?q='.urlencode('Λ'))->assertOk()->assertExactJson(['hits' => [], 'pack' => null]);
        $this->api()->getJson('/api/search')->assertOk()->assertExactJson(['hits' => [], 'pack' => null]);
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

        $this->api()->getJson('/api/search?q='.urlencode('Λούνα'))->assertOk()->assertExactJson(['hits' => [], 'pack' => null]);
    }

    public function test_a_scanned_pack_answers_its_lot_and_material_and_what_it_says(): void
    {
        $product = $this->create('products', ['name' => 'Rabies vaccine', 'category' => 'vaccine', 'gtin' => '5012345678900'])->product_id;

        $this->api()->getJson('/api/search?q='.urlencode('(01)05012345678900(17)270131(10)NEW1'))->assertOk()
            ->assertJsonPath('hits.0.table', 'products')
            ->assertJsonPath('hits.0.id', $product)
            ->assertJsonPath('pack.lot', 'NEW1')
            ->assertJsonPath('pack.expiry', '2027-01-31')
            ->assertJsonPath('pack.product.product_id', $product)
            ->assertJsonPath('pack.batch', null);
    }

    /** Another practice's material with the same barcode is neither found nor named. */
    public function test_a_barcode_reaches_no_other_clinics_material(): void
    {
        $other = $this->otherClinic();
        Tenant::act($other->id, fn () => $this->create('products', ['name' => 'Theirs', 'category' => 'vaccine', 'gtin' => '5012345678900']));

        $this->api()->getJson('/api/search?q=5012345678900')->assertOk()
            ->assertJsonPath('hits', [])
            ->assertJsonPath('pack.gtin', '05012345678900')
            ->assertJsonPath('pack.product', null);
    }
}
