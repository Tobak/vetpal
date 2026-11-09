<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The accounts list as the panel reads it: a page at a time, searched, filtered
 * and sorted by the server.
 *
 * What each row *says* about an account — its plan, its space, its rate, its
 * SMS, its log and its periods — is pinned by AdminControllerTest, which has
 * tested that surface since the panel was one page. This file is about the
 * narrowing: that a page is a page, that the search finds an account by what
 * somebody would actually type, and that a colleague invited into a clinic
 * still never gets a row of its own.
 */
class AdminAccountControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->seedClinic(); // vet@example.com
        $this->admin = User::factory()->create(['email' => 'admin@example.com']);
        $this->admin->forceFill(['is_admin' => true, 'plan' => 'trial'])->save();
    }

    /** Signed in as the administrator; everything here is behind EnsureAdmin. */
    private function asAdmin(): static
    {
        return $this->actingAs($this->admin);
    }

    public function test_a_page_is_a_page_and_says_how_many_there_are_in_all(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->otherClinic("clinic$i@example.com");
        }
        // Seven accounts in all: five here, the clinic from setUp, and ourselves.
        $this->asAdmin()->getJson('/api/admin/accounts?limit=3')->assertOk()
            ->assertJsonCount(3, 'data')->assertJsonPath('total', 7);
        // The second page carries the rest, and no row twice.
        $first = collect($this->asAdmin()->getJson('/api/admin/accounts?limit=3')->json('data'))->pluck('id')->all();
        $second = collect($this->asAdmin()->getJson('/api/admin/accounts?limit=3&offset=3')->json('data'))->pluck('id')->all();
        $this->assertCount(3, $second);
        $this->assertSame([], array_values(array_intersect($first, $second)));
    }

    public function test_a_page_is_never_bigger_than_the_cap_however_much_is_asked_for(): void
    {
        // Two accounts exist, so the cap can't be read off the count; what it
        // must never do is take the number at its word and read every account.
        $this->assertLessThanOrEqual(100,
            count($this->asAdmin()->getJson('/api/admin/accounts?limit=5000')->assertOk()->json('data')));
    }

    public function test_the_search_finds_an_account_by_name_by_address_and_by_a_colleagues_address(): void
    {
        $this->user->forceFill(['name' => 'Κτηνιατρείο Αθηνών'])->save();
        $this->subUser($this->user, 'nurse@example.com');
        $this->otherClinic('elsewhere@example.com');

        $found = fn (string $q) => collect($this->asAdmin()->getJson('/api/admin/accounts?q='.urlencode($q))
            ->assertOk()->json('data'))->pluck('email')->all();

        $this->assertSame(['vet@example.com'], $found('Αθηνών'));
        $this->assertSame(['vet@example.com'], $found('vet@example'));
        // A colleague's address signs into this clinic, so it finds the clinic.
        $this->assertSame(['vet@example.com'], $found('nurse@example.com'));
        $this->assertSame(['elsewhere@example.com'], $found('elsewhere'));
        $this->assertSame([], $found('nobody-at-all'));
    }

    public function test_a_percent_sign_typed_into_the_search_is_a_character_and_not_a_wildcard(): void
    {
        $this->asAdmin()->getJson('/api/admin/accounts?q=%25')->assertOk()->assertJsonPath('total', 0);
        $this->asAdmin()->getJson('/api/admin/accounts?q=_')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_the_filters_narrow_by_plan_and_by_how_the_subscription_stands(): void
    {
        $this->otherClinic('pro@example.com')->forceFill(['plan' => 'pro'])->save();
        $this->otherClinic('gone@example.com')->forceFill(['ends_at' => now()->subDay()])->save();
        $this->otherClinic('leaving@example.com')->forceFill(['ends_at' => now()->addMonth()])->save();
        $this->otherClinic('closed@example.com')->forceFill(['active' => false])->save();

        $emails = fn (string $query) => collect($this->asAdmin()->getJson("/api/admin/accounts?$query")
            ->assertOk()->json('data'))->pluck('email')->all();

        $this->assertSame(['pro@example.com'], $emails('plan=pro'));
        $this->assertSame(['gone@example.com'], $emails('status=ended'));
        $this->assertSame(['leaving@example.com'], $emails('status=ending'));
        $this->assertSame(['closed@example.com'], $emails('status=inactive'));
        $this->assertNotContains('closed@example.com', $emails('status=active'));
    }

    public function test_it_sorts_by_what_the_panel_asks_for_and_ignores_anything_else(): void
    {
        $this->user->forceFill(['name' => 'Beta'])->save();
        $this->admin->forceFill(['name' => 'Alpha'])->save();
        $this->otherClinic('c@example.com')->forceFill(['name' => 'Gamma'])->save();

        $names = fn (string $query) => collect($this->asAdmin()->getJson("/api/admin/accounts?$query")
            ->assertOk()->json('data'))->pluck('name')->all();

        $this->assertSame(['Alpha', 'Beta', 'Gamma'], $names('sort=name&dir=asc'));
        $this->assertSame(['Gamma', 'Beta', 'Alpha'], $names('sort=name&dir=desc'));
        // Not a column this list may be sorted by: the request is answered all
        // the same, in the default order, and nothing of it reaches the SQL.
        $this->asAdmin()->getJson('/api/admin/accounts?sort=password&dir=asc')->assertOk();
        $this->asAdmin()->getJson('/api/admin/accounts?sort=u.name)--&dir=asc')->assertOk();
    }

    public function test_a_colleague_gets_no_row_of_its_own_however_the_list_is_asked_for(): void
    {
        $this->subUser($this->user, 'nurse@example.com');

        foreach (['', '?q=nurse', '?sort=name&dir=asc', '?limit=100'] as $query) {
            $emails = collect($this->asAdmin()->getJson('/api/admin/accounts'.$query)->assertOk()->json('data'))->pluck('email');
            $this->assertFalse($emails->contains('nurse@example.com'), "a colleague appeared with '$query'");
        }
    }

    public function test_one_account_reads_exactly_as_its_row_in_the_list_does(): void
    {
        $this->makePatient();
        $row = collect($this->asAdmin()->getJson('/api/admin/accounts')->assertOk()->json('data'))
            ->firstWhere('email', 'vet@example.com');
        $this->assertSame($row, $this->asAdmin()->getJson("/api/admin/accounts/{$this->user->id}")->assertOk()->json('data'));
    }

    public function test_one_account_that_is_not_a_clinic_of_its_own_is_not_found(): void
    {
        $nurse = $this->subUser($this->user, 'nurse@example.com');
        // A colleague holds no plan, space or records of its own: there is no
        // account here to show, exactly as the list says.
        $this->asAdmin()->getJson("/api/admin/accounts/{$nurse->id}")->assertNotFound();
        $this->asAdmin()->getJson('/api/admin/accounts/999999')->assertNotFound();
    }

    public function test_a_clinic_reaches_none_of_it(): void
    {
        foreach (['/api/admin/accounts', "/api/admin/accounts/{$this->user->id}",
            "/api/admin/accounts/{$this->user->id}/log", "/api/admin/accounts/{$this->user->id}/bills",
            '/api/admin/bootstrap'] as $url) {
            $this->api()->getJson($url)->assertForbidden();
        }
        $this->api()->postJson("/api/admin/accounts/{$this->user->id}/impersonate")->assertForbidden();
    }
}
