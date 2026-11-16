<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The clinic's side of an appointment request over the API: reading its
 * queue, booking one as an appointment and declining one.
 *
 * The doors are what matter most here — a clinic answers its **own**
 * requests and no other practice's, and an owner's session reaches none of
 * these routes at all.
 */
class AppointmentRequestControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private object $pet;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Mail::fake();
        $this->travelTo(now()->startOfDay()->addHours(8));
        $this->seedClinic();
        $this->pet = $this->makePatient();
    }

    /** A request as the portal writes one, without going through the portal. */
    private function request(array $overrides = []): object
    {
        return $this->create('appointment_requests', $overrides + [
            'patient_id' => $this->pet->patient_id,
            'preferred_date' => now()->addDays(8)->format('Y-m-d'),
            'part_of_day' => 'morning', 'urgency' => 'asap', 'reason' => 'Εμβόλιο',
            'status' => 'pending', 'requested_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    private function appointment(): object
    {
        return $this->create('appointments', ['patient_id' => $this->pet->patient_id, 'room_id' => $this->roomId(),
            'start_time' => now()->addDays(8)->format('Y-m-d 10:00:00'), 'status' => 'scheduled']);
    }

    public function test_the_queue_names_the_pet_and_its_owner(): void
    {
        $this->request();

        $this->api()->getJson('/api/appointment-requests/pending')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('rows.0.patient', 'Λούνα')
            ->assertJsonPath('rows.0.owner', 'Μαρία Παπαδοπούλου')
            ->assertJsonPath('rows.0.part_of_day', 'morning')
            ->assertJsonPath('rows.0.status', 'pending');
    }

    /**
     * The navbar's badge. A route of its own because every page the clinic has
     * open asks it on a timer: just the number, and none of the queue's joins.
     */
    public function test_the_waiting_count_is_the_number_and_nothing_else(): void
    {
        $this->assertSame(['count' => 0], $this->api()->getJson('/api/appointment-requests/waiting')->json());

        $this->request();
        $this->request();

        $this->api()->getJson('/api/appointment-requests/waiting')
            ->assertOk()
            ->assertExactJson(['count' => 2]);
    }

    public function test_the_waiting_count_is_one_practices_own_and_falls_when_answered(): void
    {
        $made = $this->request();
        $other = $this->otherClinic();

        $this->assertSame(0, $this->apiAs($other)->getJson('/api/appointment-requests/waiting')->json('count'));

        $this->api()->postJson("/api/appointment-requests/{$made->request_id}/declined")->assertOk();
        $this->assertSame(0, $this->api()->getJson('/api/appointment-requests/waiting')->json('count'));
    }

    /** Nobody without a clinic queue may ask for it. */
    public function test_the_waiting_count_is_behind_the_same_door(): void
    {
        $this->portal()->getJson('/api/appointment-requests/waiting')->assertUnauthorized();
        $this->getJson('/api/appointment-requests/waiting')->assertUnauthorized();
    }

    public function test_booking_one_stamps_it_with_the_appointment(): void
    {
        $made = $this->request();
        $appointment = $this->appointment();

        $this->api()->postJson("/api/appointment-requests/{$made->request_id}/booked",
            ['appointment_id' => $appointment->appointment_id])
            ->assertOk()
            ->assertJsonPath('data.status', 'booked')
            ->assertJsonPath('data.appointment_id', $appointment->appointment_id);

        $this->assertSame(0, $this->api()->getJson('/api/appointment-requests/pending')->json('count'));
    }

    public function test_booking_without_an_appointment_is_refused(): void
    {
        $made = $this->request();

        $this->api()->postJson("/api/appointment-requests/{$made->request_id}/booked", [])
            ->assertStatus(422);
    }

    /**
     * An ask is about **one animal**, so an appointment for another cannot be
     * the answer to it: the owner would be told their request was booked and
     * find an hour belonging to somebody else's pet.
     */
    public function test_an_appointment_for_another_animal_cannot_answer_a_request(): void
    {
        $made = $this->request();
        $other = $this->create('owners', ['name' => 'Γιάννης', 'email' => 'giannis@example.com']);
        $theirPet = $this->create('patients', ['owner_id' => $other->owner_id,
            'name' => 'Ρεξ', 'species_id' => $this->speciesId('Dog')]);
        $elsewhere = $this->create('appointments', ['patient_id' => $theirPet->patient_id,
            'room_id' => $this->roomId(), 'start_time' => now()->addDays(8)->format('Y-m-d 10:00:00'),
            'status' => 'scheduled']);

        $this->api()->postJson("/api/appointment-requests/{$made->request_id}/booked",
            ['appointment_id' => $elsewhere->appointment_id])
            ->assertStatus(422);

        // And it is still waiting: a refused answer answers nothing.
        $this->assertSame(1, $this->api()->getJson('/api/appointment-requests/waiting')->json('count'));
    }

    /* ------------------------------- an appointment's own side of it [203] */

    public function test_an_appointment_is_offered_its_animals_waiting_asks(): void
    {
        $made = $this->request();
        $appointment = $this->appointment();

        $this->api()->getJson("/api/appointment-requests/for/{$appointment->appointment_id}")
            ->assertOk()
            ->assertJsonPath('data.answered', null)
            ->assertJsonCount(1, 'data.open')
            ->assertJsonPath('data.open.0.id', $made->request_id)
            ->assertJsonPath('data.open.0.patient', 'Λούνα');
    }

    public function test_another_animals_asks_are_never_offered(): void
    {
        $other = $this->create('owners', ['name' => 'Γιάννης', 'email' => 'giannis@example.com']);
        $theirPet = $this->create('patients', ['owner_id' => $other->owner_id,
            'name' => 'Ρεξ', 'species_id' => $this->speciesId('Dog')]);
        $this->request(['patient_id' => $theirPet->patient_id]);

        // Λούνα's appointment, Ρεξ's ask: nothing to connect, so no part at all.
        $this->api()->getJson("/api/appointment-requests/for/{$this->appointment()->appointment_id}")
            ->assertOk()
            ->assertJsonPath('data', null);
    }

    public function test_connecting_one_closes_it_and_the_card_then_says_so(): void
    {
        $made = $this->request();
        $appointment = $this->appointment();

        $this->api()->postJson("/api/appointment-requests/{$made->request_id}/booked",
            ['appointment_id' => $appointment->appointment_id])->assertOk();

        $this->api()->getJson("/api/appointment-requests/for/{$appointment->appointment_id}")
            ->assertOk()
            ->assertJsonPath('data.answered.id', $made->request_id)
            ->assertJsonPath('data.answered.status', 'booked')
            // Closed: it is off the queue, and nothing is offered twice.
            ->assertJsonCount(0, 'data.open');
        $this->assertSame(0, $this->api()->getJson('/api/appointment-requests/waiting')->json('count'));
    }

    /**
     * A cancelled or finished appointment is not something to answer a new ask
     * with — the clinic would be telling an owner their request was booked as
     * an hour that is off. What it already answered is still shown: that is
     * history, and true.
     */
    public function test_an_appointment_that_is_off_is_offered_nothing(): void
    {
        $this->request();
        $cancelled = $this->create('appointments', ['patient_id' => $this->pet->patient_id,
            'room_id' => $this->roomId(), 'start_time' => now()->addDays(8)->format('Y-m-d 10:00:00'),
            'status' => 'cancelled']);

        $this->api()->getJson("/api/appointment-requests/for/{$cancelled->appointment_id}")
            ->assertOk()
            ->assertJsonPath('data', null);
    }

    public function test_an_appointment_of_another_clinic_says_nothing(): void
    {
        $appointment = $this->appointment();
        $other = $this->otherClinic();

        $this->apiAs($other)->getJson("/api/appointment-requests/for/{$appointment->appointment_id}")
            ->assertOk()
            ->assertJsonPath('data', null);
    }

    public function test_an_owners_session_reaches_none_of_it(): void
    {
        $this->portal()->getJson("/api/appointment-requests/for/{$this->appointment()->appointment_id}")
            ->assertUnauthorized();
    }

    public function test_declining_one_leaves_no_appointment_behind(): void
    {
        $made = $this->request();

        $this->api()->postJson("/api/appointment-requests/{$made->request_id}/declined")
            ->assertOk()
            ->assertJsonPath('data.status', 'declined')
            ->assertJsonPath('data.appointment_id', null);

        $this->assertSame(0, Tenant::table('appointments')->count());
    }

    public function test_a_request_is_answered_once(): void
    {
        $made = $this->request();
        $this->api()->postJson("/api/appointment-requests/{$made->request_id}/declined")->assertOk();

        $this->api()->postJson("/api/appointment-requests/{$made->request_id}/declined")->assertStatus(409);
    }

    public function test_an_unknown_request_is_a_404(): void
    {
        $this->api()->postJson('/api/appointment-requests/X999/declined')->assertStatus(404);
    }

    /** Another practice's request is simply not there: the tenant is the door. */
    public function test_a_clinic_cannot_answer_another_practices_request(): void
    {
        $made = $this->request();
        $other = $this->otherClinic();

        $this->apiAs($other)->postJson("/api/appointment-requests/{$made->request_id}/declined")
            ->assertStatus(404);
        $this->assertSame('pending', Tenant::table('appointment_requests')->value('status'));
    }

    /** A colleague invited into the clinic answers its requests like anybody in it. */
    public function test_a_colleague_of_the_clinic_answers_its_requests(): void
    {
        $made = $this->request();

        $this->apiAs($this->subUser())->postJson("/api/appointment-requests/{$made->request_id}/declined")
            ->assertOk();
    }

    /** An owner's session reaches no clinic route, this one included. */
    public function test_a_portal_session_reaches_none_of_it(): void
    {
        $made = $this->request();

        $this->portal()->getJson('/api/appointment-requests/pending')->assertUnauthorized();
        $this->portal()->postJson("/api/appointment-requests/{$made->request_id}/declined")->assertUnauthorized();
    }

    public function test_signed_out_reaches_none_of_it_either(): void
    {
        $this->getJson('/api/appointment-requests/pending')->assertUnauthorized();
    }

    /** It is a Registry table like any other, so the generic API reads it too. */
    public function test_the_generic_api_lists_them_as_records(): void
    {
        $this->request();

        $this->api()->getJson('/api/records/appointment_requests')
            ->assertOk()
            ->assertJsonPath('data.0.request_id', 'X001');
    }

    /** And the dashboard carries the queue, so the first screen shows it. */
    public function test_the_dashboard_carries_the_queue(): void
    {
        $this->request();

        $this->api()->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('requests.count', 1)
            ->assertJsonPath('requests.rows.0.patient', 'Λούνα');
    }
}
