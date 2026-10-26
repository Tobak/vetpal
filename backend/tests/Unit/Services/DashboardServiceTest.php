<?php

namespace Tests\Unit\Services;

use App\Models\Appointment;
use App\Models\Patient;
use App\Repositories\AppointmentRepository;
use App\Repositories\RecordRepository;
use App\Services\DashboardService;
use App\Services\NotificationService;
use App\Services\StockService;
use App\Support\Registry;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Mockery;
use Tests\TestCase;

class DashboardServiceTest extends TestCase
{
    /** A service whose repositories expect `upcoming` (and notifications) from $from (Y-m-d, start of day). */
    private function serviceListingFrom(string $from, array $appointments = []): DashboardService
    {
        $records = Mockery::mock(RecordRepository::class);
        foreach (array_keys(Registry::TABLES) as $i => $table) {
            $records->shouldReceive('count')->with($table)->andReturn($i);
        }
        $repo = Mockery::mock(AppointmentRepository::class);
        $repo->shouldReceive('upcoming')->once()
            ->withArgs(fn (DateTimeInterface $f, int $limit) => $f->format('Y-m-d H:i:s') === "$from 00:00:00" && $limit === 10)
            ->andReturn(new Collection($appointments));

        $notifications = Mockery::mock(NotificationService::class);
        $notifications->shouldReceive('shownOn')->once()
            ->withArgs(fn (CarbonImmutable $d) => $d->format('Y-m-d H:i:s') === "$from 00:00:00")->andReturn([['id' => 1]]);

        $stock = Mockery::mock(StockService::class);
        $stock->shouldReceive('alerts')->once()
            ->withArgs(fn (CarbonImmutable $d) => $d->format('Y-m-d') === $from)->andReturn(['low' => [], 'expiring' => [['batch_id' => 'L001']]]);

        return new DashboardService($records, $repo, $notifications, $stock);
    }

    public function test_counts_every_table_and_lists_the_next_ten_from_today_by_default(): void
    {
        $a = new Appointment(['appointment_id' => 'A001', 'start_time' => '2026-10-22 10:15:00', 'reason' => 'Έλεγχος']);
        $a->setRelation('patient', new Patient(['name' => 'Λούνα']));
        $a->setRelation('veterinarian', null);

        $summary = $this->serviceListingFrom(now()->format('Y-m-d'), [$a])->summary();
        $this->assertSame(now()->format('Y-m-d'), $summary['date']);
        $this->assertSame(array_flip(array_keys(Registry::TABLES)), $summary['counts']);
        $this->assertSame([['id' => 'A001', 'start_time' => '2026-10-22 10:15', 'patient' => 'Λούνα', 'reason' => 'Έλεγχος', 'vet' => null]], $summary['upcoming']);
        $this->assertSame([['id' => 1]], $summary['notifications']);
        $this->assertSame(['low' => [], 'expiring' => [['batch_id' => 'L001']]], $summary['stock']);
    }

    public function test_lists_from_a_chosen_date(): void
    {
        $this->assertSame('2026-11-02', $this->serviceListingFrom('2026-11-02')->summary('2026-11-02')['date']);
        $this->assertSame('2024-02-29', $this->serviceListingFrom('2024-02-29')->summary('2024-02-29')['date']);
    }

    public function test_invalid_dates_mean_today(): void
    {
        foreach (['', 'garbage', '2026-02-30', '2026-11-2', '02/11/2026'] as $date) {
            $this->assertSame(now()->format('Y-m-d'), $this->serviceListingFrom(now()->format('Y-m-d'))->summary($date)['date'], $date);
        }
    }
}
