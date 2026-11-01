<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Http\Controllers\Api\AccountingController;
use App\Services\AccountingService;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class AccountingControllerTest extends TestCase
{
    public function test_the_report_passes_the_dates_and_ignores_non_strings(): void
    {
        // Not a whole number on purpose: json_encode writes 60.0 as 60, so a
        // round figure would come back an int and say nothing about the payload.
        $report = ['from' => '2026-10-01', 'to' => '2026-10-31', 'income_eur' => 60.5];
        $service = Mockery::mock(AccountingService::class);
        $service->shouldReceive('report')->once()->with('2026-10-01', '2026-10-31')->andReturn($report);
        $service->shouldReceive('report')->once()->with('', '')->andReturn($report);
        $controller = new AccountingController;

        $response = $controller->report(
            Request::create('/api/accounting/report', 'GET', ['from' => '2026-10-01', 'to' => '2026-10-31']), $service);
        $this->assertSame($report, $response->getData(true));

        // ?from[]=x is not a date and not a crash either.
        $controller->report(Request::create('/api/accounting/report', 'GET', ['from' => ['x']]), $service);
    }

    public function test_the_debtors_report_takes_nothing(): void
    {
        $debtors = ['as_of' => '2026-10-31', 'ageing' => [30, 60, 90], 'debtors' => [], 'unassigned_eur' => 12.5];
        $service = Mockery::mock(AccountingService::class);
        $service->shouldReceive('debtors')->once()->withNoArgs()->andReturn($debtors);

        $this->assertSame($debtors, (new AccountingController)->debtors($service)->getData(true));
    }
}
