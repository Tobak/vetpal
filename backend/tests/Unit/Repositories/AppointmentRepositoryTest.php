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
    }

    public function test_upcoming_lists_scheduled_appointments_from_a_date(): void
    {
        $q = $this->captureQueries(fn () => (new AppointmentRepository)->upcoming(new DateTimeImmutable('2026-10-21'), 10));
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('where `status` = ? and `start_time` >= ? and `appointments`.`user_id` = ? order by `start_time` asc limit 10', $sql);
        $this->assertSame(['scheduled', '2026-10-21 00:00:00', self::TENANT], $this->bindingsOf($q));

        // The dashboard filtered to one doctor: their scheduled ones only.
        $oneVet = $this->captureQueries(fn () => (new AppointmentRepository)->upcoming(new DateTimeImmutable('2026-10-21'), 10, "V001' OR '1'='1"));
        $this->assertStringContainsString('and `veterinarian_id` = ?', $this->sqlOf($oneVet));
        $this->assertContains("V001' OR '1'='1", $this->bindingsOf($oneVet));
    }
}
