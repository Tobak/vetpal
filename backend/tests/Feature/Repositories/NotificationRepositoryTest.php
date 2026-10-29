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
        $vet = $this->create('veterinarians', ['name' => 'Δρ. Νίκος Ιωάννου', 'status' => 'active']);
        $r1 = $this->create('reminders', ['patient_id' => $patient->patient_id, 'title' => 'Β', 'start_date' => '2026-01-01',
            'veterinarian_id' => $vet->veterinarian_id]);
        $r2 = $this->create('reminders', ['patient_id' => $patient->patient_id, 'title' => 'Α', 'start_date' => '2026-01-01']);
        $repo = new NotificationRepository;

        $repo->replaceForReminder($r1->reminder_id, $patient->patient_id, ['2026-01-05', '2026-01-01']);
        $repo->replaceForReminder($r2->reminder_id, $patient->patient_id, ['2026-01-03']);
        $repo->replaceForReminder($r1->reminder_id, $patient->patient_id, ['2026-01-02', '2026-01-09']); // replaces, doesn't add
        $this->assertSame(['2026-01-02', '2026-01-09'], $repo->datesFor($r1->reminder_id));

        $due = $repo->dueBetween('2026-01-01', '2026-01-08');
        $this->assertSame([['2026-01-02', 'Β'], ['2026-01-03', 'Α']], array_map(fn ($n) => [$n->due_date, $n->title], $due));
        $this->assertSame(['Λούνα', 'Μαρία Παπαδοπούλου'], [$due[0]->patient, $due[0]->owner]);
        // The vet by name, and nothing where the reminder names none: the left join keeps the row.
        $this->assertSame(['Δρ. Νίκος Ιωάννου', null], [$due[0]->vet, $due[1]->vet]);
        $this->assertSame([[1, 2], [1, 1]], array_map(fn ($n) => [(int) $n->number, (int) $n->total], $due));
        $this->assertSame([[2, 2]], array_map(fn ($n) => [(int) $n->number, (int) $n->total], $repo->dueBetween('2026-01-09', '2026-01-09')));
        $this->assertSame(3, DB::table('notifications')->count());
    }

    /**
     * The occurrences are thrown away and made again on every save of the
     * reminder, and what the owner was told is carried over by date *and* by
     * pet: the stamps are their owner's, so a reminder pointed at another pet
     * is a message to someone else, who has heard nothing about it.
     */
    public function test_what_the_owner_was_told_is_carried_over_by_date_and_pet(): void
    {
        $this->seedClinic();
        $luna = $this->makePatient();
        $max = $this->makePatient(['name' => 'Μαξ']); // another pet, and another owner
        $reminder = $this->create('reminders', ['patient_id' => $luna->patient_id, 'title' => 'Εμβόλιο', 'start_date' => '2026-01-01']);
        $repo = new NotificationRepository;
        $told = fn () => DB::table('notifications')->orderBy('due_date')->pluck('sms_sent_at', 'due_date')->all();

        $repo->replaceForReminder($reminder->reminder_id, $luna->patient_id, ['2026-01-02', '2026-01-09']);
        DB::table('notifications')->where('due_date', '2026-01-02')->update(['sms_sent_at' => '2026-01-01 09:00:00']);

        // Saved again for the same pet: the date that stays was still sent for.
        $repo->replaceForReminder($reminder->reminder_id, $luna->patient_id, ['2026-01-02', '2026-02-02']);
        $this->assertSame(['2026-01-02' => '2026-01-01 09:00:00', '2026-02-02' => null], $told());

        // Pointed at the other pet: the same dates, and nobody has been told.
        $repo->replaceForReminder($reminder->reminder_id, $max->patient_id, ['2026-01-02', '2026-02-02']);
        $this->assertSame(['2026-01-02' => null, '2026-02-02' => null], $told());
    }
}
