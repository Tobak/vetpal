<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** Admin "log in as account": minting the one-time token, starting and ending the session, and its guardrails. */
class ImpersonationControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private User $admin;

    /** Stateful (session) headers: Sanctum only starts a session for a request from the app's own origin. */
    private const FROM_APP = ['Referer' => 'http://localhost/'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        app()->setLocale('en');
        $this->seedClinic(); // vet@example.com: an ordinary account with a clinic
        $this->admin = User::factory()->create(['email' => 'admin@example.com']);
        $this->admin->is_admin = true;
        $this->admin->save();
    }

    private function mint(int $targetId): string
    {
        return $this->actingAs($this->admin)->postJson("/api/admin/accounts/{$targetId}/impersonate", [], self::FROM_APP)
            ->assertOk()->json('token');
    }

    public function test_an_admin_opens_an_account_then_returns_to_their_own(): void
    {
        $token = $this->mint($this->user->id);
        $this->assertDatabaseHas('impersonations', ['admin_id' => $this->admin->id, 'target_id' => $this->user->id, 'started_at' => null]);

        // Spending the token becomes the account; the admin is named on it, and kept in the session.
        $this->actingAs($this->admin)->postJson('/api/impersonate/start', ['token' => $token], self::FROM_APP)
            ->assertOk()
            ->assertJsonPath('user.id', $this->user->id)
            ->assertJsonPath('user.is_admin', false)
            ->assertJsonPath('user.impersonator.id', $this->admin->id)
            ->assertJsonPath('user.impersonator.name', $this->admin->name)
            ->assertSessionHas('impersonator_id', $this->admin->id);
        $this->assertDatabaseMissing('impersonations', ['target_id' => $this->user->id, 'token_hash' => hash('sha256', $token)]);
        $row = DB::table('impersonations')->where('admin_id', $this->admin->id)->first();
        $this->assertNotNull($row->started_at);
        $this->assertNull($row->token_hash); // the token is spent and can never be used again

        // Returning to the admin's own account: no impersonator, the session is cleared, the row is closed.
        $this->actingAs($this->user)
            ->withSession(['impersonator_id' => $this->admin->id, 'impersonation_id' => (int) $row->id])
            ->postJson('/api/impersonate/stop', [], self::FROM_APP)
            ->assertOk()
            ->assertJsonPath('user.id', $this->admin->id)
            ->assertJsonPath('user.is_admin', true)
            ->assertJsonMissingPath('user.impersonator')
            ->assertSessionMissing('impersonator_id');
        $this->assertNotNull(DB::table('impersonations')->where('id', $row->id)->value('ended_at'));
    }

    public function test_the_token_is_single_use_and_bound_to_the_admin_who_made_it(): void
    {
        // A second admin can't spend the first admin's token.
        $other = User::factory()->create(['email' => 'admin2@example.com']);
        $other->is_admin = true;
        $other->save();
        $token = $this->mint($this->user->id);
        $this->actingAs($other)->postJson('/api/impersonate/start', ['token' => $token], self::FROM_APP)->assertForbidden();

        // Spent once, it can't be spent again. (A fresh session for the retry: the first start signed
        // this test's session in as the target, as a real second visit would not carry over.)
        $this->actingAs($this->admin)->postJson('/api/impersonate/start', ['token' => $token], self::FROM_APP)->assertOk();
        $this->flushSession();
        $this->actingAs($this->admin)->postJson('/api/impersonate/start', ['token' => $token], self::FROM_APP)->assertForbidden();
    }

    public function test_a_token_expires(): void
    {
        $token = $this->mint($this->user->id);
        $this->travel(61)->seconds();
        $this->actingAs($this->admin)->postJson('/api/impersonate/start', ['token' => $token], self::FROM_APP)
            ->assertForbidden()->assertJsonPath('message', 'This login link is invalid or has expired.');
    }

    public function test_an_admin_cannot_open_themselves_another_admin_or_a_deactivated_account(): void
    {
        $this->actingAs($this->admin)->postJson("/api/admin/accounts/{$this->admin->id}/impersonate", [], self::FROM_APP)
            ->assertUnprocessable()->assertJsonPath('message', 'You can\'t log in as your own account.');

        $other = User::factory()->create(['email' => 'admin2@example.com']);
        $other->is_admin = true;
        $other->save();
        $this->actingAs($this->admin)->postJson("/api/admin/accounts/{$other->id}/impersonate", [], self::FROM_APP)
            ->assertUnprocessable()->assertJsonPath('message', 'You can\'t log in as another administrator.');

        $this->user->active = false;
        $this->user->save();
        $this->actingAs($this->admin)->postJson("/api/admin/accounts/{$this->user->id}/impersonate", [], self::FROM_APP)
            ->assertUnprocessable();

        $this->actingAs($this->admin)->postJson('/api/admin/accounts/999999/impersonate', [], self::FROM_APP)->assertNotFound();
    }

    public function test_only_administrators_can_mint_a_token(): void
    {
        $this->actingAs($this->user)->postJson("/api/admin/accounts/{$this->admin->id}/impersonate", [], self::FROM_APP)
            ->assertForbidden();
        $this->assertSame(0, DB::table('impersonations')->count());
    }

    public function test_stop_does_nothing_when_not_impersonating(): void
    {
        $this->actingAs($this->user)->postJson('/api/impersonate/stop', [], self::FROM_APP)
            ->assertUnprocessable()->assertJsonPath('message', 'You are not viewing another account.');
    }
}
