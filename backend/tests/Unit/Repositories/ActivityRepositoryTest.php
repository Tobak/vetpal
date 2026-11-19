<?php

namespace Tests\Unit\Repositories;

use App\Repositories\ActivityRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

/**
 * The activity log's SQL [342], in pretend mode: every read is the clinic's
 * (the tenant bound first), and everything else is a binding.
 */
class ActivityRepositoryTest extends TestCase
{
    use CapturesQueries;

    public function test_a_day_is_the_clinics_own_newest_first(): void
    {
        $q = $this->captureQueries(fn () => (new ActivityRepository)->between('2026-11-19 00:00:00', '2026-11-19 23:59:59', 500));

        $this->assertStringContainsString('from `activity_log` where `activity_log`.`user_id` = ? and `created_at` between ? and ?', $q[0]['query']);
        $this->assertStringContainsString('order by `id` desc limit 500', $q[0]['query']);
        $this->assertSame([self::TENANT, '2026-11-19 00:00:00', '2026-11-19 23:59:59'], $q[0]['bindings']);
    }

    /** The next page of a day [344]: older than the id the panel holds, bound. */
    public function test_a_days_next_page_is_older_than_an_id(): void
    {
        $q = $this->captureQueries(fn () => (new ActivityRepository)->between('2026-11-19 00:00:00', '2026-11-19 23:59:59', 11, 90));

        $this->assertStringContainsString('`created_at` between ? and ? and `id` < ? order by `id` desc limit 11', $q[0]['query']);
        $this->assertSame([self::TENANT, '2026-11-19 00:00:00', '2026-11-19 23:59:59', 90], $q[0]['bindings']);
    }

    public function test_the_poll_reads_forwards_by_id(): void
    {
        $q = $this->captureQueries(fn () => (new ActivityRepository)->after(41, 100));

        $this->assertStringContainsString('where `activity_log`.`user_id` = ? and `id` > ? order by `id` asc limit 100', $q[0]['query']);
        $this->assertSame([self::TENANT, 41], $q[0]['bindings']);
    }

    /** The others' acts only: a support row (no person) counts, the reader's own does not. */
    public function test_the_unseen_figure_counts_the_others(): void
    {
        $q = $this->captureQueries(fn () => (new ActivityRepository)->unseenFor(7, 30));

        $this->assertStringContainsString('`id` > ? and (`person_id` is null or `person_id` <> ?)', $q[0]['query']);
        $this->assertSame([self::TENANT, 30, 7], $q[0]['bindings']);
    }

    /** A seen mark moves forwards only, on the person's own row. */
    public function test_seeing_never_goes_backwards(): void
    {
        $q = $this->captureQueries(fn () => (new ActivityRepository)->markSeen(7, 30));

        $this->assertSame('update `users` set `activity_seen_id` = ? where `id` = ? and (`activity_seen_id` is null or `activity_seen_id` < ?)', $q[0]['query']);
        $this->assertSame([30, 7, 30], $q[0]['bindings']);
    }

    public function test_what_is_past_keeping_goes_and_only_the_clinics(): void
    {
        $q = $this->captureQueries(fn () => (new ActivityRepository)->purgeBefore('2026-08-21 00:00:00'));

        $this->assertSame('delete from `activity_log` where `activity_log`.`user_id` = ? and `created_at` < ?', $q[0]['query']);
        $this->assertSame([self::TENANT, '2026-08-21 00:00:00'], $q[0]['bindings']);
    }
}
