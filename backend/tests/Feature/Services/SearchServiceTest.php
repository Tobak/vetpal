<?php

namespace Tests\Feature\Services;

use App\Services\RecordService;
use App\Services\SearchService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class SearchServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private SearchService $search;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->search = app(SearchService::class);
    }

    public function test_it_finds_a_pet_by_name_and_says_whose_it_is(): void
    {
        $patient = $this->makePatient();

        $hits = $this->search->search('Λούν');

        $this->assertSame([['table' => 'patients', 'id' => $patient->patient_id, 'label' => 'Λούνα — Μαρία Παπαδοπούλου']], $hits);
    }

    public function test_it_finds_an_owner_by_name_and_by_their_phone(): void
    {
        $patient = $this->makePatient();
        $owner = $patient->owner_id;

        // Their surname finds them **and** their pets: a patient's list draws
        // whose it is, and a list is searched by the columns it draws.
        $this->assertSame([
            ['table' => 'patients', 'id' => $patient->patient_id, 'label' => 'Λούνα — Μαρία Παπαδοπούλου'],
            ['table' => 'owners', 'id' => $owner, 'label' => 'Μαρία Παπαδοπούλου'],
        ], $this->search->search('Παπαδ'));
        // The number as it is stored, and as somebody reads it off a phone.
        $this->assertSame($owner, $this->search->search('6900000001')[0]['id']);
        $this->assertSame($owner, $this->search->search('690 000 0001')[0]['id']);
    }

    /**
     * The same box typed into with the keyboard in the layout the last thing
     * left it in: Greek written in Latin letters (App\Support\Greeklish). It is
     * the whole of why this is here — a clinic answering the phone types the
     * animal's name, not the layout switch first.
     */
    public function test_it_finds_a_pet_whose_name_was_typed_in_latin_letters(): void
    {
        $patient = $this->makePatient();

        $this->assertSame([['table' => 'patients', 'id' => $patient->patient_id, 'label' => 'Λούνα — Μαρία Παπαδοπούλου']],
            $this->search->search('louna'));
        // Half a name, as a box is typed into.
        $this->assertSame($patient->patient_id, $this->search->search('loun')[0]['id']);
    }

    /**
     * A surname in Latin letters finds the owner **and** her animals, as the
     * Greek does: a patient's list draws whose it is, and the name it draws is
     * searched the same way.
     */
    public function test_an_owner_and_their_pets_are_found_by_a_surname_in_latin_letters(): void
    {
        $patient = $this->makePatient();

        $this->assertSame([
            ['table' => 'patients', 'id' => $patient->patient_id, 'label' => 'Λούνα — Μαρία Παπαδοπούλου'],
            ['table' => 'owners', 'id' => $patient->owner_id, 'label' => 'Μαρία Παπαδοπούλου'],
        ], $this->search->search('papadopoulou'));
    }

    public function test_a_word_in_an_appointment_typed_in_latin_letters(): void
    {
        $patient = $this->makePatient();
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-11-02 11:00:00',
            'status' => 'scheduled', 'reason' => 'Εμβόλιο']);

        $this->assertSame('2026-11-02 11:00:00 — Λούνα', $this->search->search('emvolio')[0]['label']);
    }

    /** Latin letters that are not the Greek of anything here find nothing, as they should. */
    public function test_latin_letters_of_another_name_find_nothing(): void
    {
        $this->makePatient();

        $this->assertSame([], $this->search->search('oikonomou'));
        $this->assertSame([], $this->search->search('rocky'));
    }

    public function test_a_record_is_found_by_its_code(): void
    {
        $patient = $this->makePatient();

        $this->assertSame([['table' => 'patients', 'id' => $patient->patient_id, 'label' => 'Λούνα — Μαρία Παπαδοπούλου']],
            $this->search->search($patient->patient_id));
    }

    public function test_an_appointment_is_named_by_the_pet_it_is_for(): void
    {
        $patient = $this->makePatient();
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-11-02 11:00:00', 'status' => 'scheduled', 'reason' => 'Εμβόλιο']);

        $hits = $this->search->search('Εμβόλιο');

        $this->assertSame('appointments', $hits[0]['table']);
        $this->assertSame('2026-11-02 11:00:00 — Λούνα', $hits[0]['label']);
    }

    public function test_the_tables_come_in_their_own_order(): void
    {
        // One word in all five: the pet, its owner, an appointment's reason, a
        // prescription written for it (found by the pet's name, as an
        // appointment is) and a material.
        $patient = $this->makePatient(['name' => 'Ζεύς']);
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-11-02 11:00:00', 'status' => 'scheduled', 'reason' => 'Ζεύς']);
        $vet = $this->create('veterinarians', ['name' => 'Ελένη', 'status' => 'active']);
        $this->create('prescriptions', ['patient_id' => $patient->patient_id, 'veterinarian_id' => $vet->veterinarian_id,
            'issued_on' => '2026-11-02']);
        $this->create('products', ['name' => 'Ζεύς', 'category' => 'consumable', 'unit' => 'τεμ.']);
        $this->create('owners', ['name' => 'Ζεύς Οικονόμου', 'phone' => '306900000002']);

        $this->assertSame(['patients', 'owners', 'appointments', 'prescriptions', 'products'],
            array_column($this->search->search('Ζεύς'), 'table'));
    }

    /**
     * A prescription is in no menu, so the box is the way in that does not go
     * through a pet: its code off a sheet a pharmacy is holding, and the words
     * it answers with name the animal it was written for.
     */
    public function test_a_prescription_is_found_by_its_code_and_names_its_animal(): void
    {
        $patient = $this->makePatient();
        $vet = $this->create('veterinarians', ['name' => 'Ελένη', 'status' => 'active']);
        $prescription = $this->create('prescriptions', ['patient_id' => $patient->patient_id,
            'veterinarian_id' => $vet->veterinarian_id, 'issued_on' => '2026-11-02']);

        // Named by the day and the animal, as an appointment is.
        $this->assertSame([['table' => 'prescriptions', 'id' => $prescription->prescription_id,
            'label' => '2026-11-02 — Λούνα']],
            $this->search->search($prescription->prescription_id));
    }

    public function test_it_takes_no_more_than_a_few_of_each_table(): void
    {
        $owner = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'phone' => '306900000001']);
        foreach (range(1, SearchService::PER_TABLE + 3) as $n) {
            $this->create('patients', ['owner_id' => $owner->owner_id, 'name' => "Λούνα $n", 'species_id' => $this->speciesId('Dog')]);
        }

        $this->assertCount(SearchService::PER_TABLE, $this->search->search('Λούνα'));
    }

    public function test_a_column_no_list_draws_is_not_searched(): void
    {
        // An owner's address is read on their card and is off every list, so it
        // is off this too (SKILLS §2: a list searches what it draws).
        $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'phone' => '306900000001', 'address' => 'Ακροπόλεως 12']);

        $this->assertSame([], $this->search->search('Ακροπόλεως'));
    }

    public function test_it_never_reaches_another_clinics_records(): void
    {
        $other = $this->otherClinic();
        Tenant::act($other->id, function () {
            $owner = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'phone' => '306900000009']);
            $this->create('patients', ['owner_id' => $owner->owner_id, 'name' => 'Λούνα', 'species_id' => $this->speciesId('Dog')]);
        });

        // This clinic has nothing of either name.
        $this->assertSame([], $this->search->search('Λούνα'));
        $this->assertSame([], $this->search->search('Παπαδοπούλου'));
    }

    /** A material with a barcode and one lot of it, as the API saves them. */
    private function shelf(): array
    {
        $records = app(RecordService::class);
        $product = $records->create('products', ['name' => 'Rabies vaccine', 'category' => 'vaccine', 'gtin' => '5012345678900'])['id'];
        $batch = $records->create('stock_batches', [
            'product_id' => $product, 'lot_number' => 'AB12', 'expiry_date' => '2027-01-31', 'received_quantity' => '10',
        ])['id'];

        return [$product, $batch];
    }

    /**
     * A material's barcode is on no list, so no text search finds it — read as
     * a pack's, it finds the material, typed off the box or scanned.
     */
    public function test_a_barcode_finds_its_material(): void
    {
        [$product] = $this->shelf();

        $found = $this->search->results('5012345678900');

        $this->assertSame([['table' => 'products', 'id' => $product, 'label' => 'Rabies vaccine']], $found['hits']);
        $this->assertSame('05012345678900', $found['pack']['gtin'] ?? null);
    }

    public function test_a_packs_2d_code_finds_its_lot_first_then_its_material(): void
    {
        [$product, $batch] = $this->shelf();

        $found = $this->search->results('0105012345678900'.'17270131'.'10AB12');

        $this->assertSame([
            ['table' => 'stock_batches', 'id' => $batch, 'label' => 'AB12 — Rabies vaccine'],
            ['table' => 'products', 'id' => $product, 'label' => 'Rabies vaccine'],
        ], $found['hits']);
    }

    /** A lot the clinic has not had: the material, and the pack's lot for the box to offer as a new batch. */
    public function test_a_lot_not_yet_received_is_said_with_its_material(): void
    {
        [$product] = $this->shelf();

        $found = $this->search->results('(01)05012345678900(17)270131(10)NEW1');

        $this->assertSame([['table' => 'products', 'id' => $product, 'label' => 'Rabies vaccine']], $found['hits']);
        $this->assertSame('NEW1', $found['pack']['lot'] ?? null);
        $this->assertSame('2027-01-31', $found['pack']['expiry'] ?? null);
        $this->assertNull($found['pack']['batch'] ?? null);
    }

    /**
     * A delivery typed in by hand under a material whose barcode nobody entered:
     * its pack's 2D code still finds the lot, by its number.
     */
    public function test_a_lot_typed_in_under_a_material_without_the_barcode_is_found_by_the_pack(): void
    {
        $records = app(RecordService::class);
        $product = $records->create('products', ['name' => 'Rabies vaccine', 'category' => 'vaccine'])['id'];
        $batch = $records->create('stock_batches', ['product_id' => $product, 'lot_number' => 'AB12', 'received_quantity' => '10'])['id'];

        $found = $this->search->results('(01)05012345678900(17)270131(10)AB12');

        $this->assertSame([['table' => 'stock_batches', 'id' => $batch, 'label' => 'AB12 — Rabies vaccine']], $found['hits']);
        $this->assertNull($found['pack']['product'] ?? null); // the barcode is still on no material: offered as a new one
    }

    public function test_a_barcode_no_material_carries_finds_nothing_and_says_the_pack(): void
    {
        $found = $this->search->results('4006381333931');

        $this->assertSame([], $found['hits']);
        $this->assertSame('04006381333931', $found['pack']['gtin'] ?? null);
        $this->assertNull($found['pack']['product'] ?? null);
    }

    public function test_a_lot_number_typed_by_hand_finds_its_batch(): void
    {
        [, $batch] = $this->shelf();

        $found = $this->search->results('AB12');

        $this->assertSame([['table' => 'stock_batches', 'id' => $batch, 'label' => 'AB12 — Rabies vaccine']], $found['hits']);
        $this->assertNull($found['pack']); // not a pack's barcode
    }
}
