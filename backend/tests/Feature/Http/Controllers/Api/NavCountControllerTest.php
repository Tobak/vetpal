<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Repositories\HospitalizationRepository;
use App\Services\SmsService;
use App\Services\StorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * What the navbar draws, over the API: the two badges, and the clinic
 * owner's two meters — how full its file space is and how many SMS it has
 * left.
 *
 * It is one route for all of it because every page the clinic has open asks
 * it on a timer, so what is tested here is as much what it is **not**: the
 * asks and the stays as bare counts, none of the queue's or the board's
 * joins, and nothing in the answer but those four things.
 *
 * The doors matter as much: a clinic counts its **own** rows and no other
 * practice's, a colleague is handed no meters at all, and an owner's session
 * reaches the route no more than a signed out reader does.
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

    /**
     * The whole answer for a clinic as these tests leave it: the two badges,
     * and the meters of an untouched account — the 5 GB its Basic plan comes
     * with, nothing in it, and no SMS. Written out here so every assertion
     * below stays an **exact** one: nothing may ride along on this route.
     *
     * @return array<string, mixed>
     */
    private function answer(int $waiting, int $inWard, array $over = []): array
    {
        return $over + [
            'appointment_requests' => $waiting,
            'product_orders' => 0,
            'hospitalizations' => $inWard,
            'space' => ['used' => 0, 'limit' => 5 * StorageService::GB, 'percent' => 0, 'warn' => false, 'full' => false],
            'sms' => 0,
            // A practice of one person has nobody to talk to, so no figure at all.
            'chat' => null,
            // And nobody here has told an owner anything yet [333].
            'told' => 0,
            // A practice of one has nobody else's act to count [342].
            'activity' => null,
        ];
    }

    /** A file of this clinic's, as an upload leaves it: the bytes are all that is read. */
    private function file(int $bytes, string $name = 'one.pdf'): void
    {
        DB::table('attachments')->insert([
            'user_id' => $this->user->id, 'patient_id' => $this->pet->patient_id, 'kind' => 'lab',
            'title' => 'Ούρα', 'original_name' => $name, 'mime' => 'application/pdf', 'size' => $bytes,
            'sha256' => str_repeat('a', 63).substr(md5($name), 0, 1), 'path' => "attachments/{$name}",
            'created_at' => now(),
        ]);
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
            ->assertExactJson($this->answer(0, 0));

        $this->request();
        $this->request();
        $this->stay();

        $this->api()->getJson('/api/nav-counts')
            ->assertOk()
            ->assertExactJson($this->answer(2, 1));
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
            ->assertExactJson($this->answer(0, 0));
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
            ->assertExactJson($this->answer(1, 0));
    }

    /** Each practice counts its own, which is the whole of what a badge may say. */
    public function test_the_numbers_are_one_practices_own(): void
    {
        $this->request();
        $this->stay();
        $other = $this->otherClinic();

        $this->apiAs($other)->getJson('/api/nav-counts')
            ->assertOk()
            ->assertExactJson($this->answer(0, 0));
    }

    /**
     * The space meter is the clinic's own files against its own allowance,
     * and it is the figure the bar is **drawn** from: the share, and the two
     * flags that colour it (amber from 80% on, red when nothing more fits).
     */
    public function test_the_space_meter_is_this_clinics_files_against_its_allowance(): void
    {
        $this->file(3 * StorageService::GB);

        $this->api()->getJson('/api/nav-counts')->assertOk()->assertExactJson($this->answer(0, 0, [
            'space' => ['used' => 3 * StorageService::GB, 'limit' => 5 * StorageService::GB,
                'percent' => 60, 'warn' => false, 'full' => false],
        ]));

        // Past the warning line, and then full: the same two flags the
        // dashboard's alert and the settings card are drawn from.
        $this->file(1 * StorageService::GB, 'two.pdf');

        $this->assertSame([80, true, false], array_values(array_intersect_key(
            $this->api()->getJson('/api/nav-counts')->json('space'),
            ['percent' => 0, 'warn' => 0, 'full' => 0])));

        $this->file(1 * StorageService::GB, 'three.pdf');

        $this->assertSame([100, true, true], array_values(array_intersect_key(
            $this->api()->getJson('/api/nav-counts')->json('space'),
            ['percent' => 0, 'warn' => 0, 'full' => 0])));
    }

    /** Another practice's files are in nobody else's meter. */
    public function test_the_space_meter_is_one_practices_own(): void
    {
        $this->file(3 * StorageService::GB);
        $other = $this->otherClinic();

        $this->assertSame(0, $this->apiAs($other)->getJson('/api/nav-counts')->json('space.used'));
    }

    /** The SMS meter is what the clinic has left to send — never what it has sent. */
    public function test_the_sms_meter_is_what_is_left_to_send(): void
    {
        app(SmsService::class)->credit($this->user, $this->user, 500);

        $this->assertSame(500, $this->api()->getJson('/api/nav-counts')->json('sms'));

        app(SmsService::class)->spend($this->user->id, 120);

        $this->assertSame(380, $this->api()->getJson('/api/nav-counts')->json('sms'));
    }

    /**
     * A colleague gets the badges and neither meter. Not because the figures
     * are secret — they read both of them elsewhere — but because the meters
     * are the way to the form that buys more, and that form is the account
     * holder's alone (App\Http\Middleware\EnsureClinicOwner).
     */
    public function test_a_colleague_is_handed_the_badges_and_no_meters(): void
    {
        $this->file(3 * StorageService::GB);
        app(SmsService::class)->credit($this->user, $this->user, 500);
        $this->request();

        $this->apiAs($this->subUser())->getJson('/api/nav-counts')->assertOk()->assertExactJson([
            'appointment_requests' => 1, 'product_orders' => 0, 'hospitalizations' => 0, 'space' => null, 'sms' => null,
            // A colleague is by definition not alone, so they always have a room.
            'chat' => 0,
            // And reads the practice's telling as the owner does: it is the
            // clinic's news and not the account holder's [333].
            'told' => 0,
            // A colleague has an owner to see acting, and nothing has been done yet [342].
            'activity' => 0,
        ]);
    }

    /**
     * The conversation's figure [327]: this **reader's** own unread count and
     * not the practice's, null while there is nobody to talk to, and never
     * counting what the reader said themselves.
     */
    public function test_the_chat_figure_is_this_readers_unread_messages(): void
    {
        $this->assertNull($this->api()->getJson('/api/nav-counts')->json('chat'));

        $colleague = $this->subUser();
        $this->assertSame(0, $this->api()->getJson('/api/nav-counts')->json('chat'));

        $this->apiAs($colleague)->postJson('/api/chat', ['body' => 'Το ραντεβού άλλαξε'])->assertCreated();

        $this->assertSame(1, $this->api()->getJson('/api/nav-counts')->json('chat'));
        // The one who wrote it is behind on nothing.
        $this->assertSame(0, $this->apiAs($colleague)->getJson('/api/nav-counts')->json('chat'));
    }

    /** Nobody without a clinic may ask: not an owner on the portal, not a stranger. */
    public function test_the_numbers_are_behind_the_same_door(): void
    {
        $this->portal()->getJson('/api/nav-counts')->assertUnauthorized();
        $this->getJson('/api/nav-counts')->assertUnauthorized();
    }
}
