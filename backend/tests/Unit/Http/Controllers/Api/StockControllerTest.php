<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Http\Controllers\Api\StockController;
use App\Services\StockService;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class StockControllerTest extends TestCase
{
    public function test_passes_the_dates_and_ignores_non_strings(): void
    {
        $register = ['from' => '2026-10-01', 'to' => '2026-10-31', 'entries' => [], 'products' => []];
        $service = Mockery::mock(StockService::class);
        $service->shouldReceive('register')->once()->with('2026-10-01', '2026-10-31')->andReturn($register);
        $service->shouldReceive('register')->once()->with('', '')->andReturn($register);
        $controller = new StockController;

        $response = $controller->register(Request::create('/api/stock/register', 'GET', ['from' => '2026-10-01', 'to' => '2026-10-31']), $service);
        $this->assertSame($register, $response->getData(true));
        $controller->register(Request::create('/api/stock/register', 'GET', ['from' => ['x']]), $service);
    }
}
