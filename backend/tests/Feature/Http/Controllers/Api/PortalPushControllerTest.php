<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\PortalUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * An owner listing and unlisting their own device over the API.
 *
 * The doors come first, as everywhere in the portal: a clinic's session
 * reaches none of these routes and an owner's reaches no clinic route. After
 * that, the thing worth checking is that both calls are **idempotent** — the
 * app re-sends what the browser holds on every page load, and a device that
 * comes back is not a second device.
 */
class PortalPushControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/abc123';

    private PortalUser $reader;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->seedClinic();
        $this->pushIsOn();
        $this->reader = $this->portalUser();
    }

    public function test_an_owner_lists_their_own_device(): void
    {
        $this->portal($this->reader)->postJson('/api/portal/push', $this->subscription())->assertNoContent();

        $row = DB::table('portal_push_subscriptions')->first();
        $this->assertSame((int) $this->reader->id, (int) $row->portal_user_id);
        $this->assertSame(self::ENDPOINT, $row->endpoint);
        $this->assertSame(hash('sha256', self::ENDPOINT), $row->endpoint_hash);
    }

    public function test_the_same_browser_sending_itself_again_is_one_device(): void
    {
        $this->portal($this->reader)->postJson('/api/portal/push', $this->subscription())->assertNoContent();
        $this->portal($this->reader)->postJson('/api/portal/push', $this->subscription())->assertNoContent();

        $this->assertSame(1, DB::table('portal_push_subscriptions')->count());
    }

    public function test_the_count_is_the_accounts_own_devices(): void
    {
        $this->portal($this->reader)->postJson('/api/portal/push', $this->subscription())->assertNoContent();
        $this->portal($this->reader)->postJson('/api/portal/push',
            $this->subscription('https://push.example.test/b'))->assertNoContent();

        $this->portal($this->reader)->getJson('/api/portal/push')->assertOk()->assertExactJson(['devices' => 2]);
    }

    public function test_a_device_is_unlisted_again(): void
    {
        $this->portal($this->reader)->postJson('/api/portal/push', $this->subscription())->assertNoContent();

        $this->portal($this->reader)->postJson('/api/portal/push/off', ['endpoint' => self::ENDPOINT])->assertNoContent();

        $this->assertSame(0, DB::table('portal_push_subscriptions')->count());
    }

    public function test_unlisting_something_already_gone_is_no_error(): void
    {
        $this->portal($this->reader)->postJson('/api/portal/push/off', ['endpoint' => self::ENDPOINT])->assertNoContent();
    }

    public function test_nobody_unlists_another_readers_device(): void
    {
        $this->portal($this->reader)->postJson('/api/portal/push', $this->subscription())->assertNoContent();
        $somebodyElse = $this->portalUser('giannis@example.com', 'Γιάννης');

        $this->portal($somebodyElse)->postJson('/api/portal/push/off', ['endpoint' => self::ENDPOINT])->assertNoContent();

        // Answered the same either way — an endpoint is not a secret and the
        // answer says nothing about whose it is — and nothing was deleted.
        $this->assertSame(1, DB::table('portal_push_subscriptions')->count());
    }

    public function test_a_clinics_session_reaches_none_of_it(): void
    {
        $this->api()->postJson('/api/portal/push', $this->subscription())->assertUnauthorized();
        $this->api()->postJson('/api/portal/push/off', ['endpoint' => self::ENDPOINT])->assertUnauthorized();
        $this->api()->getJson('/api/portal/push')->assertUnauthorized();
    }

    public function test_nobody_at_all_reaches_it(): void
    {
        $this->postJson('/api/portal/push', $this->subscription())->assertUnauthorized();
    }

    public function test_with_no_keys_there_is_nothing_to_list_a_device_for(): void
    {
        config(['webpush.public_key' => '', 'webpush.private_key' => '']);

        $this->portal($this->reader)->postJson('/api/portal/push', $this->subscription())->assertNotFound();
        $this->assertSame(0, DB::table('portal_push_subscriptions')->count());
    }

    public function test_what_the_browser_sends_has_to_look_like_a_subscription(): void
    {
        $this->portal($this->reader)->postJson('/api/portal/push', [])->assertStatus(422);
        // Not https: not a push service.
        $this->portal($this->reader)->postJson('/api/portal/push',
            $this->subscription('http://push.example.test/a'))->assertStatus(422);
        $this->portal($this->reader)->postJson('/api/portal/push',
            ['endpoint' => self::ENDPOINT, 'keys' => ['p256dh' => 'p']])->assertStatus(422);

        $this->assertSame(0, DB::table('portal_push_subscriptions')->count());
    }

    /**
     * The key a browser needs before it can subscribe comes with the account
     * on every answer — and is null where there is none, which is how the
     * settings page knows to draw no card.
     */
    public function test_the_public_key_comes_with_the_account(): void
    {
        $this->portal($this->reader)->getJson('/api/portal/me')
            ->assertOk()->assertJsonPath('user.push_key', config('webpush.public_key'));

        config(['webpush.public_key' => '', 'webpush.private_key' => '']);
        $this->portal($this->reader)->getJson('/api/portal/me')
            ->assertOk()->assertJsonPath('user.push_key', null);
    }

    /**
     * A password set or reset signs the other devices out
     * (App\Http\Middleware\EnsurePortalSession); it drops the devices being
     * told as well, for the same reason. One still in the owner's own hands
     * comes back by itself on their next visit (core/push.ts `sync`).
     */
    public function test_changing_the_password_drops_every_device(): void
    {
        $this->portal($this->reader)->postJson('/api/portal/push', $this->subscription())->assertNoContent();

        $this->portal($this->reader)->putJson('/api/portal/me/password', [
            'current_password' => 'password',
            'password' => 'A-new-long-pass9',
            'password_confirmation' => 'A-new-long-pass9',
        ])->assertOk();

        $this->assertSame(0, DB::table('portal_push_subscriptions')->count());
    }

    /** @return array<string, mixed> */
    private function subscription(string $endpoint = self::ENDPOINT): array
    {
        return ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'a-public-key', 'auth' => 'a-secret']];
    }
}
