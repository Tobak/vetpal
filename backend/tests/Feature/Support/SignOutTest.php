<?php

namespace Tests\Feature\Support;

use App\Models\PortalUser;
use App\Models\User;
use App\Services\AuthService;
use App\Services\PortalAuthService;
use App\Support\SignOut;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * One address, two accounts, two passwords, one browser: a vet who is also an
 * owner at a colleague's practice signs in to their clinic and to the portal
 * with the same address, and leaving either leaves the other where it was.
 */
class SignOutTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const EMAIL = 'eleni@example.com';

    private const CLINIC_PASSWORD = 'Zymologist7-Clinic';

    private const PORTAL_PASSWORD = 'Quartzite9-Owner';

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->seedClinic();
        // Their own clinic's login …
        User::factory()->create(['email' => self::EMAIL, 'password' => self::CLINIC_PASSWORD]);
        // … and an owner at this one, with a portal account of their own.
        $this->create('owners', ['name' => 'Ελένη Δημητρίου', 'email' => self::EMAIL]);
        PortalUser::factory()->create(['email' => self::EMAIL, 'password' => self::PORTAL_PASSWORD]);
    }

    /**
     * A request on the session the guards themselves write to, as every real
     * request is: the two logins have to be seen sharing it.
     */
    private function request(): Request
    {
        $request = Request::create('/api/login', 'POST');
        $request->setLaravelSession(app('session.store'));
        $request->setUserResolver(fn () => Auth::guard('web')->user());

        return $request;
    }

    private function signedIn(Request $request, string $guard): bool
    {
        $named = Auth::guard($guard);
        $this->assertInstanceOf(SessionGuard::class, $named);

        return $request->session()->has($named->getName());
    }

    /** Both, in one browser, each by its own password. */
    private function signInToBoth(Request $request): void
    {
        $this->assertNotNull(app(AuthService::class)->login($request, self::EMAIL, self::CLINIC_PASSWORD, false));
        $this->assertNotNull(app(PortalAuthService::class)->login($request, self::EMAIL, self::PORTAL_PASSWORD));
        $this->assertTrue($this->signedIn($request, 'web'));
        $this->assertTrue($this->signedIn($request, 'portal'));
    }

    public function test_each_password_opens_its_own_account_only(): void
    {
        $this->assertTrue(Auth::guard('web')->validate(['email' => self::EMAIL, 'password' => self::CLINIC_PASSWORD]));
        $this->assertFalse(Auth::guard('web')->validate(['email' => self::EMAIL, 'password' => self::PORTAL_PASSWORD]));
        $this->assertTrue(Auth::guard('portal')->validate(['email' => self::EMAIL, 'password' => self::PORTAL_PASSWORD]));
        $this->assertFalse(Auth::guard('portal')->validate(['email' => self::EMAIL, 'password' => self::CLINIC_PASSWORD]));
    }

    public function test_signing_in_to_the_portal_keeps_the_clinic_session_the_one_signed_in_last(): void
    {
        $request = $this->request();
        $this->signInToBoth($request);

        // The portal's sign-in gave the session a new id; one login per account
        // would put the clinic out unless the row follows it.
        $this->assertSame($request->session()->getId(), User::firstWhere('email', self::EMAIL)->session_id);
    }

    public function test_leaving_the_portal_leaves_the_clinic_signed_in(): void
    {
        $request = $this->request();
        $this->signInToBoth($request);
        $id = $request->session()->getId();

        app(PortalAuthService::class)->logout($request);

        $this->assertFalse($this->signedIn($request, 'portal'));
        $this->assertNull($request->session()->get(PortalAuthService::SINCE));
        $this->assertTrue($this->signedIn($request, 'web'));
        $this->assertSame($id, $request->session()->getId(), 'the clinic row still names this session');
    }

    public function test_leaving_the_clinic_leaves_the_portal_signed_in(): void
    {
        $request = $this->request();
        $this->signInToBoth($request);

        app(AuthService::class)->logout($request);

        $this->assertFalse($this->signedIn($request, 'web'));
        $this->assertTrue($this->signedIn($request, 'portal'));
        $this->assertNotNull($request->session()->get(PortalAuthService::SINCE));
    }

    public function test_the_last_login_to_go_ends_the_session(): void
    {
        $request = $this->request();
        $this->assertNotNull(app(AuthService::class)->login($request, self::EMAIL, self::CLINIC_PASSWORD, false));
        $request->session()->put('something', 'kept');
        $token = $request->session()->token();

        SignOut::from($request, 'web');

        $this->assertFalse($request->session()->has('something'), 'nothing signed in: the whole session goes');
        $this->assertNotSame($token, $request->session()->token());
    }
}
