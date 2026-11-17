<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Http\Controllers\Api\CalendarController;
use App\Services\CalendarService;
use App\Services\NotifyService;
use App\Services\RecordService;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class CalendarControllerTest extends TestCase
{
    public function test_passes_week_vet_and_room_to_the_service(): void
    {
        $service = Mockery::mock(CalendarService::class);
        $service->shouldReceive('week')->once()->with('2026-10-21', 'V001', 'W001')
            ->andReturn(['monday' => '2026-10-19', 'date' => '2026-10-21', 'appointments' => []]);

        $response = (new CalendarController)(Request::create('/api/calendar', 'GET',
            ['week' => '2026-10-21', 'vet' => 'V001', 'room' => 'W001']), $service);
        $this->assertSame('2026-10-19', $response->getData(true)['monday']);
    }

    public function test_missing_or_non_string_parameters_become_defaults(): void
    {
        $service = Mockery::mock(CalendarService::class);
        $service->shouldReceive('week')->twice()->with('', null, null)->andReturn(['monday' => 'x', 'date' => 'x', 'appointments' => []]);

        (new CalendarController)(Request::create('/api/calendar'), $service);
        (new CalendarController)(Request::create('/api/calendar', 'GET',
            ['week' => ['2026-10-21'], 'vet' => ['V1'], 'room' => ['W1']]), $service);
    }

    /** A move that lands in a room already taken at that hour says so, without having refused it. */
    public function test_a_move_carries_the_warnings_of_the_appointment_it_saved(): void
    {
        $moved = ['appointment_id' => 'A001', 'start_time' => '2026-11-02 11:00:00', 'end_time' => null];
        $calendar = Mockery::mock(CalendarService::class);
        $calendar->shouldReceive('move')->once()->with('A001', '2026-11-02 11:00', null)->andReturn($moved);
        $records = Mockery::mock(RecordService::class);
        $records->shouldReceive('warnings')->once()->with('appointments', $moved)->andReturn(['taken']);
        $notify = Mockery::mock(NotifyService::class);
        $notify->shouldReceive('state')->once()->with('appointments', 'A001')->andReturn(null);

        $response = (new CalendarController)->move(
            Request::create('/api/calendar/appointments/A001', 'PATCH', ['start_time' => '2026-11-02 11:00']),
            $calendar, $records, $notify, 'A001');

        $this->assertSame(['taken'], $response->getData(true)['warnings']);
        $this->assertNull($response->getData(true)['notify']);
    }

    /**
     * And what may be sent about it now that it has moved, read **after** the
     * move so that it is of the hour it has landed at: the calendar's buttons
     * are drawn from it without the week being read over again.
     */
    public function test_a_move_carries_what_may_be_sent_about_it_now(): void
    {
        $state = ['about' => 'appointment', 'id' => 'A001', 'can_sms' => true, 'sms_sent_at' => null];
        $calendar = Mockery::mock(CalendarService::class);
        $calendar->shouldReceive('move')->once()->andReturn(['appointment_id' => 'A001', 'start_time' => '2026-11-02 11:00:00', 'end_time' => null]);
        $records = Mockery::mock(RecordService::class);
        $records->shouldReceive('warnings')->once()->andReturn([]);
        $notify = Mockery::mock(NotifyService::class);
        $notify->shouldReceive('state')->once()->with('appointments', 'A001')->andReturn($state);

        $response = (new CalendarController)->move(
            Request::create('/api/calendar/appointments/A001', 'PATCH', ['start_time' => '2026-11-02 11:00']),
            $calendar, $records, $notify, 'A001');

        $this->assertSame($state, $response->getData(true)['notify']);
    }
}
