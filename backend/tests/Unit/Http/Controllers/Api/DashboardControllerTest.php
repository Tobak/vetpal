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
        $service->shouldReceive('summary')->once()->with('2026-11-02', null)->andReturn($summary);

        $response = (new DashboardController)(Request::create('/api/dashboard', 'GET', ['date' => '2026-11-02']), $service);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($summary, $response->getData(true));
    }

    public function test_missing_or_non_string_date_means_the_default(): void
    {
        $service = Mockery::mock(DashboardService::class);
        $service->shouldReceive('summary')->twice()->with('', null)->andReturn(['date' => 'x', 'counts' => [], 'upcoming' => []]);

        (new DashboardController)(Request::create('/api/dashboard'), $service);
        (new DashboardController)(Request::create('/api/dashboard', 'GET', ['date' => ['2026-11-02']]), $service);
    }
}
