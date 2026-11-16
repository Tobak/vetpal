<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Services\PrescriptionService;
use App\Services\RecordService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class PrescriptionServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private string $patient;

    private string $vet;

    protected function setUp(): void
    {
        parent::setUp();
        // The dates in here are the whole point of the feature, so they are
        // pinned rather than left to the day the suite happens to run.
        Carbon::setTestNow('2026-11-15 10:00:00');
        $this->seedClinic();
        $this->patient = $this->makePatient()->patient_id;
        $this->vet = app(RecordService::class)->create('veterinarians',
            ['name' => 'Ελένη Παπαδοπούλου', 'license_number' => 'ΓΕΩΤΕΕ 12345', 'status' => 'active'])['id'];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<int, array<string, mixed>>  $items */
    private function save(?string $id, array $items, array $input = []): array
    {
        return app(PrescriptionService::class)->save($id, $input + [
            'patient_id' => $this->patient, 'veterinarian_id' => $this->vet, 'issued_on' => '2026-11-15',
        ], $items);
    }

    public function test_a_prescription_with_its_medicines_is_valid_three_weeks(): void
    {
        $saved = $this->save(null, [
            ['medicine' => 'Μελοξικάμη', 'strength' => '1,5 mg/ml', 'dose' => '0,4 ml', 'frequency' => 'μία φορά την ημέρα'],
            ['medicine' => 'Ομεπραζόλη', 'quantity' => '1 κουτί'],
        ]);

        $this->assertSame('2026-12-06', $saved['data']['valid_until']); // 15 Nov + 21 days
        $this->assertSame(['Μελοξικάμη', 'Ομεπραζόλη'],
            DB::table('prescription_items')->where('prescription_id', $saved['id'])->orderBy('item_id')->pluck('medicine')->all());
    }

    public function test_an_antimicrobial_among_them_makes_it_five_days(): void
    {
        $saved = $this->save(null, [
            ['medicine' => 'Μελοξικάμη'],
            ['medicine' => 'Αμοξικιλλίνη', 'antimicrobial' => 'yes'],
        ]);

        $this->assertSame('2026-11-20', $saved['data']['valid_until']); // 15 Nov + 5 days
    }

    public function test_taking_the_antimicrobial_off_gives_the_three_weeks_back(): void
    {
        $saved = $this->save(null, [['medicine' => 'Αμοξικιλλίνη', 'antimicrobial' => 'yes']]);
        $this->assertSame('2026-11-20', $saved['data']['valid_until']);

        $item = DB::table('prescription_items')->where('prescription_id', $saved['id'])->value('item_id');
        $again = $this->save($saved['id'], [['item_id' => $item, 'medicine' => 'Αμοξικιλλίνη', 'antimicrobial' => 'no']]);

        $this->assertSame('2026-12-06', $again['data']['valid_until']);
    }

    public function test_edited_rows_replace_the_medicines_and_another_prescriptions_row_is_ignored(): void
    {
        $saved = $this->save(null, [['medicine' => 'Μελοξικάμη'], ['medicine' => 'Ομεπραζόλη']]);
        $items = DB::table('prescription_items')->where('prescription_id', $saved['id'])->orderBy('item_id')->pluck('item_id')->all();

        // Keep the first (renamed), drop the second, add one; an item_id that is
        // not this prescription's is written as a new row rather than moved.
        $this->save($saved['id'], [
            ['item_id' => $items[0], 'medicine' => 'Μελοξικάμη 1,5 mg/ml'],
            ['item_id' => 'N999', 'medicine' => 'Γκαβαπεντίνη'],
        ]);

        $this->assertSame(['Μελοξικάμη 1,5 mg/ml', 'Γκαβαπεντίνη'],
            DB::table('prescription_items')->where('prescription_id', $saved['id'])->orderBy('item_id')->pluck('medicine')->all());
        $this->assertFalse(DB::table('prescription_items')->where('item_id', $items[1])->exists());
    }

    public function test_a_refused_medicine_saves_nothing_and_is_numbered(): void
    {
        try {
            $this->save(null, [['medicine' => 'Μελοξικάμη'], ['medicine' => str_repeat('α', 200)]]);
            $this->fail('a medicine 200 characters long was accepted');
        } catch (RecordException $e) {
            $this->assertCount(1, $e->errors);
            $this->assertStringStartsWith('Medicine 2: ', $e->errors[0]);
        }
        $this->assertSame(0, DB::table('prescriptions')->count());
        $this->assertSame(0, DB::table('prescription_items')->count());
    }

    public function test_a_prescription_naming_no_medicine_is_refused(): void
    {
        try {
            $this->save(null, []);
            $this->fail('a prescription with no medicines was accepted');
        } catch (RecordException $e) {
            $this->assertSame(['A prescription needs at least one medicine.'], $e->errors);
        }
        $this->assertSame(0, DB::table('prescriptions')->count());
    }

    public function test_emptying_the_medicines_of_a_saved_prescription_is_refused_and_leaves_them(): void
    {
        $saved = $this->save(null, [['medicine' => 'Μελοξικάμη']]);
        try {
            $this->save($saved['id'], []);
            $this->fail('the last medicine was taken off');
        } catch (RecordException $e) {
            $this->assertSame(['A prescription needs at least one medicine.'], $e->errors);
        }
        $this->assertSame(1, DB::table('prescription_items')->where('prescription_id', $saved['id'])->count());
    }

    /* ---------------------------------- what the animal takes at home */

    public function test_a_ticked_medicine_becomes_a_medication_once_and_only_once(): void
    {
        $saved = $this->save(null, [
            ['medicine' => 'Αμοξικιλλίνη', 'strength' => '250 mg', 'dose' => '1 δισκίο', 'frequency' => 'ανά 12 ώρες',
                'route' => 'oral', 'days' => '7', 'warnings' => 'Με τροφή', 'add_to_medications' => 'yes'],
            ['medicine' => 'Μελοξικάμη', 'add_to_medications' => 'no'], // unticked: nothing of it at home
        ]);

        $medications = DB::table('medications')->get();
        $this->assertCount(1, $medications);
        $this->assertSame('Αμοξικιλλίνη 250 mg', $medications[0]->drug);
        $this->assertSame('1 δισκίο', $medications[0]->dose);
        $this->assertSame('ανά 12 ώρες', $medications[0]->frequency);
        $this->assertSame('oral', $medications[0]->route);
        $this->assertSame('2026-11-15', $medications[0]->start_date);
        $this->assertSame('2026-11-21', $medications[0]->end_date); // the seventh day, not the eighth
        $this->assertSame('Με τροφή', $medications[0]->notes);
        $this->assertSame($this->patient, $medications[0]->patient_id);

        // The line remembers what it made, so saving again makes no second one.
        $item = DB::table('prescription_items')->where('medicine', 'Αμοξικιλλίνη')->first();
        $this->assertSame($medications[0]->medication_id, $item->medication_id);

        $this->save($saved['id'], [
            ['item_id' => $item->item_id, 'medicine' => 'Αμοξικιλλίνη', 'strength' => '250 mg', 'add_to_medications' => 'yes'],
        ]);
        $this->assertSame(1, DB::table('medications')->count());
    }

    public function test_a_single_day_course_is_left_without_an_end_date(): void
    {
        // A medication must end after it starts (App\Services\MedicationService),
        // so a course that stops the day it starts is left ongoing instead.
        $this->save(null, [['medicine' => 'Δεξαμεθαζόνη', 'days' => '1', 'add_to_medications' => 'yes']]);

        $medication = DB::table('medications')->first();
        $this->assertSame('2026-11-15', $medication->start_date);
        $this->assertNull($medication->end_date);
    }

    public function test_a_medicine_that_says_nothing_goes_home_all_the_same(): void
    {
        // The tick starts ticked (Registry, and the column's own default for a row
        // written without it): a prescription is written when the medicine is
        // supplied rather than given here, so the animal takes it at home.
        $this->save(null, [['medicine' => 'Μελοξικάμη', 'dose' => '0,4 ml']]);

        $medication = DB::table('medications')->first();
        $this->assertNotNull($medication, 'the line said nothing and nothing went home');
        $this->assertSame('Μελοξικάμη', $medication->drug);
        $this->assertSame('0,4 ml', $medication->dose);
    }

    public function test_ticking_it_later_makes_the_medication_then(): void
    {
        $saved = $this->save(null, [['medicine' => 'Αμοξικιλλίνη', 'add_to_medications' => 'no']]);
        $this->assertSame(0, DB::table('medications')->count());

        $item = DB::table('prescription_items')->where('prescription_id', $saved['id'])->value('item_id');
        $this->save($saved['id'], [['item_id' => $item, 'medicine' => 'Αμοξικιλλίνη', 'add_to_medications' => 'yes']]);

        $this->assertSame(1, DB::table('medications')->count());
    }

    /* --------------------------------------------------- the warning */

    public function test_the_warning_says_how_long_it_is_good_for_and_why(): void
    {
        $service = app(PrescriptionService::class);
        $plain = $this->save(null, [['medicine' => 'Μελοξικάμη']]);
        $this->assertSame(['Valid until 2026-12-06 — three weeks.'], $service->rowWarnings($plain['data']));

        $anti = $this->save(null, [['medicine' => 'Αμοξικιλλίνη', 'antimicrobial' => 'yes']]);
        $this->assertSame(['Valid until 2026-11-20 — five days, because it names an antimicrobial.'],
            $service->rowWarnings($anti['data']));
    }

    /* --------------------------------- what outlives what it was about */

    public function test_a_deleted_pet_leaves_the_prescription_under_the_name_it_kept(): void
    {
        $saved = $this->save(null, [['medicine' => 'Μελοξικάμη']]);
        app(RecordService::class)->delete('patients', $this->patient);

        $row = DB::table('prescriptions')->where('prescription_id', $saved['id'])->first();
        $this->assertNotNull($row, 'the prescription went with the pet');
        $this->assertNull($row->patient_id);
        $this->assertStringContainsString('Λούνα', (string) $row->patient_name);
        $this->assertSame(1, DB::table('prescription_items')->count());
    }

    public function test_deleting_a_prescription_takes_its_medicines_with_it(): void
    {
        $saved = $this->save(null, [['medicine' => 'Μελοξικάμη'], ['medicine' => 'Ομεπραζόλη']]);
        app(RecordService::class)->delete('prescriptions', $saved['id']);

        $this->assertSame(0, DB::table('prescription_items')->count());
    }

    public function test_deleting_one_medicine_works_the_validity_out_again(): void
    {
        $saved = $this->save(null, [['medicine' => 'Μελοξικάμη'], ['medicine' => 'Αμοξικιλλίνη', 'antimicrobial' => 'yes']]);
        $this->assertSame('2026-11-20', $saved['data']['valid_until']);

        $antimicrobial = DB::table('prescription_items')->where('antimicrobial', 'yes')->value('item_id');
        app(RecordService::class)->delete('prescription_items', $antimicrobial);

        $this->assertSame('2026-12-06', DB::table('prescriptions')->where('prescription_id', $saved['id'])->value('valid_until'));
    }

    public function test_a_prescription_written_through_the_generic_api_is_stamped_once_a_medicine_is_added(): void
    {
        // The validity is a listener's doing (App\Listeners\StampValidity), not the
        // card's endpoint: a row written any other way is dated all the same.
        $records = app(RecordService::class);
        $id = $records->create('prescriptions',
            ['patient_id' => $this->patient, 'veterinarian_id' => $this->vet, 'issued_on' => '2026-11-15'])['id'];
        $this->assertNull(DB::table('prescriptions')->where('prescription_id', $id)->value('valid_until'));

        $records->create('prescription_items', ['prescription_id' => $id, 'medicine' => 'Αμοξικιλλίνη', 'antimicrobial' => 'yes']);
        $this->assertSame('2026-11-20', DB::table('prescriptions')->where('prescription_id', $id)->value('valid_until'));
    }

    public function test_the_validity_cannot_be_typed_in(): void
    {
        // It is readonly in the Registry, so a save that names it is ignored and
        // the date stays the law's (App\Services\RecordService::normalize).
        $saved = $this->save(null, [['medicine' => 'Μελοξικάμη']], ['valid_until' => '2030-01-01']);

        $this->assertSame('2026-12-06', $saved['data']['valid_until']);
    }

    /* -------------------------------------------------- the printed sheet */

    public function test_the_document_carries_the_animal_the_owner_the_vet_and_the_letterhead(): void
    {
        $this->user->forceFill(['address' => 'Λ. Αλεξάνδρας 12', 'town' => 'Αθήνα', 'postal_code' => '11473',
            'phone' => '2106543210', 'vat_number' => '094014201'])->save();
        $saved = $this->save(null, [['medicine' => 'Αμοξικιλλίνη', 'strength' => '250 mg']]);

        $document = app(PrescriptionService::class)->document($saved['id'], $this->user);

        $this->assertSame($saved['id'], $document['prescription']['prescription_id']);
        $this->assertSame('Λούνα', $document['prescription']['patient']);
        $this->assertSame('Μαρία Παπαδοπούλου', $document['prescription']['owner']);
        $this->assertSame('Ελένη Παπαδοπούλου', $document['prescription']['vet']);
        $this->assertSame('ΓΕΩΤΕΕ 12345', $document['prescription']['vet_license_number']);
        $this->assertSame('Λ. Αλεξάνδρας 12', $document['practice']['address']);
        $this->assertSame('094014201', $document['practice']['vat_number']);
        $this->assertCount(1, $document['items']);
        $this->assertSame('Αμοξικιλλίνη', $document['items'][0]['medicine']);
    }

    public function test_another_clinics_prescription_is_not_found(): void
    {
        $other = $this->otherClinic();
        try {
            app(PrescriptionService::class)->document('Q001', $other);
            $this->fail('another clinic read this one');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
    }
}
