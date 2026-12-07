<?php

namespace Tests\Unit\Services;

use App\Models\User;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\PasswordResetService;
use App\Services\ReferenceDataService;
use App\Services\SubscriptionService;
use App\Support\AppUrl;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Mockery;
use Tests\TestCase;

class AuthServiceTest extends TestCase
{
    /** The standard species and breeds a new account gets: $times times. */
    private function referenceData(int $times = 0): ReferenceDataService
    {
        $referenceData = Mockery::mock(ReferenceDataService::class);
        $referenceData->shouldReceive('seedIfEmpty')->times($times)->andReturn(true);

        return $referenceData;
    }

    /**
     * The password links a new account and a known address are sent: none of
     * these paths sends one (register is the feature test's), so a mock that
     * expects nothing fails the test the moment one of them does.
     */
    private function resets(): PasswordResetService
    {
        return Mockery::mock(PasswordResetService::class);
    }

    private function userWithId(int $id): User
    {
        $user = new User;
        $user->id = $id;

        return $user;
    }

    private function requestWithSession(?User $user = null): Request
    {
        $request = Request::create('/api/login', 'POST');
        $request->setLaravelSession(new Store('test', new ArraySessionHandler(10)));
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    public function test_login_success_regenerates_the_session_and_returns_the_public_user(): void
    {
        $user = new User(['name' => 'A', 'email' => 'a@example.com']);
        $user->id = 5;
        Auth::shouldReceive('guard')->with('web')->andReturnSelf();
        Auth::shouldReceive('attempt')->once()->with(['email' => 'a@example.com', 'password' => 'pw'], true)->andReturn(true);
        $request = $this->requestWithSession($user);
        $before = $request->session()->getId();
        // The session this account is now on is written down [285]: the one
        // «one login per account» lets through, and the **new** id, since the
        // stamp is taken after the regeneration and not before it.
        $users = Mockery::mock(UserRepository::class);
        $users->shouldReceive('stampSession')->once()
            ->with(5, Mockery::on(fn (string $id) => $id !== $before));

        $result = (new AuthService($users, $this->referenceData(), app(SubscriptionService::class), $this->resets()))->login($request, 'a@example.com', 'pw', true);
        $this->assertSame(['id' => 5, 'name' => 'A', 'nickname' => null, 'email' => 'a@example.com', 'locale' => null, 'plan' => 'basic',
            'is_admin' => false, 'is_owner' => true, 'clinic' => 'A', 'quick_start' => true,
            // The practice's letterhead, empty until the owner fills it in —
            // its own name among it [330], which `clinic` above falls back to
            // the account's name for while it is empty.
            'practice' => ['clinic_name' => null, 'address' => null, 'town' => null,
                'postal_code' => null, 'phone' => null, 'vat_number' => null],
            'portal_url' => AppUrl::portal(),
            'ends_at' => null, 'ended' => false, 'keeps_until' => null], $result);
        $this->assertNotSame($before, $request->session()->getId(), 'new session ID after login');
    }

    public function test_login_failure_returns_null(): void
    {
        Auth::shouldReceive('guard')->with('web')->andReturnSelf();
        Auth::shouldReceive('attempt')->once()->andReturn(false);
        $this->assertNull((new AuthService(Mockery::mock(UserRepository::class), $this->referenceData(), app(SubscriptionService::class), $this->resets()))->login($this->requestWithSession(), 'a@example.com', 'bad', false));
    }

    public function test_logout_with_no_portal_login_beside_it_invalidates_the_session(): void
    {
        Auth::shouldReceive('guard')->with('web')->andReturnSelf();
        // Asked whether the portal is signed in too (App\Support\SignOut): a mock, so no.
        Auth::shouldReceive('guard')->with('portal')->andReturnSelf();
        Auth::shouldReceive('logout')->once();
        $request = $this->requestWithSession();
        $request->session()->put('secret', 'x');
        $token = $request->session()->token();

        (new AuthService(Mockery::mock(UserRepository::class), $this->referenceData(), app(SubscriptionService::class), $this->resets()))->logout($request);
        $this->assertNull($request->session()->get('secret'));
        $this->assertNotSame($token, $request->session()->token());
    }

    public function test_public_user_never_exposes_the_password(): void
    {
        $user = new User(['name' => 'A', 'nickname' => 'Nick', 'email' => 'a@example.com', 'password' => 'secret']);
        $user->id = 1;
        $this->assertSame(['id' => 1, 'name' => 'A',
            // What to call the reader [236]: this row's own, where name beside it
            // is the practice's as often as a person's and clinic below is the
            // practice's always.
            'nickname' => 'Nick', 'email' => 'a@example.com', 'locale' => null, 'plan' => 'basic',
            'is_admin' => false, 'is_owner' => true, 'clinic' => 'A', 'quick_start' => true,
            // What the practice is called, where it is and how it is reached:
            // the clinic's own row, and what a printed prescription has to carry.
            'practice' => ['clinic_name' => null, 'address' => null, 'town' => null,
                'postal_code' => null, 'phone' => null, 'vat_number' => null],
            'portal_url' => AppUrl::portal(),
            // Where the subscription stands: nothing at all for a clinic that is
            // not leaving (App\Services\SubscriptionService::state).
            'ends_at' => null, 'ended' => false, 'keeps_until' => null], (new AuthService(Mockery::mock(UserRepository::class), $this->referenceData(), app(SubscriptionService::class), $this->resets()))->publicUser($user));
    }

    /**
     * **What the practice is called** [330] rides on the payload the app
     * already reads, as `clinic`: the name the clinic has given itself, and
     * the name on the account where it has not. The stored value is beside the
     * letterhead it belongs to, because the box that sets it must show what is
     * there and not what is shown elsewhere.
     */
    public function test_the_clinic_is_named_by_what_the_practice_calls_itself(): void
    {
        $user = new User(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com',
            'clinic_name' => 'Κτηνιατρείο Λευκός']);
        $user->id = 1;
        $payload = (new AuthService(Mockery::mock(UserRepository::class), $this->referenceData(),
            app(SubscriptionService::class), $this->resets()))->publicUser($user);

        $this->assertSame('Κτηνιατρείο Λευκός', $payload['clinic']);
        $this->assertSame('Κτηνιατρείο Λευκός', $payload['practice']['clinic_name']);
        // The account's own name is untouched by it: it is who holds the
        // account, and it is what the chat signs a message with.
        $this->assertSame('Μαρία Παπαδοπούλου', $payload['name']);
    }

