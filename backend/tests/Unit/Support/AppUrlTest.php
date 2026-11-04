<?php

namespace Tests\Unit\Support;

use App\Support\AppUrl;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Where the app's own pages are, for a link read outside it. One checkout
 * serves two addresses, so it is the request that says which — everything in
 * front of the "/backend/public" the app calls the API below.
 */
class AppUrlTest extends TestCase
{
    public function test_the_base_comes_from_the_request_the_app_made(): void
    {
        $this->asking('https://tobak.gr/vetpal/backend/public/api/records/owners');
        $this->assertSame('https://tobak.gr/vetpal/', AppUrl::base());
    }

    /** The same code at the domain root, where the app's base href is "/". */
    public function test_the_same_rule_serves_the_app_at_the_root(): void
    {
        $this->asking('https://vetpal.net/backend/public/api/records/owners');
        $this->assertSame('https://vetpal.net/', AppUrl::base());
    }

    /** Nothing to go by (a command, a queue): APP_URL points at the API and is read the same way. */
    public function test_without_a_request_the_configured_url_is_read_the_same_way(): void
    {
        $this->asking('http://localhost/up');
        config(['app.url' => 'https://tobak.gr/vetpal/backend/public']);
        $this->assertSame('https://tobak.gr/vetpal/', AppUrl::base());
    }

    /** Not even that: the host it knows of, and the base path the app is built with. */
    public function test_the_last_resort_is_the_host_and_the_app_base(): void
    {
        $this->asking('http://localhost/up');
        config(['app.url' => 'http://127.0.0.1:8000', 'app.base' => '/vetpal/']);
        $this->assertSame('http://127.0.0.1:8000/vetpal/', AppUrl::base());

        config(['app.base' => '/']);
        $this->assertSame('http://127.0.0.1:8000/', AppUrl::base());
    }

    public function test_a_page_hangs_off_that_base_with_one_slash(): void
    {
        $this->asking('https://vetpal.net/backend/public/api/meta');
        $this->assertSame('https://vetpal.net/confirm-email/abc', AppUrl::page('confirm-email/abc'));
        $this->assertSame('https://vetpal.net/confirm-email/abc', AppUrl::page('/confirm-email/abc'));
    }

    /**
     * The owners' portal is read by nobody in the clinic, so the request can't
     * say where it is: PORTAL_URL does, and a trailing slash on it is nobody's
     * business but ours.
     */
    public function test_the_portal_is_where_the_configured_url_says(): void
    {
        $this->asking('http://localhost/vetpal/backend/public/api/records/owners');
        config(['app.portal_url' => 'https://vetpal.net/portal']);
        $this->assertSame('https://vetpal.net/portal', AppUrl::portal());
        $this->assertSame('https://vetpal.net/portal/password/abc', AppUrl::portal('password/abc'));

        config(['app.portal_url' => 'https://vetpal.net/portal/']);
        $this->assertSame('https://vetpal.net/portal/password/abc', AppUrl::portal('/password/abc'));
    }

    /** Nothing set: the portal below the app's own base, worked out as every other page is. */
    public function test_without_one_the_portal_is_a_page_of_the_app_like_any_other(): void
    {
        $this->asking('http://localhost/vetpal/backend/public/api/records/owners');
        config(['app.portal_url' => '']);
        $this->assertSame('http://localhost/vetpal/portal', AppUrl::portal());
        $this->assertSame('http://localhost/vetpal/portal/password/abc', AppUrl::portal('password/abc'));
    }

    /** The request being answered, as Apache hands it over. */
    private function asking(string $url): void
    {
        $this->app->instance('request', Request::create($url));
    }
}
