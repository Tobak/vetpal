<?php

namespace Tests\Unit\Repositories;

use App\Repositories\NotifyRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

class NotifyRepositoryTest extends TestCase
{
    use CapturesQueries;

    /**
     * A day's worth of one kind: the clinic's own rows, with the owner joined
     * for the rules that decide whether anything can go out at all.
     */
    public function test_due_reads_one_kind_with_its_owner_and_binds_the_range(): void
    {
        $q = $this->captureQueries(fn () => (new NotifyRepository)->due('appointment', '2026-10-21 00:00:00', '2026-10-21 23:59:59'));
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('from `appointments` as `r`', $sql);
        // Joined on the code and the user: codes repeat between clinics.
        $this->assertStringContainsString('inner join `patients` as `p` on `p`.`patient_id` = `r`.`patient_id` and `p`.`user_id` = `r`.`user_id`', $sql);
        $this->assertStringContainsString('inner join `owners` as `o` on `o`.`owner_id` = `p`.`owner_id` and `o`.`user_id` = `p`.`user_id`', $sql);
        // Only scheduled ones are reminded of (ABOUT), and no vet is asked for.
        $this->assertStringContainsString('`r`.`start_time` between ? and ?', $sql);
        $this->assertStringContainsString('`r`.`status` = ?', $sql);
        $this->assertStringNotContainsString('veterinarian_id', $sql);
        $this->assertSame([self::TENANT, '2026-10-21 00:00:00', '2026-10-21 23:59:59', 'scheduled'], $this->bindingsOf($q));
    }

    /** Filtered to one doctor: the appointment's own vet, the value bound. */
    public function test_due_appointments_of_one_vet(): void
    {
        $q = $this->captureQueries(fn () => (new NotifyRepository)
            ->due('appointment', '2026-10-21 00:00:00', '2026-10-21 23:59:59', "V001' OR '1'='1"));
        $this->assertStringContainsString('`r`.`veterinarian_id` = ?', $this->sqlOf($q));
        $this->assertContains("V001' OR '1'='1", $this->bindingsOf($q));
    }

    /**
     * An occurrence has no vet of its own: it is its reminder's, so the
     * reminder is joined in only when one doctor is asked for.
     */
    public function test_due_occurrences_of_one_vet_go_through_their_reminder(): void
    {
        $all = $this->captureQueries(fn () => (new NotifyRepository)->due('notification', '2026-10-21', '2026-10-25'));
        $this->assertStringNotContainsString('`reminders`', $this->sqlOf($all));

        $q = $this->captureQueries(fn () => (new NotifyRepository)->due('notification', '2026-10-21', '2026-10-25', 'V001'));
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('inner join `reminders` as `rem` on `rem`.`reminder_id` = `r`.`reminder_id` and `rem`.`user_id` = `r`.`user_id`', $sql);
        $this->assertStringContainsString('`rem`.`veterinarian_id` = ?', $sql);
        $this->assertSame([self::TENANT, '2026-10-21', '2026-10-25', 'V001'], $this->bindingsOf($q));
    }
}
