<?php

namespace Tests\Unit\Support;

use App\Support\ClearCachedFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Tests\TestCase;

/** Signing in or out drops what the browser kept of the last reader's files — once per browser. */
class ClearCachedFilesTest extends TestCase
{
    public function test_the_cache_and_nothing_else_is_cleared_and_the_response_is_kept(): void
    {
        $response = new JsonResponse(['user' => 1], 201);

        $this->assertSame($response, ClearCachedFiles::on(Request::create('/login', 'POST'), $response));
        $this->assertSame('"cache"', $response->headers->get('Clear-Site-Data'));
        $this->assertSame(201, $response->getStatusCode());
        $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === ClearCachedFiles::COOKIE);
        $this->assertNotNull($cookie);
        $this->assertSame('1', $cookie->getValue());
        $this->assertGreaterThan(now()->addYear()->getTimestamp(), $cookie->getExpiresTime());
    }

    public function test_a_browser_already_cleared_is_not_cleared_again(): void
    {
        $response = new JsonResponse(['user' => 1]);

        ClearCachedFiles::on(Request::create('/login', 'POST', cookies: [ClearCachedFiles::COOKIE => '1']), $response);

        $this->assertFalse($response->headers->has('Clear-Site-Data'));
        $this->assertSame([], $response->headers->getCookies());
    }
}
