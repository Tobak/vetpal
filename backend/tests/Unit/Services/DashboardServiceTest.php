<?php

namespace Tests\Unit\Services;

use App\Models\Appointment;
use App\Models\Patient;
use App\Repositories\AppointmentRepository;
use App\Repositories\RecordRepository;
use App\Services\AccountingService;
use App\Services\AppointmentRequestService;
use App\Services\DashboardService;
use App\Services\HospitalizationService;
use App\Services\NotificationService;
use App\Services\NotifyService;
use App\Services\StockService;
use App\Services\StorageService;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Mockery;
use Tests\TestCase;

class DashboardServiceTest extends TestCase
{
    /** What the repository answers for the controlled drugs, told apart from the table counts. */
    private const CONTROLLED = 99;

    /** What the mocked day answers, each figure told apart from every other. */
    private const DAY = ['appointments' => 7, 'appointments_completed' => 4, 'appointments_no_show' => 1, 'visits' => 3, 'hospitalizations' => 4, 'collected_eur' => 95.5,
        'owed_eur' => 1570.0, 'owed_entries' => 6];

    /**
     * A service whose repositories expect the notifications of $from (Y-m-d, start of day) and `upcoming`
     * from $listFrom (Y-m-d H:i:s), the current hour when $from is today and its midnight otherwise.
     * $vet is the doctor all three of them are expected to be asked for (null: every vet).
     *
     * **The appointments are expected over the window a sending from $from
     * reaches** [305] — to the last moment of $from + 1
     * (App\Services\NotifyService::windows, which is static and so answers
     * here as it does in the app) — and the mock refuses any other end, which
     * is what keeps that list and the two buttons over it from drifting apart.
     * The notifications are asked for $from and the vet alone: their week is
     * the service's own [306].
     */
    private function serviceListingFrom(string $from, array $appointments = [], string $listFrom = '', ?string $vet = null): DashboardService
    {
        $listFrom = $listFrom ?: ($from === now()->format('Y-m-d') ? now()->startOfHour()->format('Y-m-d H:i:s') : "$from 00:00:00");
        $records = Mockery::mock(RecordRepository::class);
        foreach (DashboardService::CARDS as $i => $table) {
            $records->shouldReceive('count')->with($table)->andReturn($i);
        }
        // The dashboard's one card that is a category and not a table.
        $records->shouldReceive('count')->with('products', ['category' => 'controlled'])->andReturn(self::CONTROLLED);
        // The day's own visits: the one count asked for a single day.
        $records->shouldReceive('count')->with('clinical_history', ['visit_date' => $from])->andReturn(self::DAY['visits']);
        $repo = Mockery::mock(AppointmentRepository::class);
        // The day's appointments: half-open on the day's own two moments, whatever
        // hour the list below it starts from.
        $next = (new DateTimeImmutable($from))->modify('+1 day')->format('Y-m-d');
        // By status, the figure being their sum and the line under it two of them.
        $repo->shouldReceive('statusesBetween')->once()->with("$from 00:00:00", "$next 00:00:00")
            ->andReturn(['scheduled' => 2, 'completed' => 4, 'no_show' => 1]);
        // The appointments of the day and the next, to that day's last moment, and
        // no limit to take: the list is a window now and not a count.
        $lastHour = (new DateTimeImmutable($from))->modify('+1 day')->format('Y-m-d 23:59:59');
        $repo->shouldReceive('upcoming')->once()
            ->withArgs(fn (DateTimeInterface $f, DateTimeInterface $t, ?string $v) => $f->format('Y-m-d H:i:s') === $listFrom
                && $t->format('Y-m-d H:i:s') === $lastHour && $v === $vet)
            ->andReturn(new Collection($appointments));

        $notifications = Mockery::mock(NotificationService::class);
        $notifications->shouldReceive('shownOn')->once()
            ->withArgs(fn (CarbonImmutable $d, ?string $v) => $d->format('Y-m-d H:i:s') === "$from 00:00:00"
                && $v === $vet)->andReturn([['id' => 1]]);
        // The month behind it that nothing came of: the same day, the same vet.
        $notifications->shouldReceive('missed')->once()
            ->withArgs(fn (CarbonImmutable $d, ?string $v) => $d->format('Y-m-d') === $from && $v === $vet)
            ->andReturn(['count' => 1, 'days' => 30, 'rows' => [['id' => 5]]]);

        $stock = Mockery::mock(StockService::class);
        $stock->shouldReceive('alerts')->once()
            ->withArgs(fn (CarbonImmutable $d) => $d->format('Y-m-d') === $from)->andReturn(['low' => [], 'expiring' => [['batch_id' => 'L001']]]);

        // What the two «tell everyone» buttons would send from the same day.
        $notify = Mockery::mock(NotifyService::class);
        $notify->shouldReceive('pending')->once()->with($from, $vet)->andReturn(['date' => $from, 'appointment_days' => 2]);

        // The two money figures of the same day, which the books answer for.
        $accounting = Mockery::mock(AccountingService::class);
        // And the month the day is in, for the tile into the report.
        $accounting->shouldReceive('month')->once()->with($from)->andReturn(['result_eur' => 12.5]);
        $accounting->shouldReceive('dayMoney')->once()->with($from)->andReturn([
            'collected_eur' => self::DAY['collected_eur'], 'owed_eur' => self::DAY['owed_eur'],
            'owed_entries' => self::DAY['owed_entries'],
        ]);

        // What the owners' portal has asked for and nobody has answered: never
        // narrowed by the vet dropdown or the day, so it is asked for plainly.
        $requests = Mockery::mock(AppointmentRequestService::class);
        $requests->shouldReceive('queue')->once()->andReturn(['count' => 0, 'rows' => []]);

        // And the ward, asked for as plainly and for the same kind of reason: a
        // stay is open or it is not, whatever day is being read, and an animal in
        // a cage is the practice's charge whichever doctor admitted it.
        $ward = Mockery::mock(HospitalizationService::class);
        $ward->shouldReceive('board')->once()->withNoArgs()->andReturn(['count' => 2, 'rows' => [['id' => 'Y001']]]);
        // The day's own ward figure [242] is the other half of that: the board
        // is undated, this one is asked the day being read and nothing else.
        $ward->shouldReceive('onDay')->once()->andReturn(4);

        return new DashboardService($records, $repo, $notifications, $stock, Mockery::mock(StorageService::class),
            $notify, $accounting, $requests, $ward);
    }

