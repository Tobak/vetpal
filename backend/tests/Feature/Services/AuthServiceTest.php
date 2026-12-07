<?php

namespace Tests\Feature\Services;

use App\Mail\PasswordResetLink;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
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

    /** A sign-up: a clinic of its own with the standard species, a password nobody knows, and nobody signed in. */
    public function test_register_makes_a_seeded_clinic_and_signs_nobody_in(): void
    {
        Mail::fake();
        $request = Request::create('/api/register', 'POST');

        app(AuthService::class)->register($request, 'New Person', 'new@example.com', 'New Clinic', 'Newbie');

        $user = User::where('email', 'new@example.com')->firstOrFail();
        $this->assertNull($user->clinic_id);
        $this->assertSame('New Clinic', $user->clinic_name);
        $this->assertSame('Newbie', $user->nickname);
        $this->assertGreaterThan(0, DB::table('species')->where('user_id', $user->id)->count());
        $this->assertFalse(Auth::guard('web')->check());
        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', 'new@example.com')->count());
        Mail::assertSent(PasswordResetLink::class, fn (PasswordResetLink $mail) => $mail->welcome);
    }
}
