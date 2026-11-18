<?php

namespace Tests\Unit\Services;

use App\Models\User;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\ReferenceDataService;
use App\Services\SubscriptionService;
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

        $result = (new AuthService($users, $this->referenceData(), app(SubscriptionService::class)))->login($request, 'a@example.com', 'pw', true);
        $this->assertSame(['id' => 5, 'name' => 'A', 'nickname' => null, 'email' => 'a@example.com', 'locale' => null, 'plan' => 'basic',
            'is_admin' => false, 'is_owner' => true, 'clinic' => 'A',
            // The practice's letterhead, empty until the owner fills it in.
            'practice' => ['address' => null, 'town' => null, 'postal_code' => null, 'phone' => null, 'vat_number' => null],
            'ends_at' => null, 'ended' => false, 'keeps_until' => null], $result);
        $this->assertNotSame($before, $request->session()->getId(), 'new session ID after login');
    }

    public function test_login_failure_returns_null(): void
    {
        Auth::shouldReceive('guard')->with('web')->andReturnSelf();
        Auth::shouldReceive('attempt')->once()->andReturn(false);
        $this->assertNull((new AuthService(Mockery::mock(UserRepository::class), $this->referenceData(), app(SubscriptionService::class)))->login($this->requestWithSession(), 'a@example.com', 'bad', false));
    }

    public function test_logout_invalidates_the_session(): void
    {
        Auth::shouldReceive('guard')->with('web')->andReturnSelf();
        Auth::shouldReceive('logout')->once();
        $request = $this->requestWithSession();
        $request->session()->put('secret', 'x');
        $token = $request->session()->token();

        (new AuthService(Mockery::mock(UserRepository::class), $this->referenceData(), app(SubscriptionService::class)))->logout($request);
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
            'is_admin' => false, 'is_owner' => true, 'clinic' => 'A',
            // Where the practice is and how it is reached: the clinic's own row,
            // and what a printed prescription has to carry.
            'practice' => ['address' => null, 'town' => null, 'postal_code' => null, 'phone' => null, 'vat_number' => null],
            // Where the subscription stands: nothing at all for a clinic that is
            // not leaving (App\Services\SubscriptionService::state).
            'ends_at' => null, 'ended' => false, 'keeps_until' => null], (new AuthService(Mockery::mock(UserRepository::class), $this->referenceData(), app(SubscriptionService::class)))->publicUser($user));
    }

    public function test_ensure_admin_creates_once_and_returns_a_generated_password(): void
    {
        $users = Mockery::mock(UserRepository::class);
        $users->shouldReceive('existsByEmail')->with('admin@vetpal.local')->andReturn(false, true);
        $users->shouldReceive('create')->once()->withArgs(fn ($name, $email, $password) => $name === 'Administrator' && strlen($password) === 16)->andReturn($this->userWithId(1));
        $service = new AuthService($users, $this->referenceData(1), app(SubscriptionService::class)); // its own species and breeds, once

        $this->assertSame(16, strlen($service->ensureAdmin('admin@vetpal.local', null)));
        $this->assertNull($service->ensureAdmin('admin@vetpal.local', null), 'already exists: nothing created');
    }

    public function test_ensure_admin_with_a_given_password_returns_nothing(): void
    {
        $users = Mockery::mock(UserRepository::class);
        $users->shouldReceive('existsByEmail')->andReturn(false);
        $users->shouldReceive('create')->once()->with('Administrator', 'a@example.com', 'chosen-pass')->andReturn($this->userWithId(1));
        $this->assertNull((new AuthService($users, $this->referenceData(1), app(SubscriptionService::class)))->ensureAdmin('a@example.com', 'chosen-pass'));
    }
}
