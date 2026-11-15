<?php

namespace Tests\Feature\Http\Controllers\Api;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class PrescriptionControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_needs_a_login(): void
    {
        $this->postJson('/api/prescriptions', [])->assertUnauthorized();
        $this->getJson('/api/prescriptions/Q001/document')->assertUnauthorized();
    }

    public function test_a_prescription_and_its_medicines_through_the_api(): void
    {
        Carbon::setTestNow('2026-11-15 09:00:00');
        $this->seedClinic();
        $patient = $this->makePatient()->patient_id;
        $vet = $this->create('veterinarians', ['name' => 'Ελένη Παπαδοπούλου', 'license_number' => 'ΓΕΩΤΕΕ 12345', 'status' => 'active']);

        $saved = $this->api()->postJson('/api/prescriptions', [
            'patient_id' => $patient, 'veterinarian_id' => $vet->veterinarian_id, 'issued_on' => '2026-11-15',
            'items' => [
                ['medicine' => 'Αμοξικιλλίνη', 'strength' => '250 mg', 'antimicrobial' => 'yes', 'days' => 7],
                ['medicine' => 'Μελοξικάμη'],
            ],
        ])->assertCreated();

        $id = $saved->json('data.prescription_id');
        // The validity is the app's answer and rides back with the save, said in
        // the words the clinic reads it in.
        $saved->assertJsonPath('data.valid_until', '2026-11-20')
            ->assertJsonPath('warnings.0', 'Valid until 2026-11-20 — five days, because it names an antimicrobial.');
        $this->api()->getJson("/api/records/prescription_items?prescription_id=$id")->assertOk()->assertJsonPath('total', 2);

        // Taking the antimicrobial off makes it three weeks again.
        $items = $this->api()->getJson("/api/records/prescription_items?prescription_id=$id&sort=item_id")->json('data');
        $this->api()->putJson("/api/prescriptions/$id", [
            'patient_id' => $patient, 'veterinarian_id' => $vet->veterinarian_id, 'issued_on' => '2026-11-15',
            'items' => [['item_id' => $items[0]['item_id'], 'medicine' => 'Αμοξικιλλίνη', 'antimicrobial' => 'no']],
        ])->assertOk()->assertJsonPath('data.valid_until', '2026-12-06');
        $this->api()->getJson("/api/records/prescription_items?prescription_id=$id")->assertJsonPath('total', 1);

        Carbon::setTestNow();
    }

    public function test_a_refused_medicine_is_named_by_its_number_and_an_unknown_prescription_is_404(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient()->patient_id;
        $vet = $this->create('veterinarians', ['name' => 'Ελένη', 'status' => 'active']);
        $body = ['patient_id' => $patient, 'veterinarian_id' => $vet->veterinarian_id, 'issued_on' => '2026-11-15'];

        $this->api()->postJson('/api/prescriptions', $body + ['items' => [['medicine' => 'Α', 'days' => 0]]])
            ->assertUnprocessable()->assertJsonPath('errors.0', 'Medicine 1: For (days): must be between 1 and 365');
        // A sheet naming no medicine is not a prescription.
        $this->api()->postJson('/api/prescriptions', $body + ['items' => []])
            ->assertUnprocessable()->assertJsonPath('errors.0', 'A prescription needs at least one medicine.');
        $this->api()->putJson('/api/prescriptions/Q999', $body + ['items' => [['medicine' => 'Α']]])->assertNotFound();
    }

    public function test_the_document_is_read_with_the_practices_letterhead(): void
    {
        $this->seedClinic();
        $this->user->forceFill(['address' => 'Λ. Αλεξάνδρας 12', 'town' => 'Αθήνα', 'postal_code' => '11473'])->save();
        $this->app['auth']->forgetGuards(); // the signed-in user is cached in the test's app
        $patient = $this->makePatient()->patient_id;
        $vet = $this->create('veterinarians', ['name' => 'Ελένη', 'license_number' => 'ΓΕΩΤΕΕ 1', 'status' => 'active']);

        $id = $this->api()->postJson('/api/prescriptions', [
            'patient_id' => $patient, 'veterinarian_id' => $vet->veterinarian_id, 'issued_on' => '2026-11-15',
            'items' => [['medicine' => 'Αμοξικιλλίνη']],
        ])->json('data.prescription_id');

        $this->api()->getJson("/api/prescriptions/$id/document")->assertOk()
            ->assertJsonPath('prescription.patient', 'Λούνα')
            ->assertJsonPath('prescription.owner', 'Μαρία Παπαδοπούλου')
            ->assertJsonPath('prescription.vet_license_number', 'ΓΕΩΤΕΕ 1')
            ->assertJsonPath('practice.address', 'Λ. Αλεξάνδρας 12')
            ->assertJsonPath('practice.postal_code', '11473')
            ->assertJsonPath('items.0.medicine', 'Αμοξικιλλίνη');

        $this->api()->getJson('/api/prescriptions/Q999/document')->assertNotFound();
    }

    public function test_another_clinic_can_neither_read_nor_write_this_ones(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient()->patient_id;
        $vet = $this->create('veterinarians', ['name' => 'Ελένη', 'status' => 'active']);
        $id = $this->api()->postJson('/api/prescriptions', [
            'patient_id' => $patient, 'veterinarian_id' => $vet->veterinarian_id, 'issued_on' => '2026-11-15',
            'items' => [['medicine' => 'Αμοξικιλλίνη']],
        ])->json('data.prescription_id');

        $other = $this->otherClinic();
        $this->apiAs($other)->getJson("/api/prescriptions/$id/document")->assertNotFound();
        $this->apiAs($other)->putJson("/api/prescriptions/$id", ['issued_on' => '2026-11-16', 'items' => []])->assertNotFound();
    }
}
