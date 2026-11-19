<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Models\PortalUser;
use App\Services\PortalAuthService;
use App\Support\Tenant;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The whole way in, against a real database: a link, a password, an account —
 * and the rules that make the link safe to send to an address anybody could
 * type in.
 */
class PortalAuthServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const EMAIL = 'maria@example.com';

    private const PASSWORD = 'Zymologist7-Owner';

    private PortalAuthService $service;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        config(['mail.test_to.address' => null, 'mail.locale' => null, 'app.url' => 'https://vetpal.net/backend/public']);
        $this->service = app(PortalAuthService::class);
        $this->seedClinic();
        $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => self::EMAIL]);
    }

    /** A request with a session of its own, as the app's own always has. */
    private function request(): Request
    {
        $request = Request::create('/api/portal/login', 'POST');
        $request->setLaravelSession(new Store('portal-test', new ArraySessionHandler(60)));

        return $request;
    }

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

    private function askForALink(string $email = self::EMAIL): string
    {
        $this->service->requestLink($email);

        return $this->tokenSent();
    }

    public function test_a_link_becomes_an_account_signed_in_on_the_spot(): void
    {
        $token = $this->askForALink();
        $request = $this->request();

        $user = $this->service->setPassword($request, $token, 'Μαρία', self::PASSWORD);

        $this->assertSame(self::EMAIL, $user['email']);
        $this->assertSame('Μαρία', $user['name']);
        $this->assertArrayNotHasKey('password', $user);
        $this->assertDatabaseHas('portal_users', ['email' => self::EMAIL, 'name' => 'Μαρία']);
        $this->assertTrue(Auth::guard('portal')->check());
        $this->assertNotNull($request->session()->get(PortalAuthService::SINCE));
    }

    public function test_the_language_the_page_was_read_in_is_kept_with_the_account(): void
    {
        app()->setLocale('el');
        $token = $this->askForALink();

        $this->service->setPassword($this->request(), $token, 'Μαρία', self::PASSWORD);

        $this->assertSame('el', PortalUser::firstWhere('email', self::EMAIL)->locale);
    }

    public function test_a_spent_link_cannot_be_spent_again(): void
    {
        $token = $this->askForALink();
        $this->service->setPassword($this->request(), $token, 'Μαρία', self::PASSWORD);

        try {
            $this->service->setPassword($this->request(), $token, 'Κάποιος', self::PASSWORD);
            $this->fail('a spent link made a second account');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
        $this->assertSame(1, PortalUser::where('email', self::EMAIL)->count());
    }

    public function test_the_same_flow_gives_an_existing_account_a_new_password(): void
    {
        $owner = $this->portalUser(self::EMAIL);
        $was = $owner->password;
        $token = $this->askForALink();

        $this->service->setPassword($this->request(), $token, '', 'Zymologist7-Other');

        $owner->refresh();
        $this->assertNotSame($was, $owner->password);
        $this->assertTrue(Hash::check('Zymologist7-Other', $owner->password));
        $this->assertSame('Μαρία Παπαδοπούλου', $owner->name, 'an empty name keeps the one they had');
    }

    public function test_signing_in_and_what_it_leaves_in_the_session(): void
    {
        $this->portalUser(self::EMAIL)->forceFill(['password' => self::PASSWORD])->save();
        $request = $this->request();

        $user = $this->service->login($request, ' Maria@Example.COM ', self::PASSWORD);

        $this->assertSame(self::EMAIL, $user['email']);
        $this->assertNotNull($request->session()->get(PortalAuthService::SINCE));
    }

    public function test_the_wrong_password_signs_nobody_in(): void
    {
        $this->portalUser(self::EMAIL)->forceFill(['password' => self::PASSWORD])->save();

        $this->assertNull($this->service->login($this->request(), self::EMAIL, 'not-it-at-all'));
        $this->assertFalse(Auth::guard('portal')->check());
    }

    public function test_an_account_no_clinic_lists_is_refused_and_deleted_at_the_door(): void
    {
        $this->portalUser(self::EMAIL)->forceFill(['password' => self::PASSWORD])->save();
        Tenant::table('owners')->where('email', self::EMAIL)->update(['email' => 'new@example.com']);

        try {
            $this->service->login($this->request(), self::EMAIL, self::PASSWORD);
            $this->fail('an account nobody lists was signed in');
        } catch (RecordException $e) {
            $this->assertSame(403, $e->status);
        }
        $this->assertDatabaseMissing('portal_users', ['email' => self::EMAIL]);
        $this->assertFalse(Auth::guard('portal')->check());
    }

    public function test_a_new_password_moves_the_moment_the_other_devices_are_judged_by(): void
    {
        $owner = $this->portalUser(self::EMAIL);
        $owner->forceFill(['password' => self::PASSWORD, 'password_set_at' => now()->subHour()->format('Y-m-d H:i:s')])->save();
        $before = $owner->password_set_at;

        $request = $this->request();
        $this->service->changePassword($request, $owner, 'Zymologist7-Other');

        $owner->refresh();
        $this->assertTrue(Carbon::parse($owner->password_set_at)->greaterThan(Carbon::parse($before)));
        $this->assertTrue(Hash::check('Zymologist7-Other', $owner->password));
        // This session goes on: its own moment was moved with it.
        $this->assertNotNull($request->session()->get(PortalAuthService::SINCE));
    }

    public function test_closing_the_account_leaves_the_clinics_records_alone(): void
    {
        $owner = $this->portalUser(self::EMAIL);
        $this->service->requestLink(self::EMAIL);

        $this->service->closeAccount($this->request(), $owner);

        $this->assertDatabaseMissing('portal_users', ['email' => self::EMAIL]);
        $this->assertDatabaseMissing('portal_links', ['email' => self::EMAIL]);
        $this->assertDatabaseHas('owners', ['email' => self::EMAIL, 'user_id' => $this->user->id]);
    }

    public function test_the_clinics_own_login_is_no_login_here(): void
    {
        // The vet's account has the same shape of credentials, on the other guard.
        $this->assertNull($this->service->login($this->request(), 'vet@example.com', 'secret-pass'));
    }
}
