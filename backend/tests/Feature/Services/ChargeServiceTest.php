<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Services\RecordService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** A billed line's one rule, through a real save. */
class ChargeServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private RecordService $records;

    private object $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->records = app(RecordService::class);
        $this->patient = $this->makePatient();
    }

    public function test_a_charge_on_a_visit_or_on_an_appointment_is_saved(): void
    {
        $visit = $this->create('clinical_history',
            ['patient_id' => $this->patient->patient_id, 'visit_date' => '2026-10-25']);
        $appointment = $this->create('appointments', ['patient_id' => $this->patient->patient_id,
            'start_time' => '2026-10-28 10:00:00', 'status' => 'completed']);

        $this->records->create('charges',
            ['record_id' => $visit->record_id, 'description' => 'Εξέταση', 'quantity' => 1, 'price' => '30.00']);
        $this->records->create('charges',
            ['appointment_id' => $appointment->appointment_id, 'description' => 'Νύχια', 'quantity' => 1, 'price' => '10.00']);

        $this->assertSame(2, Tenant::table('charges')->count());
    }

    public function test_a_charge_on_neither_is_refused(): void
    {
        $this->expectException(RecordException::class);
        $this->expectExceptionMessage('A charge needs a visit or an appointment.');
        app()->setLocale('en');

        $this->records->create('charges', ['description' => 'Nothing', 'quantity' => 1, 'price' => '10.00']);
    }

    public function test_a_charge_on_both_is_refused(): void
    {
        $visit = $this->create('clinical_history',
            ['patient_id' => $this->patient->patient_id, 'visit_date' => '2026-10-25']);
        $appointment = $this->create('appointments', ['patient_id' => $this->patient->patient_id,
            'start_time' => '2026-10-28 10:00:00', 'status' => 'completed']);
        app()->setLocale('en');

        $this->expectException(RecordException::class);
        $this->expectExceptionMessage('A charge is on a visit or an appointment, not both.');

        $this->records->create('charges', ['record_id' => $visit->record_id,
            'appointment_id' => $appointment->appointment_id, 'description' => 'Both', 'quantity' => 1, 'price' => '10.00']);
    }

    /**
     * The validator sees the stored row merged in, so a partial update cannot
     * leave a line belonging to nothing.
     */
    public function test_emptying_the_parent_of_a_saved_charge_is_refused(): void
    {
        $visit = $this->create('clinical_history',
            ['patient_id' => $this->patient->patient_id, 'visit_date' => '2026-10-25']);
        $charge = $this->records->create('charges',
            ['record_id' => $visit->record_id, 'description' => 'Εξέταση', 'quantity' => 1, 'price' => '30.00']);
        app()->setLocale('en');

        $this->expectException(RecordException::class);
        $this->expectExceptionMessage('A charge needs a visit or an appointment.');

        $this->records->update('charges', $charge['id'],
            ['record_id' => '', 'description' => 'Εξέταση', 'quantity' => 1, 'price' => '30.00']);
    }

    public function test_another_clinics_visit_cannot_be_charged(): void
    {
        $other = $this->otherClinic();
        $theirVisit = Tenant::act($other->id, function () {
            $patient = $this->makePatient();

            return $this->create('clinical_history',
                ['patient_id' => $patient->patient_id, 'visit_date' => '2026-10-25']);
        });

        $this->expectException(RecordException::class);

        // The link is checked against this clinic's records, so their code is unknown here.
        $this->records->create('charges',
            ['record_id' => $theirVisit->record_id, 'description' => 'Theirs', 'quantity' => 1, 'price' => '30.00']);
    }
}
