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

    /**
     * A stamp is **two** writes [333]: the row's own channel column, and the
     * clinic's counter — the one the other screens of the practice watch, so
     * that a message one colleague sends stops being offered on everybody
     * else's (`App\Services\NotifyService::told`).
     *
     * They are here rather than in the service precisely so they cannot come
     * apart: every path that marks an owner as told, a whole day's sending
     * included, goes through this one method. The row is narrowed by the
     * clinic and so is the counter — `users.id` is the tenant, never a value
     * from the request — and the time and the id are bound.
     */
    public function test_a_stamp_marks_the_row_and_moves_the_clinics_own_counter(): void
    {
        $q = $this->captureQueries(fn () => (new NotifyRepository)
            ->stamp('appointment', "A001' OR '1'='1", 'sms', '2026-10-21 09:30:00'));

        $this->assertCount(2, $q);
        $this->assertStringContainsString('update `appointments` set `sms_sent_at` = ?', $q[0]['query']);
        $this->assertStringContainsString('`user_id` = ?', $q[0]['query']);
        $this->assertSame(['2026-10-21 09:30:00', self::TENANT, "A001' OR '1'='1"], $q[0]['bindings']);

        // The counter: the clinic's own row, found by its primary key, and
        // moved rather than written — two people sending at once both count.
        $this->assertStringContainsString('update `users` set `told_count` = `told_count` + 1', $q[1]['query']);
        $this->assertStringContainsString('where `id` = ?', $q[1]['query']);
        $this->assertSame([self::TENANT], $q[1]['bindings']);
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
     * An occurrence has neither a title nor a vet of its own: both are its
     * reminder's, so the reminder is joined — once, whether the title alone
     * is wanted or the doctor is asked for as well.
     */
    public function test_due_occurrences_go_through_their_reminder_once(): void
    {
        $join = 'inner join `reminders` as `rem` on `rem`.`reminder_id` = `r`.`reminder_id` and `rem`.`user_id` = `r`.`user_id`';

        // The title is in every message, so it is read even with no vet asked for.
        $all = $this->captureQueries(fn () => (new NotifyRepository)->due('notification', '2026-10-21', '2026-10-25'));
        $this->assertStringContainsString($join, $this->sqlOf($all));
        $this->assertStringContainsString('`rem`.`title` as `detail`', $this->sqlOf($all));
        $this->assertStringNotContainsString('veterinarian_id', $this->sqlOf($all));

        $q = $this->captureQueries(fn () => (new NotifyRepository)->due('notification', '2026-10-21', '2026-10-25', 'V001'));
        $sql = $this->sqlOf($q);
        $this->assertSame(1, substr_count($sql, $join)); // the same join serves both
        $this->assertStringContainsString('`rem`.`veterinarian_id` = ?', $sql);
        $this->assertSame([self::TENANT, '2026-10-21', '2026-10-25', 'V001'], $this->bindingsOf($q));
    }

    /** What a message says about the record comes from the same read: the pet, and the reason or title. */
    public function test_find_reads_what_the_message_needs(): void
    {
        $q = $this->captureQueries(fn () => (new NotifyRepository)->find('appointment', "A001' --"));
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('`p`.`name` as `patient`', $sql);
        $this->assertStringContainsString('`r`.`reason` as `detail`', $sql);
        $this->assertStringNotContainsString('`reminders`', $sql); // an appointment's reason is its own
        $this->assertContains("A001' --", $this->bindingsOf($q));
        // Whatever state it is in: cancelling an appointment is the very moment its
        // owner is told so, and that message is sent about the row as it then stands.
        $this->assertStringNotContainsString('`status`', $sql);
    }

    /**
     * A card asks for what a message is still due about, which is ABOUT's own
     * test — the one a whole day's sending uses: a cancelled appointment is
     * not reminded of, while every occurrence of a reminder is one.
     */
    public function test_find_can_be_held_to_what_is_still_due(): void
    {
        $q = $this->captureQueries(fn () => (new NotifyRepository)->find('appointment', 'A001', true));
        $this->assertStringContainsString('`r`.`status` = ?', $this->sqlOf($q));
        $this->assertContains('scheduled', $this->bindingsOf($q));

        // An occurrence has no such test, and asking for one adds nothing.
        $q = $this->captureQueries(fn () => (new NotifyRepository)->find('notification', '7', true));
        $this->assertStringNotContainsString('`status`', $this->sqlOf($q));
        $this->assertSame([self::TENANT, '7'], $this->bindingsOf($q));
    }
}
