<?php

namespace Tests\Feature\Exceptions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** RecordException thrown deep in a service reaches the client as JSON with the right status. */
class RecordExceptionTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
    }

    public function test_unknown_record_is_404_json(): void
    {
        $this->api()->getJson('/api/records/owners/O999')->assertNotFound()
            ->assertExactJson(['message' => 'Record not found.', 'errors' => ['Record not found.']]);
    }

    public function test_invalid_data_is_422_with_every_error(): void
    {
        $response = $this->api()->postJson('/api/records/owners', ['email' => 'bad'])->assertStatus(422)->assertJsonCount(2, 'errors');
        $this->assertSame($response->json('errors.0'), $response->json('message')); // message = the first error
    }

    public function test_blocked_delete_is_409(): void
    {
        $patient = $this->makePatient();
        $past = $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2020-01-01 10:00:00', 'status' => 'completed']);
        $this->api()->deleteJson('/api/records/appointments/'.$past->appointment_id)->assertStatus(409)->assertJsonStructure(['message', 'errors']);
    }
}
