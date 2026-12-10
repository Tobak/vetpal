<?php

namespace Tests\Unit\Repositories;

use App\Repositories\NotificationRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

class NotificationRepositoryTest extends TestCase
{
    use CapturesQueries;

    public function test_replace_deletes_then_inserts_in_chunks_with_bound_values(): void
    {
        $dates = array_map(fn ($i) => date('Y-m-d', strtotime("2026-01-01 +$i days")), range(0, 1200));
        $q = $this->captureQueries(fn () => (new NotificationRepository)->replaceForReminder("R001'--", 'P001', $dates));
        $sql = array_column($q, 'query');

        // What the owner was already told, by date, is read before the rows go and
        // written back with the new ones: the dates that stay were still notified.
        // Narrowed by the pet as well, since the stamps belong to its owner.
        $this->assertSame('select `due_date`, `sms_sent_at`, `email_sent_at` from `notifications` where `notifications`.`user_id` = ? and `reminder_id` = ? and `patient_id` = ? and (`sms_sent_at` is not null or `email_sent_at` is not null)', $sql[0]);
        $this->assertSame([self::TENANT, "R001'--", 'P001'], $q[0]['bindings']);
        $this->assertSame('delete from `notifications` where `notifications`.`user_id` = ? and `reminder_id` = ?', $sql[1]);
        $this->assertCount(4, $sql); // what was sent + delete + 1000 + 201 rows
        $this->assertStringStartsWith('insert into `notifications` (`due_date`, `email_sent_at`, `patient_id`, `reminder_id`, `sms_sent_at`, `user_id`) values (?, ?, ?, ?, ?, ?)', $sql[2]);
        $this->assertSame([self::TENANT, "R001'--"], $q[1]['bindings']);
        $this->assertCount(201 * 6, $q[3]['bindings']);
    }

    public function test_due_between_joins_reminder_vet_pet_and_owner(): void
    {
        $q = $this->captureQueries(fn () => (new NotificationRepository)->dueBetween('2026-10-21', '2026-10-28'));
        $sql = $this->sqlOf($q);
        // Joined on the code and the user: codes repeat between users.
        $this->assertStringContainsString('inner join `reminders` as `r` on `r`.`reminder_id` = `n`.`reminder_id` and `r`.`user_id` = `n`.`user_id`', $sql);
        $this->assertStringContainsString('inner join `owners` as `o` on `o`.`owner_id` = `p`.`owner_id` and `o`.`user_id` = `p`.`user_id`', $sql);
        // The vet is optional, so a reminder without one still shows.
        $this->assertStringContainsString('left join `veterinarians` as `v` on `v`.`veterinarian_id` = `r`.`veterinarian_id` and `v`.`user_id` = `r`.`user_id`', $sql);
        $this->assertStringContainsString('`v`.`name` as `vet`', $sql);
        $this->assertStringContainsString('where `n`.`user_id` = ? and `n`.`due_date` between ? and ? order by `n`.`due_date` asc', $sql);
        $this->assertStringContainsString('(select count(*) from `notifications` as `s` where `s`.`user_id` = `n`.`user_id` and `s`.`reminder_id` = `n`.`reminder_id` and `s`.`due_date` <= `n`.`due_date`) as `number`', $sql);
        $this->assertStringContainsString('(select count(*) from `notifications` as `t` where `t`.`user_id` = `n`.`user_id` and `t`.`reminder_id` = `n`.`reminder_id`) as `total`', $sql);
        $this->assertSame([self::TENANT, '2026-10-21', '2026-10-28'], $this->bindingsOf($q));
    }

    /** One doctor's dashboard: the vet is on the reminder, not on its occurrences. */
    public function test_due_between_can_ask_for_one_vets_reminders(): void
    {
        $q = $this->captureQueries(fn () => (new NotificationRepository)->dueBetween('2026-10-21', '2026-10-28', "V001' OR '1'='1"));
        $this->assertStringContainsString('and `r`.`veterinarian_id` = ?', $this->sqlOf($q));
        $this->assertContains("V001' OR '1'='1", $this->bindingsOf($q));
    }

    /**
     * The dashboard's missed reminders: no visit from a fortnight before the
     * due date and no live appointment since, each subquery held to the
     * notification's own clinic, every value bound — and a count when no
     * limit is given.
     */
    public function test_missed_between_asks_for_no_visit_and_no_appointment_since(): void
    {
        $q = $this->captureQueries(fn () => (new NotificationRepository)->missedBetween('2026-10-01', '2026-10-30', 14, "V001' OR '1'='1", 10));
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('and `p`.`died_on` is null and `r`.`veterinarian_id` = ?', $sql);
        $this->assertStringContainsString('not exists (select 1 from `clinical_history` as `h` where `h`.`user_id` = `n`.`user_id` '
            .'and `h`.`patient_id` = `n`.`patient_id` and h.visit_date >= n.due_date - INTERVAL ? DAY)', $sql);
        $this->assertStringContainsString('not exists (select 1 from `appointments` as `a` where `a`.`user_id` = `n`.`user_id` '
            .'and `a`.`patient_id` = `n`.`patient_id` and `a`.`status` in (?, ?) and `a`.`start_time` >= `n`.`due_date`)', $sql);
        $this->assertStringContainsString('order by `n`.`due_date` asc', $sql);
        $this->assertStringContainsString('limit 10', $sql);
        $this->assertEqualsCanonicalizing([self::TENANT, '2026-10-01', '2026-10-30', "V001' OR '1'='1", 14, 'scheduled', 'completed'],
            $this->bindingsOf($q));

        $count = $this->sqlOf($this->captureQueries(fn () => (new NotificationRepository)->missedBetween('2026-10-01', '2026-10-30', 14)));
        $this->assertStringContainsString('select count(*) as `aggregate`', $count);
        $this->assertStringNotContainsString('veterinarian_id', $count);
    }
}
