<?php

namespace Tests\Unit\Http\Middleware;

use App\Exceptions\RecordException;
use App\Http\Middleware\EnsurePortalSession;
use App\Models\PortalUser;
use App\Services\PortalAuthService;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * A portal session older than the account's password is turned away — which
 * is how changing or resetting a password signs the other devices out, there
 * being no sessions row to delete for a guard that is not the default one.
 */
class EnsurePortalSessionTest extends TestCase
{
    private EnsurePortalSession $middleware;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->middleware = new EnsurePortalSession;
    }

    private function request(?string $since): Request
    {
        $request = Request::create('/api/portal/pets');
        $session = new Store('portal-test', new ArraySessionHandler(60));
        if ($since !== null) {
            $session->put(PortalAuthService::SINCE, $since);
        }
        $request->setLaravelSession($session);

        return $request;
    }

    private function signIn(?string $passwordSetAt): PortalUser
    {
        $user = new PortalUser(['name' => 'Μαρία', 'email' => 'maria@example.com', 'password_set_at' => $passwordSetAt]);
        Auth::guard('portal')->setUser($user);

        return $user;
    }

    private function through(Request $request): string
    {
        return (string) $this->middleware->handle($request, fn () => response('on we go'))->getContent();
    }

    public function test_a_session_begun_after_the_password_was_set_goes_on(): void
    {
        $this->signIn('2026-11-03 10:00:00');

        $this->assertSame('on we go', $this->through($this->request('2026-11-03 10:00:01')));
    }

    /** The session that set the password is stamped in the same second as it. */
    public function test_the_same_second_is_the_session_that_set_it(): void
    {
        $this->signIn('2026-11-03 10:00:00');

        $this->assertSame('on we go', $this->through($this->request('2026-11-03 10:00:00')));
    }

    public function test_an_older_session_is_turned_away(): void
    {
        $this->signIn('2026-11-03 10:00:00');

        $this->expectException(RecordException::class);
        $this->expectExceptionMessage('Your password was changed. Please sign in again.');
        $this->through($this->request('2026-11-03 09:59:59'));
    }

    public function test_a_session_we_never_stamped_is_turned_away(): void
    {
        $this->signIn('2026-11-03 10:00:00');

        try {
            $this->through($this->request(null));
            $this->fail('a session with no moment of its own was let through');
        } catch (RecordException $e) {
            $this->assertSame(401, $e->status);
        }
    }

    public function test_an_account_with_no_password_moment_has_nothing_to_be_older_than(): void
    {
        $this->signIn(null);

        $this->assertSame('on we go', $this->through($this->request('2026-11-03 09:00:00')));
    }

    /** Nobody signed in: auth:portal has already said so, and this adds nothing. */
    public function test_it_says_nothing_about_a_request_with_no_owner_on_it(): void
    {
        $this->assertSame('on we go', $this->through($this->request(null)));
    }
}
