<?php

namespace Tests\Unit\Providers;

use App\Services\RecordService;
use Tests\TestCase;

class AppServiceProviderTest extends TestCase
{
    public function test_record_service_is_shared_within_a_request_and_fresh_after(): void
    {
        $first = app(RecordService::class);
        $this->assertSame($first, app(RecordService::class), 'one instance per request');

        $this->app->forgetScopedInstances(); // what Laravel does between requests
        $this->assertNotSame($first, app(RecordService::class));
    }
}
