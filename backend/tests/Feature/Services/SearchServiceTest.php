<?php

namespace Tests\Feature\Services;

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
}
