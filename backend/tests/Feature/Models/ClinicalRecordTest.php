<?php

namespace Tests\Feature\Models;

use App\Models\ClinicalRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class ClinicalRecordTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_loads_patient_and_appointment(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $appointment = $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-10-20 09:00:00', 'status' => 'completed']);
        $row = $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'appointment_id' => $appointment->appointment_id, 'visit_date' => '2026-10-20']);

        $record = ClinicalRecord::with(['patient', 'appointment'])->find($row->record_id);
        $this->assertSame('Λούνα', $record->patient->name);
        $this->assertSame($appointment->appointment_id, $record->appointment->appointment_id);
        $this->assertSame('2026-10-20', $record->toArray()['visit_date']);
    }

    public function test_deleting_the_appointment_keeps_the_record(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $appointment = $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-10-20 09:00:00', 'status' => 'completed']);
        $row = $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'appointment_id' => $appointment->appointment_id, 'visit_date' => '2026-10-20']);

        DB::table('appointments')->where('appointment_id', $appointment->appointment_id)->delete();
        $this->assertNull(ClinicalRecord::find($row->record_id)->appointment_id); // ON DELETE SET NULL
    }
}
