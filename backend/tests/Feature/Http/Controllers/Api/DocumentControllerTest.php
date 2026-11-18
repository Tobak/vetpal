<?php

namespace Tests\Feature\Http\Controllers\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class DocumentControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_every_sheet_needs_a_login(): void
    {
        $this->getJson('/api/owners/O001/statements')->assertUnauthorized();
        $this->getJson('/api/patients/P001/history')->assertUnauthorized();
        $this->getJson('/api/hospitalizations/Y001/report')->assertUnauthorized();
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
            // In the language the request asks for [294]; the tests read English.
            ->assertJsonPath('patients.0.species', 'Dog')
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

    public function test_a_stay_report_carries_the_stay_the_animal_and_its_sheet(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $cage = $this->create('cages', ['name' => 'Κλουβί 3', 'kind' => 'cage']);
        $stay = $this->create('hospitalizations', ['patient_id' => $patient->patient_id,
            'reason' => 'Γαστρεντερίτιδα', 'admitted_at' => '2026-11-10 18:00:00', 'status' => 'in',
            'cage_id' => $cage->cage_id]);
        $this->create('hospital_entries', ['stay_id' => $stay->stay_id, 'checked_at' => '2026-11-11 08:00:00',
            'temperature_c' => '38.2', 'spo2_pct' => 97]);
        $this->create('hospital_entries', ['stay_id' => $stay->stay_id, 'checked_at' => '2026-11-10 20:00:00',
            'temperature_c' => '39.4', 'spo2_pct' => 94]);

        $this->api()->getJson("/api/hospitalizations/{$stay->stay_id}/report")->assertOk()
            ->assertJsonPath('stay.reason', 'Γαστρεντερίτιδα')
            ->assertJsonPath('stay.cage', 'Κλουβί 3')
            ->assertJsonPath('patient.name', 'Λούνα')
            ->assertJsonPath('patient.owner', 'Μαρία Παπαδοπούλου')
            // Oldest first: the diagrams read left to right.
            ->assertJsonPath('checks.0.temperature_c', '39.4')
            ->assertJsonPath('checks.1.spo2_pct', 97)
            ->assertJsonPath('cut', [])
            ->assertJsonPath('practice.name', $this->user->name);

        $this->api()->getJson('/api/hospitalizations/Y999/report')->assertNotFound();
    }

    public function test_another_clinic_reads_none_of_them(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $stay = $this->create('hospitalizations', ['patient_id' => $patient->patient_id,
            'reason' => 'Παρακολούθηση', 'admitted_at' => '2026-11-10 18:00:00', 'status' => 'in']);
        $other = $this->otherClinic();

        $this->apiAs($other)->getJson("/api/owners/{$patient->owner_id}/statements")->assertNotFound();
        $this->apiAs($other)->getJson("/api/patients/{$patient->patient_id}/history")->assertNotFound();
        $this->apiAs($other)->getJson("/api/hospitalizations/{$stay->stay_id}/report")->assertNotFound();
    }
}
