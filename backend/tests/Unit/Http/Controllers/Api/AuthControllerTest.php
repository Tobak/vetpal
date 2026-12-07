<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Http\Controllers\Api\AuthController;
use App\Models\User;
use App\Services\AuthService;
use App\Services\ImpersonationService;
use App\Services\ScanRelayService;
use App\Services\SettingService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Mockery;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/** The controller only validates input and delegates to AuthService. */
class AuthControllerTest extends TestCase
{
    private function request(array $data): Request
    {
        return Request::create('/api/login', 'POST', $data);
    }

    /** Impersonation isn't being tested here: a stub that reports no admin behind the session. */
    private function impersonation(): ImpersonationService
    {
        $mock = Mockery::mock(ImpersonationService::class);
        $mock->shouldReceive('impersonatorFor')->andReturn(null);

        return $mock;
    }

    public function test_login_returns_the_user_from_the_service(): void
    {
        $auth = Mockery::mock(AuthService::class);
        $auth->shouldReceive('login')->once()
            ->withArgs(fn ($req, $email, $password, $remember) => $email === 'a@example.com' && $password === 'pw' && $remember === true)
            ->andReturn(['id' => 1, 'name' => 'A', 'email' => 'a@example.com']);

        $response = (new AuthController($auth, $this->impersonation()))->login($this->request(['email' => 'a@example.com', 'password' => 'pw', 'remember' => '1']));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['user' => ['id' => 1, 'name' => 'A', 'email' => 'a@example.com']], $response->getData(true));
    }

    public function test_wrong_credentials_are_422(): void
    {
        app()->setLocale('en');
        $auth = Mockery::mock(AuthService::class);
        $auth->shouldReceive('login')->once()->andReturn(null);

        $response = (new AuthController($auth, $this->impersonation()))->login($this->request(['email' => 'a@example.com', 'password' => 'bad']));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('These credentials do not match our records.', $response->getData(true)['message']);
    }

    public function test_invalid_input_never_reaches_the_service(): void
    {
        $auth = Mockery::mock(AuthService::class);
        $auth->shouldNotReceive('login');
        $this->expectException(ValidationException::class);
        (new AuthController($auth, $this->impersonation()))->login($this->request(['email' => 'not-an-email', 'password' => ['array']]));
    }

    public function test_sign_up_closed_is_a_404_that_never_reaches_the_service(): void
    {
        $auth = Mockery::mock(AuthService::class);
        $auth->shouldNotReceive('register');
        $settings = Mockery::mock(SettingService::class);
        $settings->shouldReceive('registration')->once()->andReturn(false);
        $this->expectException(NotFoundHttpException::class);
        (new AuthController($auth, $this->impersonation()))->register($this->request(['name' => 'N', 'email' => 'n@example.com']), $settings);
    }

    public function test_logout_delegates_and_returns_no_content(): void
    {
        $auth = Mockery::mock(AuthService::class);
        $auth->shouldReceive('logout')->once();
        // Nobody signed in on the request, so no scanner pairing [455] is looked for.
        $relay = Mockery::mock(ScanRelayService::class);
        $relay->shouldNotReceive('closeSession');
        $this->assertSame(204, (new AuthController($auth, $this->impersonation()))->logout($this->request([]), $relay)->getStatusCode());
    }

    public function test_user_returns_the_public_view_of_the_signed_in_user(): void
    {
        $user = new User(['name' => 'A', 'email' => 'a@example.com']);
        $request = $this->request([]);
        $request->setUserResolver(fn () => $user);
        $auth = Mockery::mock(AuthService::class);
        $auth->shouldReceive('publicUser')->once()->with($user)->andReturn(['id' => 7, 'name' => 'A', 'email' => 'a@example.com']);

        $this->assertSame(['user' => ['id' => 7, 'name' => 'A', 'email' => 'a@example.com']], (new AuthController($auth, $this->impersonation()))->user($request)->getData(true));
    }
}
