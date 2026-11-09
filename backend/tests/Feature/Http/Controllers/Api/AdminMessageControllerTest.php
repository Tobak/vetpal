<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The messages list as the panel reads it: both sources in one list, searched
 * and paged.
 *
 * Marking one read, unread or answered, and what an answer does to it, are
 * pinned by AdminControllerTest. This file is about the narrowing — and about
 * the one thing that changed: `source` left out now means **both** of them,
 * where it used to default to the app's and leave the landing page's a tab away.
 */
class AdminMessageControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->seedClinic();
        $this->admin = User::factory()->create(['email' => 'admin@example.com']);
        $this->admin->forceFill(['is_admin' => true, 'plan' => 'trial'])->save();
    }

    private function asAdmin(): static
    {
        return $this->actingAs($this->admin);
    }

    /** A message straight into the table, so a test can set its source and status. */
    private function message(string $source, string $message, string $status = 'unread', array $extra = []): void
    {
        DB::table('messages')->insert($extra + [
            'source' => $source, 'message' => $message, 'status' => $status,
            'user_id' => $source === 'app' ? $this->user->id : null,
            'category' => $source === 'app' ? 'problem' : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_both_sources_are_one_list_and_either_is_a_filter(): void
    {
        $this->message('app', 'The calendar is slow');
        $this->message('landing', 'How much is Clinic?', 'unread', ['name' => 'Νίκος', 'email' => 'nikos@example.com']);

        $this->asAdmin()->getJson('/api/admin/messages')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('total', 2);
        $this->asAdmin()->getJson('/api/admin/messages?source=app')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.source', 'app');
        $this->asAdmin()->getJson('/api/admin/messages?source=landing')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.source', 'landing');
        // Unread is counted per source either way, for the links' badges.
        $this->asAdmin()->getJson('/api/admin/messages')->assertOk()
            ->assertJsonPath('unread.app', 1)->assertJsonPath('unread.landing', 1);
    }

    public function test_the_status_chips_count_what_is_behind_them_and_the_filter_narrows_to_it(): void
    {
        $this->message('app', 'one', 'unread');
        $this->message('app', 'two', 'read');
        $this->message('landing', 'three', 'answered');

        $this->asAdmin()->getJson('/api/admin/messages')->assertOk()
            ->assertJsonPath('counts.unread', 1)->assertJsonPath('counts.read', 1)
            ->assertJsonPath('counts.answered', 1)->assertJsonPath('total', 3);
        $this->asAdmin()->getJson('/api/admin/messages?status=read')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('total', 1);
        $this->asAdmin()->getJson('/api/admin/messages?status=nonsense')->assertUnprocessable();
        $this->asAdmin()->getJson('/api/admin/messages?source=nonsense')->assertUnprocessable();
    }

    public function test_the_search_reads_the_message_the_sender_and_the_answer(): void
    {
        $this->message('app', 'The calendar is slow on Mondays');
        $this->message('landing', 'Price, please', 'answered',
            ['name' => 'Νίκος Παπάς', 'email' => 'nikos@example.com', 'phone' => '6971234567', 'reply' => 'Clinic is €29']);

        $found = fn (string $q) => collect($this->asAdmin()->getJson('/api/admin/messages?q='.urlencode($q))
            ->assertOk()->json('data'))->pluck('message')->all();

        $this->assertSame(['The calendar is slow on Mondays'], $found('Mondays'));
        $this->assertSame(['Price, please'], $found('Παπάς'));
        $this->assertSame(['Price, please'], $found('nikos@'));
        $this->assertSame(['Price, please'], $found('6971234567'));
        // The answer we wrote is searched too: it is how a thread is found again.
        $this->assertSame(['Price, please'], $found('€29'));
        $this->assertSame([], $found('nothing like this'));
        // A wildcard typed in is a character.
        $this->asAdmin()->getJson('/api/admin/messages?q=%25')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_a_page_is_a_page_and_never_bigger_than_the_cap(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->message('app', "message $i");
        }
        $this->asAdmin()->getJson('/api/admin/messages?limit=2')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('total', 6);
        $this->asAdmin()->getJson('/api/admin/messages?limit=2&offset=4')->assertOk()->assertJsonCount(2, 'data');
        $this->assertLessThanOrEqual(100,
            count($this->asAdmin()->getJson('/api/admin/messages?limit=5000')->assertOk()->json('data')));
    }

    public function test_a_clinic_reaches_none_of_it(): void
    {
        $this->message('app', 'mine');
        $id = (int) DB::table('messages')->value('id');
        $this->api()->getJson('/api/admin/messages')->assertForbidden();
        $this->api()->patchJson("/api/admin/messages/$id", ['status' => 'read'])->assertForbidden();
    }
}
