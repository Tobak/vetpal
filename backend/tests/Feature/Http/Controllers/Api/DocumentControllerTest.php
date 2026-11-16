<?php

namespace Tests\Feature\Http\Controllers\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class DocumentControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_both_sheets_need_a_login(): void
    {
        $this->getJson('/api/owners/O001/statements')->assertUnauthorized();
        $this->getJson('/api/patients/P001/history')->assertUnauthorized();
    }

    public function test_the_statements_are_read_with_the_practices_letterhead(): void
    {
        $this->seedClinic();
        $this->user->forceFill(['address' => 'Λ. Αλεξάνδρας 12', 'town' => 'Αθήνα', 'postal_code' => '11473',
            'phone' => '2106543210', 'vat_number' => '094014249'])->save();
        $this->app['auth']->forgetGuards(); // the signed-in user is cached in the test's app
        $patient = $this->makePatient();

        $this->api()->getJson("/api/owners/{$patient->owner_id}/statements")->assertOk()
            ->assertJsonPath('owner.name', 'Μαρία Παπαδοπούλου')
            ->assertJsonPath('patients.0.name', 'Λούνα')
            ->assertJsonPath('patients.0.species', 'Σκύλος')
            ->assertJsonPath('practice.address', 'Λ. Αλεξάνδρας 12')
            ->assertJsonPath('practice.vat_number', '094014249')
            // Nothing of the owner's row that a sheet they sign has no business
            // carrying: what address they have confirmed, and whose clinic it is.
            ->assertJsonMissingPath('owner.email_confirmed_as')
            ->assertJsonMissingPath('owner.user_id');

        $this->api()->getJson('/api/owners/O999/statements')->assertNotFound();
    }

    public function test_a_history_is_read_newest_first_with_every_part_of_it(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => '2026-09-01',
            'complaint' => 'Χωλότητα']);
        $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => '2026-11-10',
            'complaint' => 'Εμβολιασμός']);

        $this->api()->getJson("/api/patients/{$patient->patient_id}/history")->assertOk()
            ->assertJsonPath('patient.name', 'Λούνα')
            ->assertJsonPath('patient.owner', 'Μαρία Παπαδοπούλου')
            ->assertJsonPath('visits.0.complaint', 'Εμβολιασμός')
            ->assertJsonPath('visits.1.complaint', 'Χωλότητα')
            ->assertJsonPath('stays', [])
            ->assertJsonPath('medications', [])
            ->assertJsonPath('prescriptions', [])
            ->assertJsonPath('cut', [])
            ->assertJsonPath('practice.name', $this->user->name);

        $this->api()->getJson('/api/patients/P999/history')->assertNotFound();
    }

    public function test_a_colleague_prints_the_clinics_letterhead_and_not_their_own(): void
    {
        $this->seedClinic();
        $this->user->forceFill(['address' => 'Λ. Αλεξάνδρας 12'])->save();
        $patient = $this->makePatient();
        $nurse = $this->subUser();

        // The practice is the clinic's row (App\Models\User::clinicRow), so
        // somebody invited into a clinic prints the clinic's own sheet.
        $this->apiAs($nurse)->getJson("/api/owners/{$patient->owner_id}/statements")->assertOk()
            ->assertJsonPath('practice.name', $this->user->name)
            ->assertJsonPath('practice.address', 'Λ. Αλεξάνδρας 12');
        $this->apiAs($nurse)->getJson("/api/patients/{$patient->patient_id}/history")->assertOk()
            ->assertJsonPath('practice.name', $this->user->name);
    }

    public function test_another_clinic_reads_neither(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $other = $this->otherClinic();

        $this->apiAs($other)->getJson("/api/owners/{$patient->owner_id}/statements")->assertNotFound();
        $this->apiAs($other)->getJson("/api/patients/{$patient->patient_id}/history")->assertNotFound();
    }
}
