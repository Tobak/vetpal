<?php

namespace Tests\Unit\Services;

use App\Repositories\NotificationRepository;
use App\Repositories\RecordRepository;
use App\Services\NotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/** NotificationService logic with mocked repositories: no database. */
class NotificationServiceTest extends TestCase
{
    private MockInterface&RecordRepository $records;

    private MockInterface&NotificationRepository $notifications;

    private NotificationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->records = Mockery::mock(RecordRepository::class);
        $this->notifications = Mockery::mock(NotificationRepository::class);
        $this->service = new NotificationService($this->records, $this->notifications);
    }

    public function test_an_interval_of_zero_is_a_one_time_notification(): void
    {
        $this->assertSame(['2026-11-01'], $this->service->occurrences(['start_date' => '2026-11-01']));
        $this->assertSame(['2026-11-01'], $this->service->occurrences(['start_date' => '2026-11-01', 'every_days' => 0, 'every_months' => 0, 'every_years' => 0]));
        $this->assertSame([], $this->service->occurrences(['start_date' => null]));
    }

    public function test_repeats_until_the_end_date_inclusive(): void
    {
        $this->assertSame(['2026-01-01', '2026-01-11', '2026-01-21', '2026-01-31'],
            $this->service->occurrences(['start_date' => '2026-01-01', 'every_days' => 10, 'until_date' => '2026-01-31']));
        $this->assertSame(['2026-01-01', '2026-04-03'],
            $this->service->occurrences(['start_date' => '2026-01-01', 'every_months' => 3, 'every_days' => 2, 'until_date' => '2026-07-04']));
    }

    public function test_stops_after_the_number_of_times_or_the_end_date_whichever_first(): void
    {
        $this->assertSame(['2026-01-01', '2026-02-01', '2026-03-01'],
            $this->service->occurrences(['start_date' => '2026-01-01', 'every_months' => 1, 'occurrences' => 3]));
        $this->assertSame(['2026-01-01', '2026-02-01'],
            $this->service->occurrences(['start_date' => '2026-01-01', 'every_months' => 1, 'occurrences' => 3, 'until_date' => '2026-02-15']));
        $this->assertCount(51, $this->service->occurrences(['start_date' => '2026-01-01', 'every_years' => 1, 'occurrences' => 18000])); // still 50 years at most
        $this->assertSame(['2026-01-01'], $this->service->occurrences(['start_date' => '2026-01-01', 'occurrences' => 1]));
    }

    public function test_monthly_on_the_31st_falls_on_month_ends_without_drifting(): void
    {
        $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31'],
            $this->service->occurrences(['start_date' => '2026-01-31', 'every_months' => 1, 'until_date' => '2026-05-31']));
        $this->assertSame(['2024-02-29', '2025-02-28', '2026-02-28', '2027-02-28', '2028-02-29'],
            $this->service->occurrences(['start_date' => '2024-02-29', 'every_years' => 1, 'until_date' => '2028-03-01']));
    }

    public function test_without_an_end_date_it_stops_after_50_years(): void
    {
        $yearly = $this->service->occurrences(['start_date' => '2026-05-10', 'every_years' => 1]);
        $this->assertCount(51, $yearly);
        $this->assertSame('2076-05-10', end($yearly));

        $daily = $this->service->occurrences(['start_date' => '2026-01-01', 'every_days' => 1]);
        $this->assertSame('2076-01-01', end($daily));
        $this->assertCount(18263, $daily);

        // An end date further away is capped too.
        $this->assertSame('2076-05-10', last($this->service->occurrences(['start_date' => '2026-05-10', 'every_years' => 5, 'until_date' => '2099-01-01'])));
    }

    public function test_row_errors_limit_the_interval_and_end_date_to_50_years(): void
    {
        $ok = ['start_date' => '2026-01-01', 'every_years' => 50];
        $this->assertSame([], $this->service->rowErrors($ok));
        $this->assertSame([], $this->service->rowErrors(['start_date' => '2026-01-01', 'every_months' => 600]));
        $this->assertSame([], $this->service->rowErrors(['start_date' => '2026-01-01', 'until_date' => '2076-01-01']));

        $this->assertSame(['The repeat interval can be at most 50 years'], $this->service->rowErrors(['start_date' => '2026-01-01', 'every_years' => 49, 'every_months' => 13]));
        $this->assertSame(['The repeat interval can be at most 50 years'], $this->service->rowErrors(['start_date' => '2026-01-01', 'every_years' => 50, 'every_days' => 1]));
        $this->assertSame(['«Until» can\'t be before «first date»'], $this->service->rowErrors(['start_date' => '2026-01-02', 'until_date' => '2026-01-01']));
        $this->assertSame(['«Until» can be at most 50 years after «first date»'], $this->service->rowErrors(['start_date' => '2026-01-01', 'until_date' => '2076-01-02']));
        $this->assertSame(['To repeat it more than once, set how often (days, months or years)'], $this->service->rowErrors(['start_date' => '2026-01-01', 'occurrences' => 5]));
        $this->assertSame([], $this->service->rowErrors(['start_date' => '2026-01-01', 'occurrences' => 1]));
        $this->assertSame([], $this->service->rowErrors(['start_date' => '2026-01-01', 'every_days' => 1, 'occurrences' => 18263]));

        app()->setLocale('el');
        $this->assertSame(['Το διάστημα επανάληψης μπορεί να είναι έως 50 έτη'], $this->service->rowErrors(['start_date' => '2026-01-01', 'every_years' => 51]));
    }

    public function test_regenerate_replaces_the_reminders_notifications(): void
    {
        $this->records->shouldReceive('find')->with('reminders', 'R001')
            ->andReturn(['reminder_id' => 'R001', 'patient_id' => 'P001', 'start_date' => '2026-01-01', 'every_months' => 6, 'until_date' => '2027-01-01']);
        $this->notifications->shouldReceive('replaceForReminder')->once()->with('R001', 'P001', ['2026-01-01', '2026-07-01', '2027-01-01']);
        $this->assertSame(3, $this->service->regenerate('R001'));

        $this->records->shouldReceive('find')->with('reminders', 'R404')->andReturn(null);
        $this->assertSame(0, $this->service->regenerate('R404'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_shown_on_lists_the_week_ahead_with_days_left(): void
    {
        // The day it is read on decides what can still be sent, so hold it still.
        Carbon::setTestNow('2026-10-21 09:00:00');
        $this->notifications->shouldReceive('dueBetween')->once()->with('2026-10-21', '2026-10-28', null)->andReturn([
            (object) ['id' => '5', 'due_date' => '2026-10-21', 'reminder_id' => 'R001', 'title' => 'Εμβόλιο', 'notes' => null, 'vet' => 'Δρ. Νίκος',
                'patient_id' => 'P001', 'patient' => 'Λούνα', 'owner_id' => 'O001', 'owner' => 'Μαρία', 'owner_phone' => '6900000001',
                'owner_email' => 'maria@example.com', 'owner_confirmed_email' => 'maria@example.com', 'number' => '2', 'total' => '3',
                'sms_sent_at' => '2026-10-20 18:04:11', 'email_sent_at' => null],
            (object) ['id' => '6', 'due_date' => '2026-10-28', 'reminder_id' => 'R002', 'title' => 'Αποπαρασίτωση', 'notes' => 'χάπι', 'vet' => null,
                'patient_id' => 'P002', 'patient' => 'Μίλο', 'owner_id' => 'O002', 'owner' => 'Νίκος', 'owner_phone' => null,
                'owner_email' => null, 'owner_confirmed_email' => null, 'number' => '1', 'total' => '1',
                'sms_sent_at' => null, 'email_sent_at' => null],
        ]);

        // The week ahead, which is this list's own window [306] and not the
        // sending's five days: the 28th is the last day it reads.
        $shown = $this->service->shownOn(CarbonImmutable::parse('2026-10-21'));
        $this->assertSame([0, 7], array_column($shown, 'days_left'));
        // With what the owner has been told about this occurrence, to the minute, and
        // whether more can be sent: this one is due today and its owner has both a
        // mobile and an email (App\Support\Notifiable).
        $this->assertSame(['id' => 5, 'due_date' => '2026-10-21', 'days_left' => 0, 'number' => 2, 'total' => 3, 'reminder_id' => 'R001', 'title' => 'Εμβόλιο', 'notes' => null, 'vet' => 'Δρ. Νίκος',
            'patient_id' => 'P001', 'patient' => 'Λούνα', 'owner_id' => 'O001', 'owner' => 'Μαρία', 'owner_phone' => '6900000001',
            'can_sms' => true, 'can_email' => true, 'reach_sms' => true, 'reach_email' => true, 'email_unconfirmed' => false, 'opted_out' => false,
            'sms_sent_at' => '2026-10-20 18:04', 'email_sent_at' => null], $shown[0]);
        $this->assertSame([null, null], [$shown[1]['sms_sent_at'], $shown[1]['email_sent_at']]);
        // The second is still ahead, but that owner has neither a number nor an email:
        // no channel reaches them at all, so the dashboard draws neither icon.
        $this->assertSame([false, false], [$shown[1]['can_sms'], $shown[1]['can_email']]);
        $this->assertSame([false, false], [$shown[1]['reach_sms'], $shown[1]['reach_email']]);
    }

    /**
     * An address the owner hasn't confirmed: the icon is drawn, since it is an
     * address (reach_email), and greyed out, since nothing may go to it — and
     * it says which of the two is the reason (email_unconfirmed).
     */
    public function test_an_unconfirmed_address_is_shown_as_the_reason_it_cannot_be_used(): void
    {
        Carbon::setTestNow('2026-10-21 09:00:00');
        $this->notifications->shouldReceive('dueBetween')->once()->andReturn([
            (object) ['id' => '5', 'due_date' => '2026-10-21', 'reminder_id' => 'R001', 'title' => 'Εμβόλιο', 'notes' => null, 'vet' => null,
                'patient_id' => 'P001', 'patient' => 'Λούνα', 'owner_id' => 'O001', 'owner' => 'Μαρία', 'owner_phone' => '6900000001',
                'owner_email' => 'maria@example.com', 'owner_confirmed_email' => null, 'number' => '1', 'total' => '1',
                'sms_sent_at' => null, 'email_sent_at' => null],
        ]);

        $shown = $this->service->shownOn(CarbonImmutable::parse('2026-10-21'))[0];
        $this->assertFalse($shown['can_email']);
        $this->assertTrue($shown['reach_email']);
        $this->assertTrue($shown['email_unconfirmed']);
        // The SMS has nothing to do with it.
        $this->assertTrue($shown['can_sms']);
    }

    /** The dashboard filtered to one doctor: the vet goes straight to the query. */
    public function test_shown_on_can_ask_for_one_vets_reminders(): void
    {
        Carbon::setTestNow('2026-10-21 09:00:00');
        $this->notifications->shouldReceive('dueBetween')->once()->with('2026-10-21', '2026-10-28', 'V001')->andReturn([]);

        $this->assertSame([], $this->service->shownOn(CarbonImmutable::parse('2026-10-21'), 'V001'));
    }

    /** The month before the day, up to the day before it; counted again only when the rows filled the cap. */
    public function test_missed_reads_the_month_behind_and_counts_past_the_cap(): void
    {
        $row = (object) ['id' => '7', 'due_date' => '2026-10-11', 'reminder_id' => 'R001', 'title' => 'Εμβόλιο', 'vet' => null,
            'patient_id' => 'P001', 'patient' => 'Λούνα', 'owner_id' => 'O001', 'owner' => 'Μαρία', 'owner_phone' => null];
        $this->notifications->shouldReceive('missedBetween')->once()
            ->with('2026-09-21', '2026-10-20', NotificationService::MISSED_EARLY_DAYS, 'V001', NotificationService::MISSED_ROWS)->andReturn([$row]);

        $missed = $this->service->missed(CarbonImmutable::parse('2026-10-21'), 'V001');
        $this->assertSame(1, $missed['count']);
        $this->assertSame(NotificationService::MISSED_DAYS, $missed['days']);
        $this->assertSame([7, 10, 'Εμβόλιο'], [$missed['rows'][0]['id'], $missed['rows'][0]['days_ago'], $missed['rows'][0]['title']]);

        // A full page of rows: the whole count is asked for.
        $this->notifications->shouldReceive('missedBetween')->once()
            ->with('2026-09-21', '2026-10-20', NotificationService::MISSED_EARLY_DAYS, null, NotificationService::MISSED_ROWS)
            ->andReturn(array_fill(0, NotificationService::MISSED_ROWS, $row));
        $this->notifications->shouldReceive('missedBetween')->once()
            ->with('2026-09-21', '2026-10-20', NotificationService::MISSED_EARLY_DAYS, null)->andReturn(23);
        $this->assertSame(23, $this->service->missed(CarbonImmutable::parse('2026-10-21'))['count']);
    }
}
