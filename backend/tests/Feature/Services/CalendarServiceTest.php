<?php

namespace Tests\Feature\Services;

use App\Services\CalendarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class CalendarServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_week_includes_monday_morning_to_sunday_night_only(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        foreach (['2026-10-18 23:59:59', '2026-10-19 00:00:00', '2026-10-25 23:59:59', '2026-10-26 00:00:00'] as $t) {
            $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => $t, 'status' => 'scheduled']);
        }

        $week = app(CalendarService::class)->week('2026-10-22', null);
        $this->assertSame('2026-10-19', $week['monday']);
        $this->assertSame(['2026-10-19 00:00:00', '2026-10-25 23:59:59'], array_column($week['appointments'], 'start_time'));
        $this->assertSame('Λούνα', $week['appointments'][0]['patient']);
    }
}
