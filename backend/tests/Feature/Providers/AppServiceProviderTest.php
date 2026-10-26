<?php

namespace Tests\Feature\Providers;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** Over HTTP: dropdown labels are cached per request, so each request sees fresh data. */
class AppServiceProviderTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_each_request_sees_new_records_in_dropdowns(): void
    {
        $this->seedClinic();
        $this->create('owners', ['name' => 'Πρώτος']);
        $this->api()->getJson('/api/records/owners/options')->assertJsonCount(1, 'data');

        $this->create('owners', ['name' => 'Δεύτερος']);
        // Under Apache every request is a new PHP process; in a test, requests share one app
        // instance, so start a new lifecycle the way Laravel does between requests and jobs.
        $this->app->forgetScopedInstances();
        $this->api()->getJson('/api/records/owners/options')->assertJsonCount(2, 'data');
    }

    public function test_the_app_boots_with_a_safe_registry(): void
    {
        // AppServiceProvider::boot() runs Registry::checkIdentifiers(); any request proves it passed.
        $this->get('/up')->assertOk();
    }
}
