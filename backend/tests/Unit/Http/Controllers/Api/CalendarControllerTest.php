<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Http\Controllers\Api\CalendarController;
use App\Services\CalendarService;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class CalendarControllerTest extends TestCase
{
    public function test_passes_week_and_vet_to_the_service(): void
    {
        $service = Mockery::mock(CalendarService::class);
        $service->shouldReceive('week')->once()->with('2026-10-21', 'V001')->andReturn(['monday' => '2026-10-19', 'date' => '2026-10-21', 'appointments' => []]);

        $response = (new CalendarController)(Request::create('/api/calendar', 'GET', ['week' => '2026-10-21', 'vet' => 'V001']), $service);
        $this->assertSame('2026-10-19', $response->getData(true)['monday']);
    }

    public function test_missing_or_non_string_parameters_become_defaults(): void
    {
        $service = Mockery::mock(CalendarService::class);
        $service->shouldReceive('week')->twice()->with('', null)->andReturn(['monday' => 'x', 'date' => 'x', 'appointments' => []]);

        (new CalendarController)(Request::create('/api/calendar'), $service);
        (new CalendarController)(Request::create('/api/calendar', 'GET', ['week' => ['2026-10-21'], 'vet' => ['V1']]), $service);
    }
}
