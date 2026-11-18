<?php

namespace Tests\Feature\Http\Middleware;

use App\Repositories\UserRepository;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * **One login per account** [285], through the real routes: signing in writes
 * the session down on the row, and while the site is set to one login each,
 * every other session of that account is turned away with a reason the login
 * page can put into words.
 *
 * The device signed in **before** is the one that goes, never the one signing
 * in: a login is never refused, so nobody can be locked out by a browser they
 * no longer have. «Another device signs in» is exactly one thing here — the
 * row stamped with a session that is not this one — so that is what these
 * tests do, the sign-in that stamps it having a test of its own above.
 */
class EnsureSingleSessionTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    /** Requests from the app's own origin are "stateful" (session cookies). */
    private array $stateful = ['Referer' => 'http://localhost/'];

    /** A session id as Laravel writes them: 40 alphanumeric characters. */
    private const ELSEWHERE = 'cccccccccccccccccccccccccccccccccccccccc';

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->seedClinic();
    }

    private function switchOn(bool $on = true): void
    {
        app(SettingService::class)->setSingleSession($on);
    }

    private function signIn(): void
    {
        $this->postJson('/api/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], $this->stateful)->assertOk();
    }

    /**
     * What a sign-in on another device does to this account: the row names
     * that session instead.
     *
     * `forgetGuards` because the signed-in user is cached in the test's own
     * app (SKILLS §6) — without it the next request reads the row as it was
     * before the stamp, and this would pass by never having been asked.
     */
    private function signedInElsewhere(): void
    {
        app(UserRepository::class)->stampSession($this->user->id, self::ELSEWHERE);
        $this->app['auth']->forgetGuards();
    }

    public function test_signing_in_writes_the_session_down_on_the_row(): void
    {
        $this->assertNull($this->user->fresh()->session_id);
        $this->signIn();

        $stamp = $this->user->fresh()->session_id;
        $this->assertNotNull($stamp);
        $this->assertSame(session()->getId(), $stamp);
    }

    /**
     * The whole of it: the account is signed in somewhere else, and this
     * browser is told what became of it at its next request — a 401 whose
     * `reason` is what the login page says a sentence about.
     */
    public function test_a_login_elsewhere_ends_this_session_and_says_why(): void
    {
        $this->switchOn();
        $this->signIn();
        $this->signedInElsewhere();

        $this->getJson('/api/user', $this->stateful)
            ->assertStatus(401)
            ->assertJson(['reason' => 'elsewhere',
                'message' => 'Your account was signed in on another device, so this session was ended.']);
    }

    /** The session the row names goes on working, request after request. */
    public function test_the_device_that_signed_in_last_goes_on_working(): void
    {
        $this->switchOn();
        $this->signIn();

        $this->getJson('/api/user', $this->stateful)->assertOk();
        $this->getJson('/api/records/owners', $this->stateful)->assertOk();
    }

    /** Switched off, the stamp is written and read by nobody. */
    public function test_several_devices_are_allowed_while_it_is_off(): void
    {
        $this->signIn();
        $this->signedInElsewhere();

        $this->getJson('/api/user', $this->stateful)->assertOk();
    }

    /**
     * Signing out is left alone, as being deactivated is: a session on its way
     * out needs no second reason to go, and the alternative is a reader who
     * cannot even press «sign out» on the device that was ended.
     */
    public function test_an_ended_session_may_still_sign_itself_out(): void
    {
        $this->switchOn();
        $this->signIn();
        $this->signedInElsewhere();

        $this->postJson('/api/logout', [], $this->stateful)->assertNoContent();
    }

    /**
     * A password change keeps this session and ends the others — and re-stamps
     * the row, or the reader would be put out by their own last act: the id it
     * is compared against is the one `regenerate` has just replaced.
     */
    public function test_changing_the_password_leaves_this_session_working(): void
    {
        $this->switchOn();
        $this->signIn();

        $this->putJson('/api/user/password', ['current_password' => 'secret-pass',
            'password' => 'Another-pass-2', 'password_confirmation' => 'Another-pass-2'], $this->stateful)->assertOk();
        $this->assertSame(session()->getId(), $this->user->fresh()->session_id);
        $this->getJson('/api/user', $this->stateful)->assertOk();
    }
}
