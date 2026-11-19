<?php

namespace Tests\Feature\Repositories;

use App\Repositories\ActivityRepository;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The activity log against a real database [342]: written into the clinic it
 * was done in, counted for the others, and never read across clinics.
 */
class ActivityRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private ActivityRepository $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->log = new ActivityRepository;
    }

    private function act(?int $person, string $at = '2026-11-19 10:00:00'): int
    {
        return $this->log->add(['person_id' => $person, 'person_name' => 'X', 'action' => 'created', 'created_at' => $at]);
    }

    public function test_written_read_and_counted_in_the_clinic(): void
    {
        $me = (int) $this->user->id;
        $nurse = (int) $this->subUser()->id;
        $first = $this->act($me);
        $this->act($nurse);
        $this->act(null);

        $this->assertSame(2, $this->log->unseenFor($me, null));
        $this->assertSame(1, $this->log->unseenFor($nurse, $first + 1));
        $this->assertCount(3, $this->log->between('2026-11-19 00:00:00', '2026-11-19 23:59:59', 500));
        $this->assertCount(2, $this->log->after($first, 100));

        // Another clinic sees none of it.
        $other = $this->otherClinic();
        Tenant::act((int) $other->id, function () {
            $this->assertNull($this->log->newestId());
            $this->assertSame([], $this->log->between('2026-11-19 00:00:00', '2026-11-19 23:59:59', 500));
        });
    }

    public function test_seeing_moves_forwards_only(): void
    {
        $me = (int) $this->user->id;
        $this->log->markSeen($me, 10);
        $this->log->markSeen($me, 4);

        $this->assertSame(10, (int) $this->user->fresh()->activity_seen_id);
    }
}
