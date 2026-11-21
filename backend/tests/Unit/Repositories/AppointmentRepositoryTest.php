<?php

namespace Tests\Unit\Repositories;

use App\Repositories\AppointmentRepository;
use DateTimeImmutable;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

class AppointmentRepositoryTest extends TestCase
{
    use CapturesQueries;

    public function test_between_binds_the_range_and_the_optional_vet(): void
    {
        $repo = new AppointmentRepository;
        $from = new DateTimeImmutable('2026-10-19');
        $to = new DateTimeImmutable('2026-10-26');

        $all = $this->captureQueries(fn () => $repo->between($from, $to, null));
        // Only the user's appointments (the models' tenant scope); their patients and vets too.
        $this->assertStringContainsString('where `start_time` >= ? and `start_time` < ? and `appointments`.`user_id` = ? order by `start_time` asc', $this->sqlOf($all));
        $this->assertSame(['2026-10-19 00:00:00', '2026-10-26 00:00:00', self::TENANT], $this->bindingsOf($all));

        $oneVet = $this->captureQueries(fn () => $repo->between($from, $to, "V001' OR '1'='1"));
        $this->assertStringContainsString('and `veterinarian_id` = ?', $this->sqlOf($oneVet));
        $this->assertContains("V001' OR '1'='1", $this->bindingsOf($oneVet));

        $oneRoom = $this->captureQueries(fn () => $repo->between($from, $to, null, "W001' OR '1'='1"));
        $this->assertStringContainsString('and `room_id` = ?', $this->sqlOf($oneRoom));
        $this->assertContains("W001' OR '1'='1", $this->bindingsOf($oneRoom));
    }

    /**
     * What makes a second booking of one room worth a word: the room, the
     * scheduled ones, every other appointment but this one, and an overlap
     * that is half-open — with the assumed length bound like everything else.
     */
    public function test_clashes_in_binds_the_room_the_times_and_the_assumed_length(): void
    {
        $q = $this->captureQueries(fn () => (new AppointmentRepository)->clashesIn(
            "W001' OR '1'='1", '2026-11-02 10:00:00', '2026-11-02 10:30:00', 'A001', 30));
        $sql = $this->sqlOf($q);

        $this->assertStringContainsString('where `room_id` = ? and `status` = ? and `appointment_id` != ? and `start_time` < ? '
            .'and COALESCE(`end_time`, `start_time` + INTERVAL ? MINUTE) > ? and `appointments`.`user_id` = ? order by `start_time` asc', $sql);
        $this->assertSame(["W001' OR '1'='1", 'scheduled', 'A001', '2026-11-02 10:30:00', 30, '2026-11-02 10:00:00', self::TENANT],
            $this->bindingsOf($q));
    }

    /**
     * The dashboard's count of a day: half-open on the two moments that bound
     * it, both bound, and cancelled appointments left out — the figure is the
     * work there is to see to, not what the diary once held.
     */
    public function test_statuses_between_leaves_the_cancelled_out_and_binds_both_moments(): void
    {
        $q = $this->captureQueries(fn () => (new AppointmentRepository)
            ->statusesBetween('2026-11-02 00:00:00', '2026-11-03 00:00:00'));

        $this->assertStringContainsString('where `status` != ? and `start_time` >= ? and `start_time` < ? '
            .'and `appointments`.`user_id` = ? group by `status`', $this->sqlOf($q));
        $this->assertSame(['cancelled', '2026-11-02 00:00:00', '2026-11-03 00:00:00', self::TENANT], $this->bindingsOf($q));
    }

    /**
     * The dashboard's own window [305]: both ends bound, both inclusive, and
     * **no limit** — the list is the days «tell the owners» sends over, so a
     * row of it may not be left off the page by a count.
     */
    public function test_upcoming_lists_every_scheduled_appointment_of_a_window(): void
    {
        $q = $this->captureQueries(fn () => (new AppointmentRepository)
            ->upcoming(new DateTimeImmutable('2026-10-21'), new DateTimeImmutable('2026-10-22 23:59:59')));
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('where `status` = ? and `start_time` >= ? and `start_time` <= ? '
            .'and `appointments`.`user_id` = ? order by `start_time` asc', $sql);
        $this->assertStringNotContainsString('limit', $sql);
        $this->assertSame(['scheduled', '2026-10-21 00:00:00', '2026-10-22 23:59:59', self::TENANT], $this->bindingsOf($q));

        // The dashboard filtered to one doctor: their scheduled ones only.
        $oneVet = $this->captureQueries(fn () => (new AppointmentRepository)
            ->upcoming(new DateTimeImmutable('2026-10-21'), new DateTimeImmutable('2026-10-22 23:59:59'), "V001' OR '1'='1"));
        $this->assertStringContainsString('and `veterinarian_id` = ?', $this->sqlOf($oneVet));
        $this->assertContains("V001' OR '1'='1", $this->bindingsOf($oneVet));
    }
}
