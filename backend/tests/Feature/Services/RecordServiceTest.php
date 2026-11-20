<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Services\RecordService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** RecordService against the real database. */
class RecordServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private RecordService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        app()->setLocale('en');
        $this->service = app(RecordService::class);
    }

    /**
     * What a card's folding headlines are written from: one count per child
     * table, **every** child and not only the ones a list's «Σχετικά» column
     * names (childCounts, which answers for a whole page of rows at once).
     * A patient's medications and prescriptions are in neither column and
     * have a headline on the card all the same.
     */
    public function test_a_cards_children_are_counted_one_per_table(): void
    {
        $patient = $this->makePatient();
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-11-02 10:00:00', 'status' => 'scheduled']);
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-11-03 10:00:00', 'status' => 'scheduled']);
        $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => '2026-11-02']);

        $counts = $this->service->cardCounts('patients', $patient->patient_id);

        $this->assertSame(2, $counts['appointments']);
        $this->assertSame(1, $counts['clinical_history']);
        // Counted though the Registry gives patients no «Σχετικά» column at all.
        $this->assertSame(0, $counts['medications']);
        $this->assertSame(0, $counts['prescriptions']);
        $this->assertSame(0, $counts['reminders']);
        // And a record of another table is nobody's child here.
        $this->assertArrayNotHasKey('owners', $counts);

        // The same numbers come with the record when it is asked for them.
        $shown = $this->service->show('patients', $patient->patient_id, true);
        $this->assertSame($counts, $shown['children']);
        $this->assertArrayNotHasKey('children', $this->service->show('patients', $patient->patient_id));
    }

    public function test_registry_details_a_sterilization_date_only_while_sterilized(): void
    {
        $owner = $this->service->create('owners', ['name' => 'Μαρία'])['id'];
        $base = ['owner_id' => $owner, 'name' => 'Λούνα', 'species_id' => $this->speciesId('Dog'), 'date_of_birth' => '2021-04-12'];
        $refused = function (array $data, string $message) use ($base) {
            try {
                $this->service->create('patients', $data + $base);
                $this->fail($message);
            } catch (RecordException $e) {
                $this->assertSame([$message], $e->errors);
            }
        };

        $p = $this->service->create('patients', $base + ['sterilized' => 'yes', 'sterilized_on' => '2022-03-15', 'color' => 'Λευκό', 'passport_number' => 'GR01-1']);
        $this->assertSame(['2022-03-15', 'Λευκό', 'GR01-1'], [$p['data']['sterilized_on'], $p['data']['color'], $p['data']['passport_number']]);

        // Not sterilized any more (or never): the date goes, whatever was sent.
        $this->assertNull($this->service->update('patients', $p['id'], $base + ['sterilized' => 'no'])['sterilized_on']);
        $this->assertNull($this->service->create('patients', $base + ['sterilized_on' => '2022-03-15'])['data']['sterilized_on']);

        $refused(['sterilized' => 'yes', 'sterilized_on' => now()->addDay()->format('Y-m-d')], '«Sterilization date» can\'t be in the future');
        $refused(['sterilized' => 'yes', 'sterilized_on' => '2020-01-01'], '«Sterilization date» can\'t be before «date of birth»');

        // The other way round: a date of birth moved after the sterilization date names the date of birth.
        $s = $this->service->create('patients', $base + ['sterilized' => 'yes', 'sterilized_on' => '2022-03-15']);
        try {
            $this->service->update('patients', $s['id'], ['date_of_birth' => '2023-01-01'] + $s['data']);
            $this->fail('expected the date of birth to be refused');
        } catch (RecordException $e) {
            $this->assertSame(['«Date Of Birth» can\'t be after «sterilization date»'], $e->errors); // (the column's label)
        }
        // Born the same day it was sterilized is allowed; unchanged dates stay valid.
        $this->assertSame('2022-03-15', $this->service->update('patients', $s['id'], ['date_of_birth' => '2022-03-15'] + $s['data'])['date_of_birth']);
        // A pet passport number belongs to one animal (of this clinic).
        $refused(['passport_number' => 'GR01-1'], 'Duplicate value: Passport number must be unique.');
    }

    public function test_pet_gov_details_are_kept_only_where_they_apply(): void
    {
        $owner = $this->service->create('owners', ['name' => 'Μαρία', 'landline' => '2310 222-333', 'municipality' => 'Θεσσαλονίκης', 'postal_code' => '54622'])['data'];
        $this->assertSame(['2310222333', 'Θεσσαλονίκης', '54622'], [$owner['landline'], $owner['municipality'], $owner['postal_code']]);
        $base = ['owner_id' => $owner['owner_id'], 'name' => 'Λούνα', 'species_id' => $this->speciesId('Dog'), 'date_of_birth' => '2021-04-12'];

        // Not sterilized: the ΕΦΑΓΥΖΣ sample; a disease: its last test (any disease), the titre (leishmaniasis only).
        $p = $this->service->create('patients', $base + ['sterilized' => 'no', 'sample_sent_on' => '2022-01-10', 'sample_code' => 'EF-1',
            'serious_disease' => 'leishmaniasis', 'disease_tested_on' => '2026-09-01', 'antibody_titer' => '1:160',
            'special_role' => 'breeding', 'breeding_approval' => 'ΕΚ-77', 'mutilated' => 'no', 'rabies_vaccinated_on' => '2026-03-02'])['data'];
        $this->assertSame(['2022-01-10', 'EF-1', '2026-09-01', '1:160', 'ΕΚ-77'],
            [$p['sample_sent_on'], $p['sample_code'], $p['disease_tested_on'], $p['antibody_titer'], $p['breeding_approval']]);

        // Rabies instead: the test date stays (only_if with several values), the titre goes; sterilized: the sample goes.
        $u = $this->service->update('patients', $p['patient_id'], ['serious_disease' => 'rabies', 'sterilized' => 'yes', 'sterilized_on' => '2022-05-01',
            'special_role' => 'therapy'] + $p);
        $this->assertSame(['2026-09-01', null, null, null, null], [$u['disease_tested_on'], $u['antibody_titer'], $u['sample_sent_on'], $u['sample_code'], $u['breeding_approval']]);
        // No disease: its test date goes too.
        $this->assertNull($this->service->update('patients', $p['patient_id'], ['serious_disease' => null] + $u)['disease_tested_on']);

        foreach ([
            [['died_on' => now()->addDay()->format('Y-m-d')], '«Date of death» can\'t be in the future'],
            [['died_on' => '2020-01-01'], '«Date of death» can\'t be before «date of birth»'],
            [['rabies_vaccinated_on' => '2019-05-05'], '«Last rabies vaccination» can\'t be before «date of birth»'],
            [['date_of_birth' => now()->addYear()->format('Y-m-d')], '«Date Of Birth» can\'t be in the future'],
        ] as [$data, $message]) {
            try {
                $this->service->create('patients', $data + $base);
                $this->fail($message);
            } catch (RecordException $e) {
                $this->assertSame([$message], $e->errors);
            }
        }
    }

    public function test_create_update_show_delete_round_trip(): void
    {
        $owner = $this->service->create('owners', ['name' => 'Μαρία', 'email' => 'm@example.com']);
        $this->assertSame('O001', $owner['id']);

        // CSV-only name aliases ('species' => 'Dog') are not accepted through the API: IDs are required.
        try {
            $this->service->create('patients', ['owner_id' => 'O001', 'name' => 'Λούνα', 'species' => 'Dog']);
            $this->fail('expected 422');
        } catch (RecordException $e) {
            $this->assertSame(['The field «Species» is required'], $e->errors);
        }

        $patient = $this->service->create('patients', ['owner_id' => 'O001', 'name' => 'Λούνα', 'species_id' => $this->speciesId('Dog'),
            'breed_id' => $this->breedId('Dog', 'Mixed'), 'sex' => 'Θηλυκό']);
        $this->assertSame(['P001', $this->breedId('Dog', 'Mixed'), 'Female'], [$patient['id'], $patient['data']['breed_id'], $patient['data']['sex']]);

        $updated = $this->service->update('patients', 'P001', ['owner_id' => 'O001', 'name' => 'Λούνα Β', 'species_id' => $this->speciesId('Dog')]);
        $this->assertSame('Λούνα Β', $updated['name']);
        $this->assertSame('Μαρία', $this->service->show('patients', 'P001')['labels']['owner_id']['O001']);

        // Deleting the owner deletes their pet too (ON DELETE CASCADE).
        $this->service->delete('owners', 'O001');
        $this->assertDatabaseCount('owners', 0);
        $this->assertDatabaseCount('patients', 0);
    }

    /**
     * Nothing deletes an appointment, a visit, a charge or a use of a material:
     * each loses its link and keeps the name of what it was about, in the words
     * a dropdown offered it in. Here the whole chain goes — the owner takes the
     * pet with them, and what was done to the pet stands under the pet's name.
     */
    public function test_what_was_done_and_charged_outlives_the_pet_the_visit_and_the_material(): void
    {
        $patient = $this->makePatient();
        $appointment = $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-10-20 09:00:00',
            'status' => 'completed', 'room_id' => $this->roomId()]);
        $visit = $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => '2026-10-20',
            'appointment_id' => $appointment->appointment_id, 'complaint' => 'Εμβόλιο']);
        $charge = $this->create('charges', ['record_id' => $visit->record_id, 'description' => 'Εμβολιασμός', 'quantity' => 1, 'price' => '30.00']);
        $product = $this->create('products', ['name' => 'Αμοξικιλλίνη', 'category' => 'medicine', 'unit' => 'ml']);
        $batch = $this->create('stock_batches', ['product_id' => $product->product_id, 'lot_number' => 'LOT-7',
            'received_date' => '2026-10-01', 'received_quantity' => 10]);
        $use = $this->create('stock_usage', ['record_id' => $visit->record_id, 'product_id' => $product->product_id,
            'batch_id' => $batch->batch_id, 'quantity' => 1]);

        // The owner, and the pet with them: both of their records stand.
        $this->service->delete('owners', $patient->owner_id);
        $this->assertDatabaseCount('patients', 0);
        foreach (['appointments' => $appointment->appointment_id, 'clinical_history' => $visit->record_id] as $table => $id) {
            $row = $this->service->show($table, $id)['data'];
            $this->assertNull($row['patient_id'], "$table lost its pet");
            // The pet's own name and its owner's, as the dropdown said it.
            $this->assertSame('Λούνα — Μαρία Παπαδοπούλου', $row['patient_name']);
        }

        // The visit: its charge and the material used stand, under its name — which
        // is the one the visit itself kept of the pet, so nothing of the chain is lost.
        $visitName = '2026-10-20 — Λούνα — Μαρία Παπαδοπούλου';
        $this->service->delete('clinical_history', $visit->record_id);
        $billed = $this->service->show('charges', $charge->charge_id)['data'];
        $this->assertSame([null, $visitName], [$billed['record_id'], $billed['record_name']]);
        $kept = $this->service->show('stock_usage', $use->usage_id)['data'];
        $this->assertSame([null, $visitName], [$kept['record_id'], $kept['record_name']]);

        // The lot, then the material itself: a use says what was given all the same.
        $this->service->delete('stock_batches', $batch->batch_id);
        $this->service->delete('products', $product->product_id);
        $kept = $this->service->show('stock_usage', $use->usage_id)['data'];
        $this->assertSame([null, 'LOT-7 — Αμοξικιλλίνη', null, 'Αμοξικιλλίνη'],
            [$kept['batch_id'], $kept['batch_name'], $kept['product_id'], $kept['product_name']]);
    }

    /** A kept name is what a **deleted** record left: saving the link again clears it. */
    public function test_choosing_another_record_clears_the_name_kept_of_the_deleted_one(): void
    {
        $patient = $this->makePatient();
        $vet = $this->create('veterinarians', ['name' => 'Δρ. Τεστ', 'status' => 'active']);
        $appointment = $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-10-20 09:00:00',
            'status' => 'scheduled', 'veterinarian_id' => $vet->veterinarian_id, 'room_id' => $this->roomId()]);

        $this->service->delete('veterinarians', $vet->veterinarian_id);
        $this->assertSame('Δρ. Τεστ', $this->service->show('appointments', $appointment->appointment_id)['data']['veterinarian_name']);

        // Saved with no vet at all: an empty box is the clinic's own doing and must not
        // read as a vet who has been deleted.
        $this->service->update('appointments', $appointment->appointment_id, ['patient_id' => $patient->patient_id,
            'start_time' => '2026-10-20 09:00:00', 'status' => 'scheduled', 'veterinarian_id' => null, 'room_id' => $this->roomId()]);
        $this->assertNull($this->service->show('appointments', $appointment->appointment_id)['data']['veterinarian_name']);
    }

    public function test_list_with_search_sort_labels_and_counts(): void
    {
        $patient = $this->makePatient();
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-10-20 09:00:00', 'status' => 'completed']);

        $opt = $this->service->listOptions('patients', ['q' => 'μαρια', 'sort' => 'owner_id', 'dir' => 'desc']);
        $page = $this->service->list('patients', $opt, 0, 25);
        $this->assertSame(1, $page['total']);
        $this->assertSame('Μαρία Παπαδοπούλου', $page['labels']['owner_id'][$patient->owner_id]);
        // An animal's own records are the parts of its card, so its list links to
        // none of them and counts none of them either (the Registry's 'related').
        $this->assertSame([], $page['counts']);

        // A list that does link to its children counts those: an owner's animals.
        $owners = $this->service->list('owners', $this->service->listOptions('owners', []), 0, 25);
        $this->assertSame([$patient->owner_id => 1], $owners['counts']['patients']);
    }

    /**
     * A list searched in Latin letters (App\Support\Greeklish): the animal's
     * own name through the column, whose it is through the linked name, and an
     * **option** through its label in the reader's language — «thiliko» is
     * Θηλυκό, which is a code of its own ('Female') in the row and matched
     * where the labels are, in PHP.
     */
    public function test_a_list_is_searched_in_latin_letters_too(): void
    {
        $patient = $this->makePatient(['sex' => 'Female']);
        // Another animal, another owner and the other option, so each of the
        // three questions below has exactly one right answer.
        $other = $this->create('owners', ['name' => 'Γιώργος Οικονόμου', 'phone' => '306900000002']);
        $this->create('patients', ['owner_id' => $other->owner_id, 'name' => 'Ρόκυ',
            'species_id' => $this->speciesId('Dog'), 'sex' => 'Male']);

        foreach (['louna', 'papadopoulou', 'thiliko'] as $typed) {
            $page = $this->service->list('patients', $this->service->listOptions('patients', ['q' => $typed]), 0, 25);
            $this->assertSame([$patient->patient_id], array_column($page['data'], 'patient_id'), "«{$typed}»");
        }
    }

    public function test_a_species_is_named_in_the_language_the_app_is_read_in(): void
    {
        // [294] A clinic reading the app in English is shown «Dog» wherever a
        // patient says what it is — a list's linked column, a dropdown, the
        // line under a card's heading — and «Σκύλος» where it reads Greek.
        // Both come from the same rows: the reference species and breeds ship
        // with a name of each (database/data/reference_data.php).
        $patient = $this->makePatient(['breed_id' => $this->breedId('Dog', 'Mixed')]);
        $dog = $this->speciesId('Dog');

        app()->setLocale('en');
        $english = $this->service->list('patients', $this->service->listOptions('patients', []), 0, 25);
        $this->assertSame('Dog', $english['labels']['species_id'][$dog]);
        $this->assertSame('Mixed', $english['labels']['breed_id'][$patient->breed_id]);
        $this->assertContains('Dog', array_column($this->service->options('species'), 'label'));

        app()->setLocale('el');
        $greek = $this->service->list('patients', $this->service->listOptions('patients', []), 0, 25);
        $this->assertSame('Σκύλος', $greek['labels']['species_id'][$dog]);
        $this->assertSame('Ημίαιμο', $greek['labels']['breed_id'][$patient->breed_id]);
        $this->assertContains('Σκύλος', array_column($this->service->options('species'), 'label'));
    }

    public function test_a_species_the_clinic_added_itself_is_named_by_the_name_it_was_given(): void
    {
        // Nothing to fall back to but the one name there is, in whatever
        // language it was typed in.
        $species = $this->service->create('species', ['name' => 'Αλπακά'])['id'];
        $patient = $this->makePatient(['species_id' => $species]);

        app()->setLocale('en');
        $page = $this->service->list('patients', $this->service->listOptions('patients', []), 0, 25);

        $this->assertSame('Αλπακά', $page['labels']['species_id'][$species]);
        $this->assertNotEmpty($patient->patient_id);
    }

    public function test_the_species_table_itself_reads_what_is_stored(): void
    {
        // Its own list and its own card show the clinic's columns side by side
        // — the name and the English name — because that is what it typed and
        // what the next save writes back [294].
        app()->setLocale('en');
        $page = $this->service->list('species', $this->service->listOptions('species', []), 0, 25);
        $dog = collect($page['data'])->firstWhere('species_id', $this->speciesId('Dog'));

        $this->assertSame('Σκύλος', $dog['name']);
        $this->assertSame('Dog', $dog['name_en']);
        $this->assertSame('Σκύλος', $this->service->show('species', $this->speciesId('Dog'))['data']['name']);
    }

    public function test_options_and_next_id(): void
    {
        $patient = $this->makePatient();
        $this->assertSame('Λούνα — Μαρία Παπαδοπούλου', $this->service->options('patients')[0]['label']);
        $this->assertSame('P002', $this->service->nextId('patients'));
        $this->assertSame($this->speciesId('Dog'), collect($this->service->options('breeds'))->firstWhere('id', $this->breedId('Dog', 'Mixed'))['parent']);
        // The one owner there is, so no namesake to tell apart — her phone is on
        // the option all the same ('detail_always'), while the lists above show
        // the plain name.
        $this->assertSame([$patient->owner_id => 'Μαρία Παπαδοπούλου (306900000001)'],
            $this->service->optionLabels('owners'));

        // The owner shown under a patient's own owner field: itself, with the
        // contact details, for a link beside the dropdown ('show_contact').
        $this->assertSame(['id' => $patient->owner_id, 'table' => 'owners', 'label' => 'Μαρία Παπαδοπούλου',
            'contact' => ['306900000001', 'maria@example.com']], $this->service->options('owners')[0]['info']);
    }

    public function test_an_appointments_dropdown_names_the_pet_and_its_owner(): void
    {
        $patient = $this->makePatient();
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-11-02 11:00:00', 'status' => 'scheduled']);

        // An hour on its own says nothing about whose appointment it is, so the
        // pet follows it and the owner follows the pet — two hops, the second
        // through the patients table's own 'option_with'. It is also what the
        // box is searched by, so «Λούνα» or «Παπαδοπούλου» finds the hour.
        $this->assertSame('2026-11-02 11:00:00 — Λούνα — Μαρία Παπαδοπούλου',
            $this->service->options('appointments')[0]['label']);
    }

    public function test_a_visits_dropdown_names_the_pet_and_its_owner_and_a_batchs_its_material(): void
    {
        $patient = $this->makePatient();
        $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => '2026-10-20']);
        $product = $this->create('products', ['name' => 'Αμοξικιλλίνη', 'category' => 'medicine', 'unit' => 'pcs', 'stock' => 10]);
        $this->create('stock_batches', ['product_id' => $product->product_id, 'lot_number' => 'LOT-7',
            'expiry_date' => '2027-01-31', 'received_quantity' => 10]);

        // A date names a visit as poorly as an hour names an appointment, and a lot
        // number says nothing at all about what is in the box.
        $this->assertSame('2026-10-20 — Λούνα — Μαρία Παπαδοπούλου', $this->service->options('clinical_history')[0]['label']);
        $this->assertSame('LOT-7 — Αμοξικιλλίνη', $this->service->options('stock_batches')[0]['label']);
    }

    public function test_a_visits_appointment_is_one_of_its_own_pets(): void
    {
        $luna = $this->makePatient();
        $other = $this->create('patients', ['owner_id' => $luna->owner_id, 'name' => 'Ρόκυ', 'species_id' => $this->speciesId('Dog')]);
        $hers = $this->create('appointments', ['patient_id' => $luna->patient_id, 'start_time' => '2026-11-02 11:00:00', 'status' => 'scheduled']);
        $his = $this->create('appointments', ['patient_id' => $other->patient_id, 'start_time' => '2026-11-03 09:00:00', 'status' => 'scheduled']);

        // What the dropdown filters by: the appointment's own patient, so choosing
        // Λούνα leaves only hers (shared/combobox.ts reads this 'parent').
        $options = collect($this->service->options('appointments'))->keyBy('id');
        $this->assertSame($luna->patient_id, $options[$hers->appointment_id]['parent']);
        $this->assertSame($other->patient_id, $options[$his->appointment_id]['parent']);

        // And the server refuses the pair the dropdown would never have offered.
        $visit = $this->service->create('clinical_history',
            ['patient_id' => $luna->patient_id, 'visit_date' => '2026-11-02', 'appointment_id' => $hers->appointment_id]);
        $this->assertSame($hers->appointment_id, $visit['data']['appointment_id']);
        try {
            $this->service->create('clinical_history',
                ['patient_id' => $luna->patient_id, 'visit_date' => '2026-11-03', 'appointment_id' => $his->appointment_id]);
            $this->fail('a visit took another pet\'s appointment');
        } catch (RecordException $e) {
            $this->assertSame(['«Appointment» does not belong to the selected «patient»'], $e->errors);
        }
    }

    public function test_a_list_with_no_related_column_reads_no_counts(): void
    {
        $patient = $this->makePatient();
        $entry = $this->create('ledger_entries', ['kind' => 'income', 'entry_date' => '2026-11-01', 'category' => 'services',
            'description' => 'Εμβόλιο', 'amount' => '40.00', 'status' => 'unpaid', 'owner_id' => $patient->owner_id]);
        $this->create('payments', ['entry_id' => $entry->entry_id, 'paid_on' => '2026-11-01', 'amount' => '40.00', 'method' => 'cash']);
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-11-02 11:00:00', 'status' => 'scheduled']);

        // The entry's payments are recorded on its own card, so its list has no
        // «Related» column — and then counting what the column would show is a
        // query per page for nothing. An animal's list says the same of all five
        // of its children.
        $this->assertSame([], $this->service->childCounts('ledger_entries', [$entry->entry_id]));
        $this->assertSame([], $this->service->childCounts('patients', [$patient->patient_id]));

        // A table that does have the column gets them — and **only** the children
        // it names: an owner's animals, never the entries of the books against them.
        $counts = $this->service->childCounts('owners', [$patient->owner_id]);
        $this->assertSame(['patients'], array_keys($counts));
        $this->assertSame([$patient->owner_id => 1], $counts['patients']);
    }

    /**
     * The room an appointment is booked into, end to end: filled in when it is
     * left out, kept when the record is saved again, and asked for once the room
     * it had has been deleted.
     */
    public function test_the_room_fills_itself_in_and_is_then_kept(): void
    {
        $patient = $this->makePatient()->patient_id;
        $base = ['patient_id' => $patient, 'start_time' => '2026-11-02T10:00', 'status' => 'scheduled'];

        $created = $this->service->create('appointments', $base);
        $this->assertSame('W001', $created['data']['room_id']);
        $this->assertSame($this->user->id, (int) Tenant::table('appointments')
            ->where('appointment_id', $created['id'])->value('room_user_id'));

        // Saved again without naming it: still the room it was in.
        $surgery = $this->service->create('rooms', ['name' => 'Χειρουργείο'])['id'];
        $this->service->update('appointments', $created['id'], $base + ['room_id' => $surgery]);
        $this->assertSame($surgery, $this->service->update('appointments', $created['id'], $base)['room_id']);

        // Its room deleted, the appointment stands — and the next save asks for one.
        $this->service->delete('rooms', $surgery);
        $this->assertNull($this->service->show('appointments', $created['id'])['data']['room_id']);
        $this->assertSame('W001', $this->service->update('appointments', $created['id'], $base)['room_id']);
    }

    public function test_the_last_room_cannot_be_deleted_but_a_renamed_one_is_an_ordinary_edit(): void
    {
        $this->assertSame('Room 1', $this->service->show('rooms', 'W001')['data']['name']);
        $this->assertSame('Χειρουργείο 1', $this->service->update('rooms', 'W001', ['name' => 'Χειρουργείο 1'])['name']);

        try {
            $this->service->delete('rooms', 'W001');
            $this->fail('expected 409');
        } catch (RecordException $e) {
            $this->assertSame(409, $e->status);
        }

        // With a second one there, either may go.
        $second = $this->service->create('rooms', ['name' => 'Αίθουσα 2'])['id'];
        $this->service->delete('rooms', $second);
        $this->assertSame(1, Tenant::table('rooms')->count());
    }

    public function test_dropdown_labels_are_cached_only_for_one_request(): void
    {
        $this->makePatient();
        $this->assertCount(1, app(RecordService::class)->optionLabels('owners'));
        $this->create('owners', ['name' => 'Νέος']);
        $this->assertCount(1, app(RecordService::class)->optionLabels('owners'), 'same request: cached');

        $this->app->forgetScopedInstances(); // what happens between requests
        Tenant::set($this->user->id); // (the next request's user)
        $this->assertCount(2, app(RecordService::class)->optionLabels('owners'));
    }

    /**
     * A field another one decides (the Registry's 'forced'): an owner who
     * wants no messages is invited to nothing, whatever the save says —
     * «No» chosen in it, or already stored and left out of it. Said «Yes»
     * again, the invitation is the clinic's to choose once more.
     */
    public function test_an_owner_who_wants_no_messages_is_invited_to_nothing(): void
    {
        $invite = fn (string $id) => Tenant::table('owners')->where('owner_id', $id)->value('portal_invite');

        // Each read in its own variable: PHPStan takes two identical calls for one value.
        $owner = $this->service->create('owners', ['name' => 'Μαρία', 'notify' => 'no', 'portal_invite' => 'yes'])['id'];
        $created = $invite($owner);
        $this->assertSame('no', $created);

        // «No» stored and the save leaving it out (an API call, an import).
        $this->service->update('owners', $owner, ['name' => 'Μαρία', 'portal_invite' => 'yes']);
        $leftOut = $invite($owner);
        $this->assertSame('no', $leftOut);

        $this->service->update('owners', $owner, ['name' => 'Μαρία', 'notify' => 'yes', 'portal_invite' => 'yes']);
        $again = $invite($owner);
        $this->assertSame('yes', $again);

        // «No» chosen in the same save as an invitation.
        $this->service->update('owners', $owner, ['name' => 'Μαρία', 'notify' => 'no', 'portal_invite' => 'yes']);
        $chosen = $invite($owner);
        $this->assertSame('no', $chosen);
    }
}
