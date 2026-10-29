<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Http\Controllers\Api\DashboardController;
use App\Services\DashboardService;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class DashboardControllerTest extends TestCase
{
    public function test_passes_the_chosen_date_and_returns_the_summary(): void
    {
        $summary = ['date' => '2026-11-02', 'counts' => ['owners' => 3], 'upcoming' => [['id' => 'A001']]];
        $service = Mockery::mock(DashboardService::class);
        $service->shouldReceive('summary')->once()->with('2026-11-02', null, null)->andReturn($summary);

        $response = (new DashboardController)(Request::create('/api/dashboard', 'GET', ['date' => '2026-11-02']), $service);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($summary, $response->getData(true));
    }

    public function test_missing_or_non_string_date_means_the_default(): void
    {
        $service = Mockery::mock(DashboardService::class);
        $service->shouldReceive('summary')->twice()->with('', null, null)->andReturn(['date' => 'x', 'counts' => [], 'upcoming' => []]);

        (new DashboardController)(Request::create('/api/dashboard'), $service);
        (new DashboardController)(Request::create('/api/dashboard', 'GET', ['date' => ['2026-11-02']]), $service);
    }

    public function test_passes_the_chosen_vet_on_and_a_non_string_one_means_every_vet(): void
    {
        $service = Mockery::mock(DashboardService::class);
        $service->shouldReceive('summary')->once()->with('', null, 'V001')->andReturn(['date' => 'x']);
        $service->shouldReceive('summary')->once()->with('', null, null)->andReturn(['date' => 'x']);

        (new DashboardController)(Request::create('/api/dashboard', 'GET', ['vet' => 'V001']), $service);
        (new DashboardController)(Request::create('/api/dashboard', 'GET', ['vet' => ['V001']]), $service);
    }
}
