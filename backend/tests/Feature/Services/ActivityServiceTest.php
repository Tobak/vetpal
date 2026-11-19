<?php

namespace Tests\Feature\Services;

use App\Services\ActivityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The activity log's reading against a real database [342]: a record that is
 * still there is linked, one that is gone is words.
 */
class ActivityServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_what_is_still_there_is_said_to_be(): void
    {
        $this->seedClinic();
        $this->travelTo(now()->startOfDay()->addHours(10));
        $service = app(ActivityService::class);
        $pet = $this->makePatient(['name' => 'Λούνα']);

        $service->record($this->user, false, 'photo_set', 'patients', $pet->patient_id);
        $service->record($this->user, false, 'deleted', 'patients', 'P999', 'Ρεξ');

        $entries = $service->day($this->user)['entries'];
        $this->assertSame([['Ρεξ', false], ['Λούνα', true]],
            array_map(fn (array $e) => [$e['subject_name'], $e['there']], $entries));
        $this->assertSame([true, true], array_column($entries, 'mine'));
    }
}