    public function test_counts_the_card_tables_and_lists_the_sending_window_from_today_by_default(): void
    {
        $a = new Appointment(['appointment_id' => 'A001', 'start_time' => '2026-10-22 10:15:00', 'reason' => 'Έλεγχος',
            'email_sent_at' => '2026-10-21 08:30:00']);
        $a->setRelation('patient', new Patient(['patient_id' => 'P001', 'name' => 'Λούνα']));
        $a->setRelation('veterinarian', null);

        $summary = $this->serviceListingFrom(now()->format('Y-m-d'), [$a])->summary();
        $this->assertSame(now()->format('Y-m-d'), $summary['date']);
        // Only the tables a card is drawn for: a COUNT(*) per Registry table was
        // most of what this payload cost.
        $this->assertSame([...array_flip(DashboardService::CARDS), 'controlled' => self::CONTROLLED], $summary['counts']);
        $this->assertSame(['count' => 1, 'days' => 30, 'rows' => [['id' => 5]]], $summary['missed']);
        $this->assertSame(['result_eur' => 12.5], $summary['month']);
        $this->assertSame(['count' => 2, 'rows' => [['id' => 'Y001']]], $summary['hospital']);
        // With what the owner has been told about it (by email, not by SMS) and
        // whether anything more can be: not with that time behind us and no owner
        // to reach (App\Support\Notifiable).
        $this->assertSame([['id' => 'A001', 'start_time' => '2026-10-22 10:15', 'patient_id' => 'P001', 'patient' => 'Λούνα', 'reason' => 'Έλεγχος',
            'vet' => null, 'room' => null, 'can_sms' => false, 'can_email' => false, 'reach_sms' => false, 'reach_email' => false,
            'email_unconfirmed' => false, 'opted_out' => false, 'sms_sent_at' => null, 'email_sent_at' => '2026-10-21 08:30']], $summary['upcoming']);
        // The day the page opens on: its appointments and visits, what came in
        // and what is still owed — in that order, which is the order they are read.
        $this->assertSame(self::DAY, $summary['day']);
        $this->assertSame([['id' => 1]], $summary['notifications']);
        // How far that list reads is the service's own week, and it travels beside
        // the rows so the heading can say it [306].
        $this->assertSame(NotificationService::SHOW_DAYS_BEFORE, $summary['notification_days']);
        $this->assertSame(['date' => now()->format('Y-m-d'), 'appointment_days' => 2], $summary['notify']);
        $this->assertSame(['low' => [], 'expiring' => [['batch_id' => 'L001']]], $summary['stock']);
        // No vet asked for: every doctor's, and the payload says so.
        $this->assertNull($summary['vet']);
    }

    public function test_one_vet_filters_the_appointments_the_notifications_and_the_buttons(): void
    {
        $day = now()->format('Y-m-d');
        // The three of them are asked for V001 (the mock refuses any other argument).
        $summary = $this->serviceListingFrom($day, [], '', 'V001')->summary($day, null, 'V001');
        // The dropdown shows the vet the lists were actually read for.
        $this->assertSame('V001', $summary['vet']);
        // The day's four figures are the clinic's own, as the record counts are:
        // a visit names no vet at all and money is nobody's in particular, so
        // the mock is asked for them without one.
        $this->assertSame(self::DAY, $summary['day']);

        // «All vets» arrives as an empty string and means no vet at all.
        $this->assertNull($this->serviceListingFrom($day)->summary($day, null, '')['vet']);
    }

    public function test_lists_from_a_chosen_date(): void
    {
        $this->assertSame('2026-11-02', $this->serviceListingFrom('2026-11-02')->summary('2026-11-02')['date']);
        $this->assertSame('2024-02-29', $this->serviceListingFrom('2024-02-29')->summary('2024-02-29')['date']);
    }

    public function test_today_is_listed_from_the_current_hour_on(): void
    {
        $this->travelTo('2026-10-26 14:35:12');
        $this->assertSame('2026-10-26', $this->serviceListingFrom('2026-10-26', [], '2026-10-26 14:00:00')->summary('2026-10-26')['date']);
        $this->assertSame('2026-10-26', $this->serviceListingFrom('2026-10-26', [], '2026-10-26 14:00:00')->summary('')['date']);
        // Any other day still starts at midnight, whatever the time of day is now.
        $this->assertSame('2026-10-27', $this->serviceListingFrom('2026-10-27', [], '2026-10-27 00:00:00')->summary('2026-10-27')['date']);
    }

    public function test_invalid_dates_mean_today(): void
    {
        foreach (['', 'garbage', '2026-02-30', '2026-11-2', '02/11/2026'] as $date) {
            $this->assertSame(now()->format('Y-m-d'), $this->serviceListingFrom(now()->format('Y-m-d'))->summary($date)['date'], $date);
        }
    }
}
