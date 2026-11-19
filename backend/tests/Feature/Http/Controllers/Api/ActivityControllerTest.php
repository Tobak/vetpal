<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use App\Services\ActivityService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The clinic's activity log over the API [342]: what a practice's people do
 * is written as they do it, read a day at a time, polled, and counted for the
 * others who have not seen it.
 *
 * Everything here goes through the real app — a record saved by the card's
 * own route, an owner told by the notify route — because the log is written
 * by a listener and the only honest test of a listener is the act itself.
 */
class ActivityControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private User $nurse;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->travelTo(now()->startOfDay()->addHours(10));
        $this->seedClinic();
        $this->user->forceFill(['name' => 'Μαρία Παπαδοπούλου'])->save();
        $this->nurse = $this->subUser();
        $this->nurse->forceFill(['name' => 'Πέτρος Σαββίδης'])->save();
    }

    /** @return array<int, array<string, mixed>> */
    private function today(?User $as = null): array
    {
        return ($as ? $this->apiAs($as) : $this->api())->getJson('/api/activity')->assertOk()->json('entries');
    }

    /** A room created, renamed, saved untouched and deleted: three lines, the deletion still named. */
    public function test_a_record_created_changed_and_deleted_is_three_lines(): void
    {
        $id = $this->api()->postJson('/api/records/rooms', ['name' => 'Αίθουσα 3'])->assertCreated()->json('data.room_id');
        $this->api()->putJson("/api/records/rooms/{$id}", ['name' => 'Αίθουσα Γ'])->assertOk();
        // Saved again without a change: not an act.
        $this->api()->putJson("/api/records/rooms/{$id}", ['name' => 'Αίθουσα Γ'])->assertOk();
        $this->api()->deleteJson("/api/records/rooms/{$id}")->assertOk();

        $entries = $this->today($this->nurse);
        $this->assertSame(['deleted', 'updated', 'created'], array_column($entries, 'action'));
        $this->assertSame(['Αίθουσα Γ', 'Αίθουσα Γ', 'Αίθουσα 3'], array_column($entries, 'subject_name'));
        $this->assertSame(['Μαρία Παπαδοπούλου'], array_values(array_unique(array_column($entries, 'person_name'))));
        // Whose act it was is said as `mine`, never as an account's id.
        $this->assertFalse($entries[0]['mine']);
        $this->assertArrayNotHasKey('person_id', $entries[0]);
        // The room is gone: nothing to link to any more.
        $this->assertSame([false, false, false], array_column($entries, 'there'));
        $this->assertSame('rooms', $entries[0]['subject_table']);
    }

    /** A record that belongs to an animal is named by the animal and the moment. */
    public function test_an_appointment_is_named_by_its_animal(): void
    {
        $pet = $this->makePatient(['name' => 'Λούνα']);
        $this->api()->postJson('/api/records/appointments', [
            'patient_id' => $pet->patient_id, 'start_time' => now()->addDay()->format('Y-m-d').'T09:00',
            'status' => 'scheduled', 'room_id' => $this->roomId(),
        ])->assertCreated();

        $entry = $this->today()[0];
        $this->assertSame('Λούνα · '.now()->addDay()->format('Y-m-d').' 09:00', $entry['subject_name']);
        $this->assertTrue($entry['there']);
        $this->assertTrue($entry['mine']);
    }

    /** A part saved as part of a record is not an act of its own. */
    public function test_a_records_parts_are_not_logged(): void
    {
        $pet = $this->makePatient();
        $visit = $this->create('clinical_history', ['patient_id' => $pet->patient_id, 'visit_date' => now()->format('Y-m-d')]);
        $product = $this->create('products', ['name' => 'Σύριγγα', 'unit' => 'pcs', 'stock' => 10]);

        $this->api()->postJson('/api/records/stock_usage', [
            'record_id' => $visit->record_id, 'product_id' => $product->product_id, 'quantity' => 1,
        ])->assertCreated();

        $this->assertSame([], $this->today());
    }

    /** An owner told by email is a line, named by the animal. */
    public function test_telling_an_owner_is_logged(): void
    {
        $pet = $this->makePatient(['name' => 'Ρεξ']);
        $appointment = $this->create('appointments', ['patient_id' => $pet->patient_id,
            'start_time' => now()->addDay()->format('Y-m-d').' 09:00:00', 'status' => 'scheduled', 'reason' => 'Εμβόλιο']);

        $this->apiAs($this->nurse)->postJson('/api/notify/email', ['about' => 'appointment', 'id' => $appointment->appointment_id])->assertOk();

        $entry = $this->today()[0];
        $this->assertSame(['told_email', 'appointments', 'Πέτρος Σαββίδης', 'Εμβόλιο'],
            [$entry['action'], $entry['subject_table'], $entry['person_name'], $entry['detail']]);
        $this->assertStringStartsWith('Ρεξ · ', $entry['subject_name']);
    }

    /** The others' acts are the unseen figure; one's own never are; seeing moves forwards only. */
    public function test_the_unseen_figure_is_the_others_acts(): void
    {
        $this->api()->postJson('/api/records/rooms', ['name' => 'Α'])->assertCreated();
        $this->api()->postJson('/api/records/rooms', ['name' => 'Β'])->assertCreated();
        $this->apiAs($this->nurse)->postJson('/api/records/rooms', ['name' => 'Γ'])->assertCreated();

        $this->assertSame(2, $this->apiAs($this->nurse)->getJson('/api/nav-counts')->json('activity'));
        $this->assertSame(1, $this->api()->getJson('/api/nav-counts')->json('activity'));

        $read = $this->apiAs($this->nurse)->getJson('/api/activity')->json();
        $this->assertSame(2, $read['unseen']);
        $this->assertSame(0, $read['seen']);
        $this->assertSame(0, $this->apiAs($this->nurse)->postJson('/api/activity/seen', ['id' => $read['newest']])->json('unseen'));
        // Never backwards, and never past what there is.
        $this->apiAs($this->nurse)->postJson('/api/activity/seen', ['id' => 1])->assertOk();
        $this->apiAs($this->nurse)->postJson('/api/activity/seen', ['id' => 999999])->assertOk();
        $this->assertSame((int) $read['newest'], (int) $this->nurse->fresh()->activity_seen_id);
        $this->assertSame(0, $this->apiAs($this->nurse->fresh())->getJson('/api/nav-counts')->json('activity'));
    }

    /** The badge's live figure [343]: each person's own, moving as the others act. */
    public function test_the_live_figure_is_each_persons_own(): void
    {
        $this->assertSame(0, $this->apiAs($this->nurse)->getJson('/api/activity/unseen')->json('unseen'));

        $this->api()->postJson('/api/records/rooms', ['name' => 'Α'])->assertCreated();

        $this->assertSame(1, $this->apiAs($this->nurse)->getJson('/api/activity/unseen')->json('unseen'));
        $this->assertSame(0, $this->api()->getJson('/api/activity/unseen')->json('unseen'));
        $this->apiAs($this->otherClinic())->getJson('/api/activity/unseen')->assertOk()->assertExactJson(['unseen' => null]);
    }

    /** A day a page at a time [344][345]: the newest page, then the next, and `more` until there is none. */
    public function test_a_day_comes_a_page_at_a_time(): void
    {
        $page = ActivityService::PAGE;
        $total = 2 * $page + 3;
        foreach (range(1, $total) as $n) {
            $this->api()->postJson('/api/records/rooms', ['name' => "Αίθουσα $n"])->assertCreated();
        }

        $first = $this->api()->getJson('/api/activity')->json();
        $this->assertCount($page, $first['entries']);
        $this->assertSame("Αίθουσα $total", $first['entries'][0]['subject_name']);
        $this->assertTrue($first['more']);

        $second = $this->api()->getJson('/api/activity?day='.$first['day'].'&before='.$first['entries'][$page - 1]['id'])->json();
        $this->assertCount($page, $second['entries']);
        $this->assertSame('Αίθουσα '.($total - $page), $second['entries'][0]['subject_name']);
        $this->assertTrue($second['more']);

        $third = $this->api()->getJson('/api/activity?day='.$first['day'].'&before='.$second['entries'][$page - 1]['id'])->json();
        $this->assertSame(['Αίθουσα 3', 'Αίθουσα 2', 'Αίθουσα 1'], array_column($third['entries'], 'subject_name'));
        $this->assertFalse($third['more']);
    }

    /** The poll: what is newer than an id, oldest first. */
    public function test_the_poll_hands_over_what_is_newer(): void
    {
        $this->api()->postJson('/api/records/rooms', ['name' => 'Α'])->assertCreated();
        $newest = $this->api()->getJson('/api/activity')->json('newest');
        $this->apiAs($this->nurse)->postJson('/api/records/rooms', ['name' => 'Β'])->assertCreated();
        $this->apiAs($this->nurse)->postJson('/api/records/rooms', ['name' => 'Γ'])->assertCreated();

        $this->assertSame(['Β', 'Γ'], array_column($this->api()->getJson("/api/activity?after={$newest}")->json('entries'), 'subject_name'));
        $this->assertSame([], $this->api()->getJson('/api/activity?after=abc')->json('entries'));
    }

    /** A day is a day; one still to come, or not a date, is today. */
    public function test_a_day_at_a_time(): void
    {
        $this->travelTo(now()->subDay());
        $this->api()->postJson('/api/records/rooms', ['name' => 'Χθες'])->assertCreated();
        $this->travelBack();
        $this->travelTo(now()->startOfDay()->addHours(10));
        $this->api()->postJson('/api/records/rooms', ['name' => 'Σήμερα'])->assertCreated();

        $yesterday = now()->subDay()->format('Y-m-d');
        $this->assertSame(['Χθες'], array_column($this->api()->getJson("/api/activity?day={$yesterday}")->json('entries'), 'subject_name'));
        foreach (['', 'nonsense', '2026-02-30', now()->addDay()->format('Y-m-d')] as $day) {
            $read = $this->api()->getJson('/api/activity?day='.$day)->json();
            $this->assertSame(now()->format('Y-m-d'), $read['day'], $day);
            $this->assertSame(['Σήμερα'], array_column($read['entries'], 'subject_name'));
        }
    }

    /** Kept ninety days: reading a day lets go of what is older. */
    public function test_what_is_older_than_ninety_days_goes(): void
    {
        Tenant::act((int) $this->user->id, fn () => DB::table('activity_log')->insert([
            ['user_id' => $this->user->id, 'person_name' => 'Παλιό', 'action' => 'created', 'created_at' => now()->subDays(91)],
            ['user_id' => $this->user->id, 'person_name' => 'Νέο', 'action' => 'created', 'created_at' => now()->subDays(89)],
        ]));

        $this->api()->getJson('/api/activity')->assertOk();

        $this->assertSame(['Νέο'], DB::table('activity_log')->pluck('person_name')->all());
    }

    /** Another practice's acts are nowhere in this one's log or figure. */
    public function test_a_practices_log_is_its_own(): void
    {
        $other = $this->otherClinic();
        $this->subUser($other, 'their-nurse@example.com');
        $this->apiAs($other)->postJson('/api/records/rooms', ['name' => 'Ξένη'])->assertCreated();

        $this->assertSame([], $this->today());
        $this->assertSame(0, $this->api()->getJson('/api/nav-counts')->json('activity'));
    }

    /** What an administrator does while viewing the account is signed VetPal, and is nobody's own. */
    public function test_support_is_signed_vetpal(): void
    {
        // From the app (a Referer of ours), as the panel's own requests are: that is what gives an API request its session.
        $this->api()->withSession(['impersonator_id' => 1])
            ->postJson('/api/records/rooms', ['name' => 'Από την υποστήριξη'], ['Referer' => 'http://localhost/'])->assertCreated();

        $entry = $this->today()[0];
        $this->assertTrue($entry['support']);
        $this->assertSame('VetPal', $entry['person_name']);
        $this->assertFalse($entry['mine']);
        $this->assertSame(1, $this->api()->getJson('/api/nav-counts')->json('activity'));
    }

    /** Signed in is the door: an owner on the portal and a stranger reach none of it. */
    public function test_the_log_is_behind_the_clinics_door(): void
    {
        $this->portal()->getJson('/api/activity')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/activity')->assertUnauthorized();
        $this->postJson('/api/activity/seen', ['id' => 1])->assertUnauthorized();
    }
}
