<?php

namespace Tests\Feature\Services;

use App\Services\DashboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class DashboardServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_summary_of_the_real_database(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        foreach (range(1, 12) as $i) {
            $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => now()->addDays($i)->format('Y-m-d 09:00:00'), 'status' => 'scheduled']);
        }
        $service = app(DashboardService::class);

        $summary = $service->summary();
        $this->assertSame(['owners' => 1, 'species' => 8, 'breeds' => 46, 'patients' => 1, 'veterinarians' => 0, 'appointments' => 12, 'clinical_history' => 0, 'reminders' => 0, 'medications' => 0,
            'products' => 0, 'stock_batches' => 0, 'stock_usage' => 0], $summary['counts']);
        $this->assertSame(['low' => [], 'expiring' => []], $summary['stock']);
        $this->assertCount(10, $summary['upcoming']);
        $this->assertSame(now()->addDay()->format('Y-m-d 09:00'), $summary['upcoming'][0]['start_time']);

        // From a chosen date: only appointments on or after it.
        $fromDay5 = $service->summary(now()->addDays(5)->format('Y-m-d'));
        $this->assertCount(8, $fromDay5['upcoming']); // days 5..12
        $this->assertSame(now()->addDays(5)->format('Y-m-d 09:00'), $fromDay5['upcoming'][0]['start_time']);
    }
}
