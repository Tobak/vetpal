<?php

namespace Tests\Feature\Http\Middleware;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** Every API response — success, error or unauthenticated — carries the headers. */
class SecurityHeadersTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_on_successful_responses(): void
    {
        $this->seedClinic();
        $this->api()->getJson('/api/meta')->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
    }

    public function test_on_error_and_unauthenticated_responses(): void
    {
        $this->getJson('/api/meta')->assertUnauthorized()->assertHeader('X-Frame-Options', 'DENY');
        $this->seedClinic();
        $this->api()->getJson('/api/records/owners/O404')->assertNotFound()->assertHeader('X-Content-Type-Options', 'nosniff');
    }
}