    public function test_ensure_admin_creates_once_and_returns_a_generated_password(): void
    {
        $users = Mockery::mock(UserRepository::class);
        $users->shouldReceive('existsByEmail')->with('admin@vetpal.local')->andReturn(false, true);
        $users->shouldReceive('create')->once()->withArgs(fn ($name, $email, $password) => $name === 'Administrator' && strlen($password) === 16)->andReturn($this->userWithId(1));
        $service = new AuthService($users, $this->referenceData(1), app(SubscriptionService::class), $this->resets()); // its own species and breeds, once

        $this->assertSame(16, strlen($service->ensureAdmin('admin@vetpal.local', null)));
        $this->assertNull($service->ensureAdmin('admin@vetpal.local', null), 'already exists: nothing created');
    }

    public function test_ensure_admin_with_a_given_password_returns_nothing(): void
    {
        $users = Mockery::mock(UserRepository::class);
        $users->shouldReceive('existsByEmail')->andReturn(false);
        $users->shouldReceive('create')->once()->with('Administrator', 'a@example.com', 'chosen-pass')->andReturn($this->userWithId(1));
        $this->assertNull((new AuthService($users, $this->referenceData(1), app(SubscriptionService::class), $this->resets()))->ensureAdmin('a@example.com', 'chosen-pass'));
    }
}
