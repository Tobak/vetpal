<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The Users page: every login one row each, a page at a time, for
 * administrators only — and any of them, a colleague included, can be opened.
 */
class AdminUserControllerTest extends TestCase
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

    public function test_every_login_is_listed_colleagues_included(): void
    {
        $this->subUser($this->user, 'nurse@example.com');

        $this->actingAs($this->admin)->getJson('/api/admin/users')->assertOk()
            ->assertJsonPath('total', 3)->assertJsonCount(3, 'data');
    }

    public function test_pages_follow_one_another_without_a_row_twice(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->otherClinic("clinic$i@example.com");
        }
        $first = collect($this->actingAs($this->admin)->getJson('/api/admin/users?limit=3')->json('data'))->pluck('id');
        $second = collect($this->actingAs($this->admin)->getJson('/api/admin/users?limit=3&offset=3')->json('data'))->pluck('id');

        $this->assertCount(3, $first);
        $this->assertCount(3, $second);
        $this->assertEmpty($first->intersect($second));
    }

    public function test_the_search_finds_a_login_by_address(): void
    {
        $nurse = $this->subUser($this->user, 'nurse@example.com');

        $this->actingAs($this->admin)->getJson('/api/admin/users?q=nurse@')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $nurse->id)
            ->assertJsonPath('data.0.role', 'colleague');
    }

    public function test_a_clinic_cannot_read_it(): void
    {
        $this->api()->getJson('/api/admin/users')->assertForbidden();
    }

    public function test_a_colleague_can_be_opened(): void
    {
        $nurse = $this->subUser($this->user, 'nurse@example.com');

        $this->actingAs($this->admin)->postJson("/api/admin/accounts/{$nurse->id}/impersonate")
            ->assertOk()->assertJsonStructure(['token']);
    }
}
