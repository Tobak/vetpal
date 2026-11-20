<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesClinicRecords;
use Tests\Concerns\MakesUploads;
use Tests\TestCase;

/**
 * What an animal's owner reads in the portal, over the API.
 *
 * The portal is the one place in VetPal that reads across clinics, so most of
 * what is tested here is what it does **not** read: another client's pet,
 * another practice's records, a file nobody shared. And the two doors — a
 * portal session reaches no clinic route, a clinic session reaches no portal
 * one — which is what keeps the two worlds apart.
 */
class PortalControllerTest extends TestCase
{
    use CreatesClinicRecords, MakesUploads, RefreshDatabase;

    private const EMAIL = 'maria@example.com';

    private object $pet;

    private object $owner;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Storage::fake('local');
        $this->seedClinic();
        $this->owner = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => self::EMAIL, 'phone' => '6900000001']);
        $this->pet = $this->create('patients', ['owner_id' => $this->owner->owner_id, 'name' => 'Λούνα',
            'species_id' => $this->speciesId('Dog')]);
    }

    protected function tearDown(): void
    {
        $this->tearDownUploads();
        parent::tearDown();
    }

    /* ----------------------------------------------------------------- reading */

    public function test_the_owner_reads_their_own_pets(): void
    {
        $read = $this->portal()->getJson('/api/portal/pets');

        $read->assertOk()
            ->assertJsonPath('pets.0.name', 'Λούνα')
            ->assertJsonPath('pets.0.id', $this->pet->patient_id)
            ->assertJsonPath('pets.0.clinic_id', $this->user->id)
            ->assertJsonPath('clinics.0.name', $this->user->name)
            ->assertJsonCount(1, 'pets');
    }

    public function test_a_pets_page_carries_its_appointments_reminders_and_visits(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(8));
        $this->create('appointments', ['patient_id' => $this->pet->patient_id, 'room_id' => $this->roomId(),
            'start_time' => now()->addDay()->format('Y-m-d 10:00:00'), 'status' => 'scheduled', 'reason' => 'Εμβόλιο']);
        $this->create('clinical_history', ['patient_id' => $this->pet->patient_id, 'visit_date' => now()->subDay()->format('Y-m-d'),
            'complaint' => 'Βήχας', 'diagnosis' => 'Κρυολόγημα', 'treatment' => 'Ξεκούραση', 'notes' => 'Μόνο για το ιατρείο']);
        $reminder = $this->create('reminders', ['patient_id' => $this->pet->patient_id, 'title' => 'Αντιλυσσικό',
            'start_date' => now()->addDays(3)->format('Y-m-d'), 'every_days' => 0, 'every_months' => 0, 'every_years' => 0]);
        Tenant::table('notifications')->insert(Tenant::row('notifications', ['reminder_id' => $reminder->reminder_id,
            'patient_id' => $this->pet->patient_id, 'due_date' => now()->addDays(3)->format('Y-m-d')]));

        $read = $this->portal()->getJson("/api/portal/pets/{$this->user->id}/{$this->pet->patient_id}");

        $read->assertOk()
            ->assertJsonPath('pet.name', 'Λούνα')
            ->assertJsonPath('clinic.name', $this->user->name)
            ->assertJsonPath('appointments.0.reason', 'Εμβόλιο')
            ->assertJsonPath('visits.0.diagnosis', 'Κρυολόγημα')
            ->assertJsonPath('reminders.0.title', 'Αντιλυσσικό');
        // What a clinic writes to itself is not an owner's reading.
        $read->assertJsonMissing(['notes' => 'Μόνο για το ιατρείο']);
    }

    public function test_a_reminder_further_off_than_a_week_is_not_in_the_portal(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(8));
        $reminder = $this->create('reminders', ['patient_id' => $this->pet->patient_id, 'title' => 'Αντιλυσσικό',
            'start_date' => now()->format('Y-m-d'), 'every_days' => 0, 'every_months' => 0, 'every_years' => 0]);
        // One inside the week the portal reads (PortalService::REMINDER_DAYS,
        // today counted) and one a month out: a clinic's reminders run years
        // ahead, an owner's page is what there is to do about the animal now.
        foreach ([2, 30] as $days) {
            Tenant::table('notifications')->insert(Tenant::row('notifications', ['reminder_id' => $reminder->reminder_id,
                'patient_id' => $this->pet->patient_id, 'due_date' => now()->addDays($days)->format('Y-m-d')]));
        }

        $this->portal()->getJson("/api/portal/pets/{$this->user->id}/{$this->pet->patient_id}")
            ->assertOk()->assertJsonCount(1, 'reminders')
            ->assertJsonPath('reminders.0.due_date', now()->addDays(2)->format('Y-m-d'));

        // The first page reads the same week, across every pet.
        $this->portal()->getJson('/api/portal/pets')
            ->assertOk()->assertJsonCount(1, 'reminders')
            ->assertJsonPath('reminders.0.due_date', now()->addDays(2)->format('Y-m-d'));
    }

    /**
     * The history sheet an owner prints: the practice's letterhead, the animal,
     * and what was done to it — and not a word the clinic wrote to itself.
     */
    public function test_the_history_sheet_is_the_record_without_the_clinics_own_notes(): void
    {
        $this->create('clinical_history', ['patient_id' => $this->pet->patient_id, 'visit_date' => '2026-11-02',
            'complaint' => 'Βήχας', 'diagnosis' => 'Κρυολόγημα', 'treatment' => 'Ξεκούραση',
            'notes' => 'Μόνο για το ιατρείο']);
        $this->create('hospitalizations', ['patient_id' => $this->pet->patient_id, 'reason' => 'Παρακολούθηση',
            'admitted_at' => '2026-11-02 10:00:00', 'status' => 'discharged', 'discharged_at' => '2026-11-04 12:00:00',
            'discharge_notes' => 'Ξεκούραση μία εβδομάδα', 'instructions' => 'Νηστεία από τα μεσάνυχτα',
            'notes' => 'Δική μας σημείωση']);
        $this->create('medications', ['patient_id' => $this->pet->patient_id, 'drug' => 'Αμοξικιλλίνη',
            'start_date' => '2020-01-01', 'end_date' => '2020-01-10', 'notes' => 'Δική μας σημείωση']);

        $read = $this->portal()->getJson("/api/portal/pets/{$this->user->id}/{$this->pet->patient_id}/history");

        $read->assertOk()
            ->assertJsonPath('pet.name', 'Λούνα')
            ->assertJsonPath('practice.name', $this->user->name)
            ->assertJsonPath('owner.name', $this->owner->name)
            ->assertJsonPath('visits.0.diagnosis', 'Κρυολόγημα')
            ->assertJsonPath('stays.0.reason', 'Παρακολούθηση')
            // The discharge summary is written for this reader, so it is on it.
            ->assertJsonPath('stays.0.discharge_notes', 'Ξεκούραση μία εβδομάδα')
            // Every medication, and not only what it is taking today.
            ->assertJsonPath('medications.0.drug', 'Αμοξικιλλίνη')
            ->assertJsonPath('cut', []);

        // Not one of the three notes, and not the ward's standing orders.
        $read->assertJsonMissing(['notes' => 'Μόνο για το ιατρείο']);
        $read->assertJsonMissing(['notes' => 'Δική μας σημείωση']);
        $read->assertJsonMissing(['instructions' => 'Νηστεία από τα μεσάνυχτα']);
        $this->assertStringNotContainsString('Δική μας σημείωση', $read->getContent() ?: '');
        $this->assertStringNotContainsString('Νηστεία', $read->getContent() ?: '');
        // Nor the cage, which is the room all over again.
        $this->assertStringNotContainsString('cage', $read->getContent() ?: '');
    }

    /** And another client's animal has no history here, as it has no page. */
    public function test_a_history_of_a_pet_that_is_not_theirs_is_a_404(): void
    {
        $neighbour = $this->create('owners', ['name' => 'Γείτονας', 'email' => 'neighbour@example.com']);
        $theirs = $this->create('patients', ['owner_id' => $neighbour->owner_id, 'name' => 'Ρεξ',
            'species_id' => $this->speciesId('Dog')]);

        $this->portal()->getJson("/api/portal/pets/{$this->user->id}/{$theirs->patient_id}/history")
            ->assertNotFound();
    }

    public function test_a_cancelled_appointment_is_not_shown(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(8));
        $this->create('appointments', ['patient_id' => $this->pet->patient_id, 'room_id' => $this->roomId(),
            'start_time' => now()->addDay()->format('Y-m-d 10:00:00'), 'status' => 'cancelled', 'reason' => 'Ακυρωμένο']);

        $this->portal()->getJson("/api/portal/pets/{$this->user->id}/{$this->pet->patient_id}")
            ->assertOk()->assertJsonCount(0, 'appointments');
    }

    public function test_an_owner_at_two_clinics_sees_both_and_nothing_else(): void
    {
        $other = $this->otherClinic();
        [$mine, $theirs] = Tenant::act($other->id, function () {
            $hers = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => self::EMAIL]);
            $someoneElse = $this->create('owners', ['name' => 'Άλλος', 'email' => 'other-owner@example.com']);

            return [
                $this->create('patients', ['owner_id' => $hers->owner_id, 'name' => 'Μίκα', 'species_id' => $this->speciesId('Cat')]),
                $this->create('patients', ['owner_id' => $someoneElse->owner_id, 'name' => 'Ρεξ', 'species_id' => $this->speciesId('Dog')]),
            ];
        });

        $read = $this->portal()->getJson('/api/portal/pets');

        $read->assertOk()->assertJsonCount(2, 'pets')->assertJsonCount(2, 'clinics');
        $names = array_column($read->json('pets'), 'name');
        sort($names);
        $this->assertSame(['Λούνα', 'Μίκα'], $names);
        $this->assertSame($mine->patient_id, $read->json('pets.1.id'));
        // The other client of that clinic is nobody's business here.
        $this->portal()->getJson("/api/portal/pets/{$other->id}/{$theirs->patient_id}")->assertNotFound();
    }

    public function test_another_clinics_pet_is_not_found(): void
    {
        $other = $this->otherClinic();
        $theirs = Tenant::act($other->id, function () {
            $owner = $this->create('owners', ['name' => 'Κάποιος', 'email' => 'someone@example.com']);

            return $this->create('patients', ['owner_id' => $owner->owner_id, 'name' => 'Ρεξ', 'species_id' => $this->speciesId('Dog')]);
        });

        $this->portal()->getJson("/api/portal/pets/{$other->id}/{$theirs->patient_id}")->assertNotFound();
        // Nor their own pet's code at that clinic: they are no client of it at all.
        // (Codes repeat between practices — their own P001 and that clinic's P001 are
        // the same code — which is why a pet is only ever the pair of the two.)
        $this->assertSame($theirs->patient_id, $this->pet->patient_id);
        $this->portal()->getJson("/api/portal/pets/{$other->id}/{$this->pet->patient_id}")->assertNotFound();
    }

    public function test_another_client_of_the_same_clinic_is_not_found(): void
    {
        $neighbour = $this->create('owners', ['name' => 'Γείτονας', 'email' => 'neighbour@example.com']);
        $theirs = $this->create('patients', ['owner_id' => $neighbour->owner_id, 'name' => 'Ρεξ', 'species_id' => $this->speciesId('Dog')]);

        $this->portal()->getJson("/api/portal/pets/{$this->user->id}/{$theirs->patient_id}")->assertNotFound();
    }

    public function test_a_closed_clinic_shows_nothing(): void
    {
        $this->user->ends_at = now()->subDay();
        $this->user->save();

        $this->portal()->getJson('/api/portal/pets')->assertOk()->assertJsonCount(0, 'pets');
        $this->portal()->getJson("/api/portal/pets/{$this->user->id}/{$this->pet->patient_id}")->assertNotFound();
    }

    /* ------------------------------------------------------------------- files */

    public function test_only_a_shared_file_can_be_read(): void
    {
        $id = $this->api()->postJson("/api/patients/{$this->pet->patient_id}/attachments", [
            'file' => $this->pdf(), 'kind' => 'lab', 'title' => 'Αιματολογικές',
        ])->assertCreated()->json('data.id');

        // Not shared: not in the portal, and not readable by its id either.
        $this->portal()->getJson("/api/portal/pets/{$this->user->id}/{$this->pet->patient_id}")
            ->assertOk()->assertJsonCount(0, 'files');
        $this->portal()->get("/api/portal/files/$id")->assertNotFound();

        $this->api()->postJson("/api/patients/{$this->pet->patient_id}/attachments/share", ['ids' => [$id], 'shared' => true])
            ->assertOk()->assertJsonPath('count', 1);

        $this->portal()->getJson("/api/portal/pets/{$this->user->id}/{$this->pet->patient_id}")
            ->assertOk()->assertJsonCount(1, 'files')->assertJsonPath('files.0.title', 'Αιματολογικές');
        $etag = $this->portal()->get("/api/portal/files/$id")->assertOk()->assertHeader('content-type', 'application/pdf')
            ->assertHeader('Cache-Control', 'no-cache, private')->headers->get('ETag');
        $this->portal()->get("/api/portal/files/$id", ['If-None-Match' => $etag])->assertStatus(304);

        // And taken back again: gone from both — and the copy in the owner's
        // browser is not confirmed either, so it cannot be shown from there.
        $this->api()->postJson("/api/patients/{$this->pet->patient_id}/attachments/share", ['ids' => [$id], 'shared' => false])->assertOk();
        $this->portal()->get("/api/portal/files/$id")->assertNotFound();
        $this->portal()->get("/api/portal/files/$id", ['If-None-Match' => $etag])->assertNotFound();
    }

    public function test_another_owners_shared_file_is_not_found(): void
    {
        $neighbour = $this->create('owners', ['name' => 'Γείτονας', 'email' => 'neighbour@example.com']);
        $theirs = $this->create('patients', ['owner_id' => $neighbour->owner_id, 'name' => 'Ρεξ', 'species_id' => $this->speciesId('Dog')]);
        $id = $this->api()->postJson("/api/patients/{$theirs->patient_id}/attachments", [
            'file' => $this->pdf(), 'kind' => 'lab', 'title' => 'Του γείτονα',
        ])->json('data.id');
        $this->api()->postJson("/api/patients/{$theirs->patient_id}/attachments/share", ['ids' => [$id], 'shared' => true])->assertOk();

        $this->portal()->get("/api/portal/files/$id")->assertNotFound();
    }

    /* -------------------------------------------------- asking for an appointment */

    /**
     * The portal's only write. It carries a day and a part of the day and no
     * hour — VetPal has no opening days, no vet schedules and no stored
     * length to work a free slot out of, so the clinic books the time — and
     * what comes back never says «booked».
     */
    public function test_an_owner_asks_their_clinic_for_an_appointment(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(8));

        $asked = $this->portal()->postJson("/api/portal/pets/{$this->user->id}/{$this->pet->patient_id}/request", [
            'preferred_date' => now()->addDays(8)->format('Y-m-d'),
            'second_date' => now()->addDays(10)->format('Y-m-d'),
            'part_of_day' => 'morning', 'urgency' => 'asap', 'reason' => 'Εμβόλιο',
        ]);

        $asked->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.patient', 'Λούνα')
            ->assertJsonPath('data.part_of_day', 'morning')
            ->assertJsonPath('data.clinic_id', $this->user->id)
            ->assertJsonPath('message', 'Your request has been sent. The clinic will confirm the time.');
        // Nothing is booked by it, and nothing of it carries an hour.
        $this->assertSame(0, Tenant::table('appointments')->count());
        $this->assertArrayNotHasKey('start_time', $asked->json('data'));
    }

    public function test_the_ask_is_read_back_on_the_first_page_and_the_pets_own(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(8));
        $this->portal()->postJson("/api/portal/pets/{$this->user->id}/{$this->pet->patient_id}/request",
            ['preferred_date' => now()->addDays(8)->format('Y-m-d'), 'part_of_day' => 'evening'])->assertCreated();

        $this->portal()->getJson('/api/portal/pets')
            ->assertOk()->assertJsonPath('requests.0.part_of_day', 'evening');
        $this->portal()->getJson("/api/portal/pets/{$this->user->id}/{$this->pet->patient_id}")
            ->assertOk()->assertJsonCount(1, 'requests');
    }

    /** The clinic's own note on a request is never handed to the owner. */
    public function test_the_clinics_note_is_never_read_in_the_portal(): void
    {
        $this->create('appointment_requests', ['patient_id' => $this->pet->patient_id,
            'preferred_date' => now()->addDays(8)->format('Y-m-d'), 'part_of_day' => 'any', 'urgency' => 'whenever',
            'status' => 'pending', 'note' => 'ΜΟΝΟ ΓΙΑ ΤΟ ΙΑΤΡΕΙΟ', 'requested_at' => now()->format('Y-m-d H:i:s')]);

        $read = $this->portal()->getJson('/api/portal/pets')->assertOk();

        $this->assertArrayNotHasKey('note', $read->json('requests.0'));
        $this->assertStringNotContainsString('ΜΟΝΟ ΓΙΑ ΤΟ ΙΑΤΡΕΙΟ', $read->content());
    }

    public function test_another_clients_pet_cannot_be_asked_about(): void
    {
        $neighbour = $this->create('owners', ['name' => 'Κώστας', 'email' => 'kostas@example.com']);
        $theirs = $this->create('patients', ['owner_id' => $neighbour->owner_id, 'name' => 'Ρεξ',
            'species_id' => $this->speciesId('Dog')]);

        $this->portal()->postJson("/api/portal/pets/{$this->user->id}/{$theirs->patient_id}/request",
            ['preferred_date' => now()->addDays(8)->format('Y-m-d')])->assertNotFound();
        $this->assertSame(0, Tenant::table('appointment_requests')->count());
    }

    public function test_a_practice_they_are_no_client_of_cannot_be_asked(): void
    {
        $other = $this->otherClinic();

        $this->portal()->postJson("/api/portal/pets/{$other->id}/{$this->pet->patient_id}/request",
            ['preferred_date' => now()->addDays(8)->format('Y-m-d')])->assertNotFound();
    }

    public function test_an_owner_withdraws_their_own_ask_once(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(8));
        $id = $this->portal()->postJson("/api/portal/pets/{$this->user->id}/{$this->pet->patient_id}/request",
            ['preferred_date' => now()->addDays(8)->format('Y-m-d')])->json('data.id');

        $this->portal()->deleteJson("/api/portal/requests/{$this->user->id}/$id")->assertOk();
        $this->portal()->deleteJson("/api/portal/requests/{$this->user->id}/$id")->assertStatus(409);

        $this->assertSame('withdrawn', Tenant::table('appointment_requests')->value('status'));
    }

    public function test_an_ask_that_is_not_theirs_cannot_be_withdrawn(): void
    {
        $neighbour = $this->create('owners', ['name' => 'Κώστας', 'email' => 'kostas@example.com']);
        $theirs = $this->create('patients', ['owner_id' => $neighbour->owner_id, 'name' => 'Ρεξ',
            'species_id' => $this->speciesId('Dog')]);
        $made = $this->create('appointment_requests', ['patient_id' => $theirs->patient_id,
            'preferred_date' => now()->addDays(8)->format('Y-m-d'), 'part_of_day' => 'any', 'urgency' => 'whenever',
            'status' => 'pending', 'requested_at' => now()->format('Y-m-d H:i:s')]);

        $this->portal()->deleteJson("/api/portal/requests/{$this->user->id}/{$made->request_id}")->assertNotFound();
        $this->assertSame('pending', Tenant::table('appointment_requests')->value('status'));
    }

    /* ------------------------------------------------------------- the two doors */

    public function test_a_portal_session_reaches_no_clinic_route(): void
    {
        foreach (['/api/user', '/api/meta', '/api/dashboard', '/api/records/owners', '/api/calendar'] as $route) {
            $this->portal()->getJson($route)->assertUnauthorized();
        }
    }

    public function test_a_clinic_session_reaches_no_portal_route(): void
    {
        $this->api()->getJson('/api/portal/pets')->assertUnauthorized();
        $this->api()->getJson("/api/portal/pets/{$this->user->id}/{$this->pet->patient_id}")->assertUnauthorized();
        // The portal's only write is behind the same door as everything else.
        $this->api()->postJson("/api/portal/pets/{$this->user->id}/{$this->pet->patient_id}/request",
            ['preferred_date' => now()->addDays(8)->format('Y-m-d')])->assertUnauthorized();
    }

    public function test_signed_in_to_nothing_reaches_nothing(): void
    {
        $this->getJson('/api/portal/pets')->assertUnauthorized();
        $this->getJson('/api/portal/me')->assertUnauthorized();
    }
}
