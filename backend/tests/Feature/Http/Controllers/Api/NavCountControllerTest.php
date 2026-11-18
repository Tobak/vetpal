<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Repositories\HospitalizationRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The numbers on the menu's badges, over the API.
 *
 * It is one route for both because every page the clinic has open asks it on
 * a timer, so what is tested here is as much what it is **not**: the asks and
 * the stays as bare counts, none of the queue's or the board's joins, and
 * nothing in the answer but the two figures.
 *
 * The doors matter as much: a clinic counts its **own** rows and no other
 * practice's, and an owner's session reaches the route no more than a signed
 * out reader does.
 */
class NavCountControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private object $pet;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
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

    private function stay(array $overrides = []): object
    {
        return $this->create('hospitalizations', $overrides + [
            'patient_id' => $this->pet->patient_id,
            'admitted_at' => now()->subDay()->format('Y-m-d H:i:s'),
            'reason' => 'Γαστρεντερίτιδα', 'status' => HospitalizationRepository::OPEN,
        ]);
    }

    /** Both numbers, named by their table, and nothing else in the answer. */
    public function test_it_is_the_two_numbers_and_nothing_else(): void
    {
        $this->api()->getJson('/api/nav-counts')
            ->assertOk()
            ->assertExactJson(['appointment_requests' => 0, 'hospitalizations' => 0]);

        $this->request();
        $this->request();
        $this->stay();

        $this->api()->getJson('/api/nav-counts')
            ->assertOk()
            ->assertExactJson(['appointment_requests' => 2, 'hospitalizations' => 1]);
    }

    /**
     * A stay saved as the card saves one: every field of the form and not the
     * one that changed, which is what App\Services\RecordService asks of any
     * way in (a required field left out of an update is missing, not
     * unchanged).
     */
    private function saveStay(string $id, array $over): void
    {
        $this->api()->putJson("/api/records/hospitalizations/{$id}", $over + [
            'patient_id' => $this->pet->patient_id,
            'admitted_at' => now()->subDay()->format('Y-m-d H:i'),
            'reason' => 'Γαστρεντερίτιδα', 'status' => HospitalizationRepository::OPEN,
        ])->assertOk();
    }

    /** An ask answered leaves the count, as a stay discharged leaves the ward. */
    public function test_the_numbers_fall_when_a_row_leaves_the_state_counted(): void
    {
        $made = $this->request();
        $admitted = $this->stay();

        $this->api()->postJson("/api/appointment-requests/{$made->request_id}/declined")->assertOk();
        $this->saveStay($admitted->stay_id, ['status' => 'discharged', 'discharged_at' => now()->format('Y-m-d H:i')]);

        $this->api()->getJson('/api/nav-counts')
            ->assertExactJson(['appointment_requests' => 0, 'hospitalizations' => 0]);
    }

    /** A stay put back in is in the ward again: the badge counts a state, not an event. */
    public function test_a_stay_that_comes_back_to_the_ward_is_counted_again(): void
    {
        $admitted = $this->stay(['status' => 'discharged', 'discharged_at' => now()->format('Y-m-d H:i:s')]);

        $this->assertSame(0, $this->api()->getJson('/api/nav-counts')->json('hospitalizations'));

        $this->saveStay($admitted->stay_id, ['status' => HospitalizationRepository::OPEN]);

        $this->assertSame(1, $this->api()->getJson('/api/nav-counts')->json('hospitalizations'));
    }

    /** A deleted row is not counted either, however it left. */
    public function test_a_deleted_row_stops_being_counted(): void
    {
        $this->request();
        $admitted = $this->stay();

        $this->api()->deleteJson("/api/records/hospitalizations/{$admitted->stay_id}")->assertOk();

        $this->api()->getJson('/api/nav-counts')
            ->assertExactJson(['appointment_requests' => 1, 'hospitalizations' => 0]);
    }

    /** Each practice counts its own, which is the whole of what a badge may say. */
    public function test_the_numbers_are_one_practices_own(): void
    {
        $this->request();
        $this->stay();
        $other = $this->otherClinic();

        $this->apiAs($other)->getJson('/api/nav-counts')
            ->assertOk()
            ->assertExactJson(['appointment_requests' => 0, 'hospitalizations' => 0]);
    }

    /** Nobody without a clinic may ask: not an owner on the portal, not a stranger. */
    public function test_the_numbers_are_behind_the_same_door(): void
    {
        $this->portal()->getJson('/api/nav-counts')->assertUnauthorized();
        $this->getJson('/api/nav-counts')->assertUnauthorized();
    }
}
