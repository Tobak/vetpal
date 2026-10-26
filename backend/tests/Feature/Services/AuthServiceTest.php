<?php

namespace Tests\Feature\Services;

use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class AuthServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_ensure_admin_then_login_with_that_password(): void
    {
        $service = app(AuthService::class);
        $password = $service->ensureAdmin('admin@vetpal.local', null);
        $this->assertNotNull($password);
        $this->assertNull($service->ensureAdmin('admin@vetpal.local', null));
        $this->assertSame(1, User::count());

        $request = Request::create('/api/login', 'POST');
        $request->setLaravelSession(new Store('test', new ArraySessionHandler(10)));
        $request->setUserResolver(fn () => Auth::guard('web')->user());

        $this->assertNull($service->login($request, 'admin@vetpal.local', 'wrong', false));
        $this->assertSame('admin@vetpal.local', $service->login($request, 'admin@vetpal.local', $password, false)['email']);
        $this->assertTrue(Auth::guard('web')->check());

        $service->logout($request);
        $this->assertFalse(Auth::guard('web')->check());
    }
}
