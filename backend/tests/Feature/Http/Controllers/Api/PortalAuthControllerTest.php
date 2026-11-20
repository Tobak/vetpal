<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\PortalUser;
use App\Services\PortalAuthService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The way into the owners' portal over the API: asking for a link, spending
 * it, signing in, and the little an owner's account holds.
 *
 * The rule most of this is about is that **the answer never says whether the
 * address is known** — a page that said so could be used to find out who is a
 * vet's client.
 */
class PortalAuthControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const EMAIL = 'maria@example.com';

    private const NO_TOKEN = 'ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12';

    /** From the app's own origin, or Sanctum starts no session for an API request. */
    private const FROM_APP = ['Referer' => 'http://localhost/'];

    private const PASSWORD = 'Zymologist7-Owner';

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        config(['mail.test_to.address' => null, 'mail.locale' => null, 'app.url' => 'http://localhost/backend/public']);
        $this->seedClinic();
        $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => self::EMAIL]);
    }

    /** The token out of the last message sent (.env.testing keeps them in an array). */
    private function tokenSent(): string
    {
        $transport = Mail::getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $messages = $transport->messages()->all();
        $this->assertNotEmpty($messages, 'nothing was sent');
        $sent = end($messages)->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $sent);
        preg_match('~/portal/password/([0-9a-f]{64})~', (string) $sent->getHtmlBody(), $m);

        return $m[1] ?? '';
    }

    private function sentCount(): int
    {
        $transport = Mail::getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return count($transport->messages()->all());
    }

    /* ------------------------------------------------------------- the link */

    public function test_asking_for_a_link_answers_the_same_for_any_address(): void
    {
        $known = $this->postJson('/api/portal/password-link', ['email' => self::EMAIL], self::FROM_APP);
        $known->assertStatus(202)
            ->assertJsonPath('message', 'If a clinic has that address on your record, a link is on its way to it.');
        $this->assertSame(1, $this->sentCount());

        $unknown = $this->postJson('/api/portal/password-link', ['email' => 'nobody@example.com'], self::FROM_APP);
        $unknown->assertStatus(202)->assertExactJson($known->json());
        $this->assertSame(1, $this->sentCount(), 'nothing was sent to an address no clinic lists');

        // Nonsense answers the same way too, so a malformed address tells nobody anything.
        $this->postJson('/api/portal/password-link', ['email' => 'not-an-address'], self::FROM_APP)
            ->assertStatus(202)->assertExactJson($known->json());
    }

    public function test_only_the_hash_of_the_token_is_kept(): void
    {
        $this->postJson('/api/portal/password-link', ['email' => self::EMAIL], self::FROM_APP)->assertStatus(202);
        $token = $this->tokenSent();

        $this->assertNotSame('', $token);
        $row = DB::table('portal_links')->where('email', self::EMAIL)->first();
        $this->assertSame(hash('sha256', $token), $row->token);
        $this->assertDatabaseMissing('portal_links', ['token' => $token]);
    }

    public function test_reading_a_link_spends_nothing(): void
    {
        $this->postJson('/api/portal/password-link', ['email' => self::EMAIL], self::FROM_APP);
        $token = $this->tokenSent();

        $this->getJson("/api/portal/password/$token")->assertOk()
            ->assertJsonPath('email', self::EMAIL)->assertJsonPath('exists', false);
        // Still there: a mail scanner following the link has answered for nobody.
        $this->getJson("/api/portal/password/$token")->assertOk();
    }

    public function test_an_unknown_link_is_a_404_and_a_malformed_one_never_reaches_a_query(): void
    {
        $this->getJson('/api/portal/password/'.self::NO_TOKEN)->assertNotFound();
        $this->getJson('/api/portal/password/not-a-token')->assertNotFound();
    }

    public function test_a_link_older_than_the_week_is_refused(): void
    {
        $this->postJson('/api/portal/password-link', ['email' => self::EMAIL], self::FROM_APP);
        $token = $this->tokenSent();

        $this->travel(PortalAuthService::DAYS + 1)->days();

        $this->getJson("/api/portal/password/$token")->assertStatus(410);
    }

    /* --------------------------------------------------------- the password */

    public function test_choosing_a_password_makes_the_account_and_signs_them_in(): void
    {
        $this->postJson('/api/portal/password-link', ['email' => self::EMAIL], self::FROM_APP);
        $token = $this->tokenSent();

        $this->postJson("/api/portal/password/$token", ['name' => 'Μαρία',
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD], self::FROM_APP)
            ->assertCreated()
            ->assertJsonPath('user.email', self::EMAIL)
            ->assertJsonPath('user.name', 'Μαρία')
            ->assertJsonMissingPath('user.password');

        $this->assertDatabaseHas('portal_users', ['email' => self::EMAIL, 'name' => 'Μαρία']);
        // Signed in on the spot, and the session carries the moment it began.
        $this->getJson('/api/portal/me', self::FROM_APP)->assertOk()->assertJsonPath('user.email', self::EMAIL);
        $this->assertNotNull(PortalUser::firstWhere('email', self::EMAIL)->password_set_at);
    }

    public function test_a_link_works_once(): void
    {
        $this->postJson('/api/portal/password-link', ['email' => self::EMAIL], self::FROM_APP);
        $token = $this->tokenSent();
        $body = ['name' => 'Μαρία', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];

        $this->postJson("/api/portal/password/$token", $body, self::FROM_APP)->assertCreated();
        $this->postJson("/api/portal/password/$token", $body, self::FROM_APP)->assertNotFound();
        $this->assertSame(1, PortalUser::where('email', self::EMAIL)->count());
    }

    public function test_the_password_policy_is_the_apps_own(): void
    {
        $this->postJson('/api/portal/password-link', ['email' => self::EMAIL], self::FROM_APP);
        $token = $this->tokenSent();

        $this->postJson("/api/portal/password/$token", ['name' => 'Μαρία',
            'password' => 'short', 'password_confirmation' => 'short'], self::FROM_APP)
            ->assertStatus(422)->assertJsonValidationErrors('password');
        // Refused, so the link is still there to be used properly.
        $this->getJson("/api/portal/password/$token")->assertOk();
    }

    public function test_the_same_link_flow_resets_a_forgotten_password(): void
    {
        $owner = $this->portalUser(self::EMAIL, 'Μαρία Παπαδοπούλου');
        $was = $owner->password;

        $this->postJson('/api/portal/password-link', ['email' => self::EMAIL], self::FROM_APP)->assertStatus(202);
        $token = $this->tokenSent();
        $this->getJson("/api/portal/password/$token")->assertOk()->assertJsonPath('exists', true);
        $this->postJson("/api/portal/password/$token", ['name' => 'Μαρία Παπαδοπούλου',
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD], self::FROM_APP)->assertCreated();

        $this->assertSame(1, PortalUser::where('email', self::EMAIL)->count());
        $this->assertNotSame($was, PortalUser::firstWhere('email', self::EMAIL)->password);
    }

    /* ------------------------------------------------------------ signing in */

    public function test_signing_in_and_out(): void
    {
        $this->owner();

        $this->postJson('/api/portal/login', ['email' => self::EMAIL, 'password' => self::PASSWORD], self::FROM_APP)
            ->assertOk()->assertJsonPath('user.email', self::EMAIL);
        $this->getJson('/api/portal/me', self::FROM_APP)->assertOk();

        $this->postJson('/api/portal/logout', [], self::FROM_APP)->assertNoContent();
        $this->getJson('/api/portal/me', self::FROM_APP)->assertUnauthorized();
    }

    public function test_signing_in_keeps_the_pages_language_with_the_account(): void
    {
        $this->owner();

        $this->postJson('/api/portal/login', ['email' => self::EMAIL, 'password' => self::PASSWORD], self::FROM_APP + ['X-Locale' => 'it'])
            ->assertOk()->assertJsonPath('user.locale', 'it');
        $this->assertSame('it', PortalUser::firstWhere('email', self::EMAIL)->locale);
    }

    public function test_the_wrong_password_signs_nobody_in(): void
    {
        $this->owner();

        $this->postJson('/api/portal/login', ['email' => self::EMAIL, 'password' => 'not-it-at-all'], self::FROM_APP)
            ->assertStatus(422)->assertJsonPath('message', 'These credentials do not match our records.');
    }

    public function test_a_clinics_own_login_is_no_login_here_and_the_other_way_round(): void
    {
        $this->owner();

        // The vet's account, on the portal's door.
        $this->postJson('/api/portal/login', ['email' => 'vet@example.com', 'password' => 'secret-pass'], self::FROM_APP)
            ->assertStatus(422);
        // And the owner's, on the clinic's.
        $this->postJson('/api/login', ['email' => self::EMAIL, 'password' => self::PASSWORD], self::FROM_APP)
            ->assertStatus(422);
    }

    public function test_the_clinic_changing_the_address_takes_the_account_with_it(): void
    {
        $this->owner();

        // The clinic corrects the address: nobody lists the old one now, and the
        // listener has already taken the account (App\Listeners\ForgetPortalAccount).
        $this->api()->putJson('/api/records/owners/'.$this->ownerCode(), ['name' => 'Μαρία Παπαδοπούλου',
            'email' => 'maria.new@example.com'])->assertOk();

        $this->assertDatabaseMissing('portal_users', ['email' => self::EMAIL]);
        $this->postJson('/api/portal/login', ['email' => self::EMAIL, 'password' => self::PASSWORD], self::FROM_APP)
            ->assertStatus(422);
    }

    public function test_an_account_no_clinic_lists_any_more_is_deleted_at_the_door(): void
    {
        $this->owner();
        // The address changed where no listener runs — an import, a merge, a whole
        // clinic deleted by cascade. The sign-in is the second half of the rule.
        Tenant::table('owners')->where('email', self::EMAIL)->update(['email' => 'maria.new@example.com']);

        $this->postJson('/api/portal/login', ['email' => self::EMAIL, 'password' => self::PASSWORD], self::FROM_APP)
            ->assertStatus(403)
            ->assertJsonPath('message', 'Your clinic no longer has this email address on your record. Ask them to add it again.');
        $this->assertDatabaseMissing('portal_users', ['email' => self::EMAIL]);
    }

    public function test_a_second_clinic_listing_the_address_keeps_the_account(): void
    {
        $this->owner();
        $other = $this->otherClinic();
        Tenant::act($other->id, fn () => $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => self::EMAIL]));

        $this->api()->putJson('/api/records/owners/'.$this->ownerCode(), ['name' => 'Μαρία Παπαδοπούλου',
            'email' => 'maria.new@example.com'])->assertOk();

        $this->assertDatabaseHas('portal_users', ['email' => self::EMAIL]);
        $this->postJson('/api/portal/login', ['email' => self::EMAIL, 'password' => self::PASSWORD], self::FROM_APP)->assertOk();
    }

    /* ------------------------------------------------------- their own account */

    public function test_their_name_and_language_are_theirs_to_change(): void
    {
        $owner = $this->owner();

        $this->portal($owner)->putJson('/api/portal/me', ['name' => 'Μαρία Π.'])
            ->assertOk()->assertJsonPath('user.name', 'Μαρία Π.');
        $this->portal($owner)->putJson('/api/portal/me/locale', ['locale' => 'el'])
            ->assertOk()->assertJsonPath('user.locale', 'el');
        $this->portal($owner)->putJson('/api/portal/me/locale', ['locale' => 'xx'])->assertStatus(422);
    }

    public function test_the_address_cannot_be_changed_here(): void
    {
        $owner = $this->owner();

        $this->portal($owner)->putJson('/api/portal/me', ['name' => 'Μαρία', 'email' => 'someone.else@example.com'])->assertOk();

        $this->assertDatabaseHas('portal_users', ['id' => $owner->id, 'email' => self::EMAIL]);
    }

    public function test_a_new_password_needs_the_old_one_and_turns_the_other_sessions_away(): void
    {
        $owner = $this->owner();
        $fresh = 'Zymologist7-Other';

        $this->portal($owner)->putJson('/api/portal/me/password', ['current_password' => 'wrong-one',
            'password' => $fresh, 'password_confirmation' => $fresh])->assertStatus(422);

        $this->travel(2)->seconds();
        $this->portal($owner)->putJson('/api/portal/me/password', ['current_password' => self::PASSWORD,
            'password' => $fresh, 'password_confirmation' => $fresh])->assertOk();

        // Another device, signed in before the password was set: turned away.
        $this->withHeaders(self::FROM_APP)
            ->withSession([PortalAuthService::SINCE => now()->subMinute()->format('Y-m-d H:i:s')])
            ->actingAs($owner->fresh(), 'portal')
            ->getJson('/api/portal/me')->assertUnauthorized();
    }

    public function test_the_owner_closes_their_own_account_and_the_records_stay(): void
    {
        $owner = $this->owner();

        $this->portal($owner)->deleteJson('/api/portal/me')
            ->assertOk()->assertJsonPath('message', 'Your portal account was closed.');

        $this->assertDatabaseMissing('portal_users', ['id' => $owner->id]);
        $this->assertDatabaseMissing('portal_links', ['email' => self::EMAIL]);
        // The clinic's own record is untouched: this was only the way in.
        $this->assertDatabaseHas('owners', ['email' => self::EMAIL, 'user_id' => $this->user->id]);
    }

    /** An owner with a password, as the link flow leaves them. */
    private function owner(): PortalUser
    {
        $owner = $this->portalUser(self::EMAIL, 'Μαρία Παπαδοπούλου');
        $owner->password = self::PASSWORD;
        $owner->password_set_at = now()->format('Y-m-d H:i:s');
        $owner->save();

        return $owner;
    }

    private function ownerCode(): string
    {
        return (string) Tenant::table('owners')->where('email', self::EMAIL)->value('owner_id');
    }
}
