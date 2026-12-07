<?php

namespace Tests\Unit\Support;

use App\Support\SignOut;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/** Which of a browser's logins a sign-out ends, without a database. */
class SignOutTest extends TestCase
{
    private function request(): Request
    {
        $request = Request::create('/api/logout', 'POST');
        $request->setLaravelSession(app('session.store'));

        return $request;
    }

    /** The session key a guard keeps its login under. */
    private function key(string $guard): string
    {
        $named = Auth::guard($guard);
        $this->assertInstanceOf(SessionGuard::class, $named);

        return $named->getName();
    }

    public function test_another_guards_login_is_seen_and_this_ones_is_not(): void
    {
        $request = $this->request();
        $request->session()->put($this->key('portal'), 5);

        $this->assertTrue(SignOut::otherSignedIn($request, 'web'));
        $this->assertFalse(SignOut::otherSignedIn($request, 'portal'), 'its own login is not another');
    }

    public function test_a_session_holding_nothing_else_is_ended(): void
    {
        $request = $this->request();
        $request->session()->put('kept', 'yes');

        SignOut::from($request, 'portal');

        $this->assertFalse($request->session()->has('kept'));
    }

    public function test_a_session_still_holding_the_other_login_goes_on_with_a_new_token(): void
    {
        $request = $this->request();
        $request->session()->put($this->key('web'), 7);
        $id = $request->session()->getId();
        $token = $request->session()->token();

        SignOut::from($request, 'portal');

        $this->assertTrue($request->session()->has($this->key('web')));
        $this->assertSame($id, $request->session()->getId());
        $this->assertNotSame($token, $request->session()->token());
    }

    public function test_a_request_with_no_session_is_only_signed_out(): void
    {
        $request = Request::create('/api/logout', 'POST');

        SignOut::from($request, 'web');

        $this->assertFalse(SignOut::otherSignedIn($request, 'web'));
    }
}
