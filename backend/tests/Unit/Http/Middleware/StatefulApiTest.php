<?php

namespace Tests\Unit\Http\Middleware;

use App\Http\Middleware\StatefulApi;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Whose request this is, as App\Http\Middleware\StatefulApi answers it: the
 * app's own calls as Sanctum already read them, and — the reason the class
 * exists — a link the reader opened themselves, which arrives with our cookie
 * and no referrer at all.
 */
class StatefulApiTest extends TestCase
{
    public function test_the_apps_own_call_is_read_as_before(): void
    {
        $this->assertTrue(StatefulApi::fromFrontend($this->ask(referer: 'http://localhost/vetpal/portal')));
        $this->assertTrue(StatefulApi::fromFrontend($this->ask(origin: 'http://localhost')));
    }

    public function test_a_stranger_with_nothing_of_ours_is_not(): void
    {
        $this->assertFalse(StatefulApi::fromFrontend($this->ask()));
        $this->assertFalse(StatefulApi::fromFrontend($this->ask(referer: 'https://somewhere.example/')));
    }

    /** The new-tab case: no referrer, and the session cookie sitting in the request. */
    public function test_a_link_carrying_our_cookie_is_our_reader(): void
    {
        $this->assertTrue(StatefulApi::fromFrontend($this->ask(cookie: true)));
    }

    /**
     * And so is one whose referrer is somebody else's — a tap on an address
     * pasted into a message. The cookie is `SameSite=Lax`, so a browser only
     * sends it there on a navigation the reader made on purpose.
     */
    public function test_a_link_followed_from_elsewhere_with_our_cookie_too(): void
    {
        $this->assertTrue(StatefulApi::fromFrontend($this->ask(referer: 'https://mail.example/', cookie: true)));
    }

    /** Another browser's cookie by that name is still a session of ours to look for. */
    public function test_it_is_the_cookies_name_that_is_read_and_never_its_value(): void
    {
        $request = $this->ask();
        $request->cookies->set((string) config('session.cookie'), 'not-a-session-at-all');

        $this->assertTrue(StatefulApi::fromFrontend($request));
    }

    public function test_some_other_cookie_says_nothing(): void
    {
        $request = $this->ask();
        $request->cookies->set('XSRF-TOKEN', 'abc');

        $this->assertFalse(StatefulApi::fromFrontend($request));
    }

    private function ask(?string $referer = null, ?string $origin = null, bool $cookie = false): Request
    {
        $request = Request::create('/api/portal/files/7', 'GET', [], $cookie
            ? [(string) config('session.cookie') => 'a-session-id']
            : []);
        if ($referer !== null) {
            $request->headers->set('Referer', $referer);
        }
        if ($origin !== null) {
            $request->headers->set('Origin', $origin);
        }

        return $request;
    }
}
