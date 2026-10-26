<?php

namespace Tests\Feature\Repositories;

use App\Repositories\NotificationRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class NotificationRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_replaces_a_reminders_rows_and_lists_them_by_date(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $r1 = $this->create('reminders', ['patient_id' => $patient->patient_id, 'title' => 'Β', 'start_date' => '2026-01-01']);
        $r2 = $this->create('reminders', ['patient_id' => $patient->patient_id, 'title' => 'Α', 'start_date' => '2026-01-01']);
        $repo = new NotificationRepository;

        $repo->replaceForReminder($r1->reminder_id, $patient->patient_id, ['2026-01-05', '2026-01-01']);
        $repo->replaceForReminder($r2->reminder_id, $patient->patient_id, ['2026-01-03']);
        $repo->replaceForReminder($r1->reminder_id, $patient->patient_id, ['2026-01-02', '2026-01-09']); // replaces, doesn't add
        $this->assertSame(['2026-01-02', '2026-01-09'], $repo->datesFor($r1->reminder_id));

        $due = $repo->dueBetween('2026-01-01', '2026-01-08');
        $this->assertSame([['2026-01-02', 'Β'], ['2026-01-03', 'Α']], array_map(fn ($n) => [$n->due_date, $n->title], $due));
        $this->assertSame(['Λούνα', 'Μαρία Παπαδοπούλου'], [$due[0]->patient, $due[0]->owner]);
        $this->assertSame([[1, 2], [1, 1]], array_map(fn ($n) => [(int) $n->number, (int) $n->total], $due));
        $this->assertSame([[2, 2]], array_map(fn ($n) => [(int) $n->number, (int) $n->total], $repo->dueBetween('2026-01-09', '2026-01-09')));
        $this->assertSame(3, DB::table('notifications')->count());
    }
}
