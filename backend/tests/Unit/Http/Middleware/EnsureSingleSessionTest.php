<?php

namespace Tests\Unit\Http\Middleware;

use App\Http\Middleware\EnsureSingleSession;
use App\Models\User;
use App\Services\SettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * **One login per account** [285]: while the site is set to it, the session
 * the row was stamped with is the one that works and every other one is told
 * why. The 401 carries a `reason`, which is the whole point of keeping the
 * older session until it asks for something — a session deleted at the other
 * device's sign-in leaves this browser anonymous, and an anonymous request can
 * be told nothing but «sign in».
 */
class EnsureSingleSessionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
    }

    /** Session ids are 40 alphanumeric characters, and Laravel's Store replaces anything else with one of its own. */
    private const ONE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const TWO = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private function middleware(bool $on): EnsureSingleSession
    {
        /** @var MockInterface&SettingService $settings */
        $settings = Mockery::mock(SettingService::class);
        $settings->shouldReceive('singleSession')->andReturn($on);

        return new EnsureSingleSession($settings);
    }

    /** A request carrying a session of that id, with whoever is signed in on it. */
    private function request(string $sessionId, ?User $user, bool $impersonating = false): Request
    {
        $request = Request::create('/api/user');
        $session = new Store('vetpal-test', new ArraySessionHandler(60), $sessionId);
        if ($impersonating) {
            $session->put('impersonator_id', 7);
        }
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function through(EnsureSingleSession $middleware, Request $request): mixed
    {
        return $middleware->handle($request, fn () => response('on we go'));
    }

    private function user(?string $stamp, bool $admin = false): User
    {
        $user = new User(['name' => 'Κλινική', 'email' => 'vet@example.com']);
        $user->forceFill(['session_id' => $stamp, 'is_admin' => $admin]);

        return $user;
    }

    public function test_the_session_the_row_was_stamped_with_goes_on(): void
    {
        $request = $this->request(self::TWO, $this->user(self::TWO));

        $this->assertSame('on we go', (string) $this->through($this->middleware(true), $request)->getContent());
    }

    public function test_an_older_session_is_told_why_and_signed_out(): void
    {
        $request = $this->request(self::ONE, $this->user(self::TWO));

        $response = $this->through($this->middleware(true), $request);
        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(401, $response->getStatusCode());
        $body = (array) $response->getData(true);
        $this->assertSame('elsewhere', $body['reason']);
        $this->assertSame('Your account was signed in on another device, so this session was ended.', $body['message']);
        // The session it answered is gone with it: nothing is left to ask again.
        $this->assertNotSame(self::ONE, $request->session()->getId());
    }

    /** Switched off, the stamp is only bookkeeping and nobody is put out by it. */
    public function test_the_site_may_allow_several_devices(): void
    {
        $request = $this->request(self::ONE, $this->user(self::TWO));

        $this->assertSame('on we go', (string) $this->through($this->middleware(false), $request)->getContent());
    }

    /** A session from before the feature, or before this account last signed in. */
    public function test_a_row_with_no_stamp_has_nothing_to_compare(): void
    {
        $request = $this->request(self::ONE, $this->user(null));

        $this->assertSame('on we go', (string) $this->through($this->middleware(true), $request)->getContent());
    }

    /**
     * Whoever can switch this on must not be able to lock themselves out of the
     * panel with it — the reason maintenance lets an administrator through too.
     */
    public function test_an_administrator_is_outside_it(): void
    {
        $request = $this->request(self::ONE, $this->user(self::TWO, admin: true));

        $this->assertSame('on we go', (string) $this->through($this->middleware(true), $request)->getContent());
    }

    /** «Log in as»: an administrator looking at an account, which stamps nothing. */
    public function test_an_impersonation_is_not_a_second_login(): void
    {
        $request = $this->request(self::ONE, $this->user(self::TWO), impersonating: true);

        $this->assertSame('on we go', (string) $this->through($this->middleware(true), $request)->getContent());
    }

    /** Nobody signed in: auth has already said so and this adds nothing. */
    public function test_it_says_nothing_about_a_request_with_nobody_on_it(): void
    {
        $request = $this->request(self::ONE, null);

        $this->assertSame('on we go', (string) $this->through($this->middleware(true), $request)->getContent());
    }
}
