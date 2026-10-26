<?php

namespace Tests\Unit\Http\Middleware;

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    public function test_adds_the_security_headers_to_any_response(): void
    {
        $response = (new SecurityHeaders)->handle(Request::create('/api/x'), fn () => new Response('{}'));

        $this->assertSame("default-src 'none'; frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
        $this->assertSame('same-origin', $response->headers->get('Referrer-Policy'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_immutable_files_keep_their_own_caching(): void
    {
        $response = (new SecurityHeaders)->handle(Request::create('/api/attachments/1/file'),
            fn () => new Response('%PDF', 200, ['Cache-Control' => 'private, max-age=31536000, immutable']));

        $this->assertTrue($response->headers->hasCacheControlDirective('immutable'));
        $this->assertFalse($response->headers->hasCacheControlDirective('no-store'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function test_keeps_the_response_itself(): void
    {
        $response = (new SecurityHeaders)->handle(Request::create('/'), fn () => new Response('body', 418, ['X-Own' => 'yes']));
        $this->assertSame(418, $response->getStatusCode());
        $this->assertSame('body', $response->getContent());
        $this->assertSame('yes', $response->headers->get('X-Own'));
    }
}
