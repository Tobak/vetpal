<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Services\RecordService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** Medications saved through RecordService, as the API does. */
class MedicationServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_a_medication_from_a_visit_of_the_same_patient_kept_when_the_visit_goes(): void
    {
        $this->seedClinic();
        $records = app(RecordService::class);
        $patient = $this->makePatient()->patient_id;
        $visit = $this->create('clinical_history', ['patient_id' => $patient, 'visit_date' => '2026-10-20'])->record_id;

        $id = $records->create('medications', ['patient_id' => $patient, 'record_id' => $visit, 'drug' => 'Φαινοβαρβιτάλη 15 mg',
            'dose' => '1 δισκίο', 'frequency' => 'δύο φορές τη μέρα', 'route' => 'oral', 'start_date' => '2026-10-20'])['id'];
        $this->assertStringStartsWith('T', $id);

        $records->delete('clinical_history', $visit);
        $this->assertNull(DB::table('medications')->where('medication_id', $id)->value('record_id'));
    }

    public function test_refused_end_before_start_and_a_visit_of_another_patient(): void
    {
        $this->seedClinic();
        $records = app(RecordService::class);
        $patient = $this->makePatient()->patient_id;
        $other = $this->create('patients', ['owner_id' => DB::table('owners')->value('owner_id'), 'name' => 'Μάξ', 'species_id' => $this->speciesId('Dog')]);
        $visit = $this->create('clinical_history', ['patient_id' => $other->patient_id, 'visit_date' => '2026-10-20'])->record_id;

        try {
            $records->create('medications', ['patient_id' => $patient, 'drug' => 'X', 'start_date' => '2026-10-20', 'end_date' => '2026-10-01']);
            $this->fail('end before start accepted');
        } catch (RecordException $e) {
            $this->assertStringContainsString('can\'t be before', $e->errors[0]);
        }
        // The same day either: a course that stops the day it starts is left ongoing.
        try {
            $records->create('medications', ['patient_id' => $patient, 'drug' => 'X', 'start_date' => '2026-10-20', 'end_date' => '2026-10-20']);
            $this->fail('end on the start day accepted');
        } catch (RecordException $e) {
            $this->assertStringContainsString('must be after', $e->errors[0]);
        }
        // And the other way round: a start moved past the end names the start.
        $row = ['patient_id' => $patient, 'drug' => 'X', 'end_date' => '2026-10-30'];
        $med = $this->create('medications', ['start_date' => '2026-10-20'] + $row);
        try {
            $records->update('medications', $med->medication_id, ['start_date' => '2026-11-05'] + $row);
            $this->fail('start after end accepted');
        } catch (RecordException $e) {
            $this->assertStringContainsString("can't be after", $e->errors[0]);
        }
        $records->update('medications', $med->medication_id, ['start_date' => '2026-10-29'] + $row); // still before the end

        $this->expectException(RecordException::class);
        $records->create('medications', ['patient_id' => $patient, 'record_id' => $visit, 'drug' => 'X', 'start_date' => '2026-10-20']);
    }
}
