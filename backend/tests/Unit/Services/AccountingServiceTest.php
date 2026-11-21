<?php

namespace Tests\Unit\Services;

use App\Repositories\AccountingRepository;
use App\Services\AccountingService;
use App\Services\LedgerService;
use Illuminate\Support\Carbon;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class AccountingServiceTest extends TestCase
{
    private MockInterface&AccountingRepository $accounting;

    private MockInterface&LedgerService $ledger;

    private AccountingService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-31 09:00:00');
        $this->accounting = Mockery::mock(AccountingRepository::class);
        $this->ledger = Mockery::mock(LedgerService::class);
        $this->ledger->shouldReceive('descriptions')->andReturn([])->byDefault();
        $this->service = new AccountingService($this->accounting, $this->ledger);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * The entries of the report are named by the books themselves, for the
     * reader in front of them — the page is printed, and «Clinical History»
     * in the middle of a Greek one is not the clinic's own books. An entry the
     * describer says nothing about keeps its stored words.
     */
    public function test_the_entries_are_named_for_this_reader(): void
    {
        $this->expectRange('2026-10-01', '2026-10-31', [], [], 2, [
            (object) ['entry_id' => 'E001', 'kind' => 'income', 'entry_date' => '2026-10-20', 'category' => 'services',
                'description' => 'Επίσκεψη 2026-10-20 — Λούνα', 'amount' => '30.00', 'vat_amount' => '0.00',
                'paid_amount' => '0.00', 'status' => 'unpaid', 'owner_id' => null, 'owner' => null,
                'record_id' => 'H001', 'appointment_id' => null, 'batch_id' => null],
            (object) ['entry_id' => 'E002', 'kind' => 'expense', 'entry_date' => '2026-10-02', 'category' => 'rent',
                'description' => 'Ενοίκιο Οκτωβρίου', 'amount' => '400.00', 'vat_amount' => '0.00',
                'paid_amount' => '400.00', 'status' => 'paid', 'owner_id' => null, 'owner' => null,
                'record_id' => null, 'appointment_id' => null, 'batch_id' => null],
        ]);
        $this->ledger->shouldReceive('descriptions')->once()->with(['E001', 'E002'])
            ->andReturn(['E001' => 'Visit 2026-10-20 — Λούνα']);

        $entries = $this->service->report('2026-10-01', '2026-10-31')['entries'];

        $this->assertSame('Visit 2026-10-20 — Λούνα', $entries[0]['description']);
        // The clinic typed this one itself: there is nothing to say over it.
        $this->assertSame('Ενοίκιο Οκτωβρίου', $entries[1]['description']);
    }

    public function test_with_no_range_it_covers_this_calendar_year(): void
    {
        $this->expectRange('2026-01-01', '2026-12-31');

        $report = $this->service->report();

        // January to December of the year we are in, the months still ahead
        // included — the year a clinic's books are kept by, and a report broken
        // down by month would be one bar if it defaulted to one month.
        $this->assertSame('2026-01-01', $report['from']);
        $this->assertSame('2026-12-31', $report['to']);
        $this->assertCount(12, $report['months']);
        $this->assertSame('2026-01', $report['months'][0]['month']);
        $this->assertSame('2026-12', $report['months'][11]['month']);
    }

    public function test_a_range_given_is_kept_and_a_reversed_one_is_swapped(): void
    {
        $this->expectRange('2026-03-01', '2026-04-30');
        $this->assertSame(['2026-03-01', '2026-04-30'],
            [...array_values(array_intersect_key($this->service->report('2026-03-01', '2026-04-30'), ['from' => 1, 'to' => 1]))]);

        $this->expectRange('2026-03-01', '2026-04-30');
        $swapped = $this->service->report('2026-04-30', '2026-03-01');
        $this->assertSame('2026-03-01', $swapped['from']);
        $this->assertSame('2026-04-30', $swapped['to']);
    }

    public function test_a_date_that_does_not_exist_is_ignored(): void
    {
        // '2026-02-30' parses loosely to 2 March; the strict '!Y-m-d' refuses it,
        // so the default end of the range is used instead.
        $this->expectRange('2026-03-01', '2026-12-31');

        $report = $this->service->report('2026-03-01', '2026-02-30');

        $this->assertSame('2026-12-31', $report['to']);
    }

    public function test_the_months_are_filled_in_so_a_chart_has_no_gaps(): void
    {
        $this->expectRange('2026-08-01', '2026-10-31', months: [
            (object) ['month' => '2026-08', 'kind' => 'income', 'gross' => '500.00', 'vat' => '96.77'],
            (object) ['month' => '2026-10', 'kind' => 'income', 'gross' => '300.00', 'vat' => '58.06'],
            (object) ['month' => '2026-10', 'kind' => 'expense', 'gross' => '120.00', 'vat' => '0.00'],
        ]);

        $months = $this->service->report('2026-08-01', '2026-10-31')['months'];

        // Each month carries the VAT inside its gross as well, a month being the
        // period a VAT return is made for.
        $this->assertSame([
            ['month' => '2026-08', 'income_eur' => 500.0, 'income_vat_eur' => 96.77,
                'expense_eur' => 0.0, 'expense_vat_eur' => 0.0],
            // Nothing happened: still a month, and zero all the way across.
            ['month' => '2026-09', 'income_eur' => 0.0, 'income_vat_eur' => 0.0,
                'expense_eur' => 0.0, 'expense_vat_eur' => 0.0],
            ['month' => '2026-10', 'income_eur' => 300.0, 'income_vat_eur' => 58.06,
                'expense_eur' => 120.0, 'expense_vat_eur' => 0.0],
        ], $months);
    }

    /** The dashboard's tile: the whole month the day falls in, in and out and the difference, one query. */
    public function test_the_month_of_a_day_runs_from_its_first_to_its_last(): void
    {
        $this->accounting->shouldReceive('totals')->once()->with('2026-02-01', '2026-02-28')->andReturn([
            (object) ['kind' => 'income', 'gross' => '800.00', 'vat' => '0', 'paid' => '0', 'owed' => '0', 'entries' => 4],
            (object) ['kind' => 'expense', 'gross' => '950.50', 'vat' => '0', 'paid' => '0', 'owed' => '0', 'entries' => 2],
        ]);

        $this->assertSame(['from' => '2026-02-01', 'to' => '2026-02-28', 'income_eur' => 800.0, 'expense_eur' => 950.5,
            'result_eur' => -150.5], $this->service->month('2026-02-14'));
    }

    public function test_both_kinds_are_always_in_the_totals_and_the_result_is_the_difference(): void
    {
        $this->expectRange('2026-10-01', '2026-10-31', totals: [
            (object) ['kind' => 'income', 'gross' => '1000.00', 'vat' => '193.55', 'paid' => '600.00', 'owed' => '400.00', 'entries' => 9],
        ]);

        $report = $this->service->report('2026-10-01', '2026-10-31');

        $this->assertSame(1000.0, $report['income_eur']);
        $this->assertSame(0.0, $report['expense_eur']);       // nothing spent, and the key is still there
        $this->assertSame(1000.0, $report['result_eur']);
        $this->assertSame(193.55, $report['totals']['income']['vat_eur']);
        $this->assertSame(400.0, $report['totals']['income']['owed_eur']);
        $this->assertSame(0, $report['totals']['expense']['entries']);
    }

    public function test_the_net_is_the_gross_without_the_vat_and_the_vat_due_is_the_difference(): void
    {
        $this->expectRange('2026-10-01', '2026-10-31', totals: [
            (object) ['kind' => 'income', 'gross' => '1000.00', 'vat' => '193.55', 'paid' => '600.00', 'owed' => '400.00', 'entries' => 9],
            (object) ['kind' => 'expense', 'gross' => '310.00', 'vat' => '60.00', 'paid' => '310.00', 'owed' => '0.00', 'entries' => 3],
        ]);

        $report = $this->service->report('2026-10-01', '2026-10-31');

        // What the clinic earned and what it spent, the state's share out of both.
        $this->assertSame(806.45, $report['income_net_eur']);
        $this->assertSame(250.0, $report['expense_net_eur']);
        $this->assertSame(690.0, $report['result_eur']);       // gross, which is the money that moved
        $this->assertSame(556.45, $report['result_net_eur']);  // and the same without the VAT
        // The VAT it owes the state: charged less paid, never the two added up.
        $this->assertSame(133.55, $report['vat_due_eur']);
    }

    public function test_more_vat_paid_out_than_charged_is_vat_to_claim_back(): void
    {
        // A quiet month with a big delivery: the figure goes below zero, which is
        // the state owing the clinic and not a loss.
        $this->expectRange('2026-10-01', '2026-10-31', totals: [
            (object) ['kind' => 'income', 'gross' => '100.00', 'vat' => '19.35', 'paid' => '100.00', 'owed' => '0.00', 'entries' => 1],
            (object) ['kind' => 'expense', 'gross' => '500.00', 'vat' => '96.77', 'paid' => '0.00', 'owed' => '500.00', 'entries' => 1],
        ]);

        $this->assertSame(-77.42, $this->service->report('2026-10-01', '2026-10-31')['vat_due_eur']);
    }

    public function test_the_debtors_are_aged_as_of_today(): void
    {
        $this->accounting->shouldReceive('unassignedDebt')->once()->andReturn((object) ['owed' => '15.00', 'entries' => 1]);
        $this->accounting->shouldReceive('debtors')->once()
            // 30, 60 and 90 days before today, which is what AGEING means
            ->with('2026-10-01', '2026-09-01', '2026-08-02')
            ->andReturn([(object) ['owner_id' => 'O001', 'name' => 'Μαρία Παπαδοπούλου', 'phone' => '6912345678',
                'email' => null, 'owed' => '120.00', 'oldest' => '2026-07-15', 'entries' => 2,
                'owed_30' => '20.00', 'owed_60' => '0.00', 'owed_90' => '0.00', 'owed_older' => '100.00']]);

        $debtors = $this->service->debtors();

        $this->assertSame('2026-10-31', $debtors['as_of']);
        $this->assertSame([30, 60, 90], $debtors['ageing']);
        $this->assertSame(120.0, $debtors['debtors'][0]['owed_eur']);
        $this->assertSame(100.0, $debtors['debtors'][0]['owed_older_eur']);
        $this->assertSame('2026-07-15', $debtors['debtors'][0]['oldest']);
        // Income nobody is down as owing still has to be somewhere, or the two
        // reports would not add up to the same money.
        $this->assertSame(15.0, $debtors['unassigned_eur']);
        $this->assertSame(1, $debtors['unassigned_entries']);
    }

    public function test_an_absurd_range_is_pulled_back_rather_than_refused(): void
    {
        // Any Y-m-d is a date, so without a cap this asks for ninety-six thousand
        // months — one row of JSON and one bar of chart each. The end is kept,
        // because the page echoes both dates into its two pickers.
        // It is pulled back from the end that was asked for, not from today:
        // 9999-12 less the 119 months before it.
        $this->expectRange('9990-01-01', '9999-12-31');

        $report = $this->service->report('0001-01-01', '9999-12-31');

        $this->assertCount(AccountingService::MAX_MONTHS, $report['months']);
        $this->assertSame('9990-01-01', $report['from']);
        $this->assertSame('9999-12-31', $report['to']);
    }

    public function test_the_entries_listed_are_capped_and_the_count_says_the_truth(): void
    {
        $this->expectRange('2026-01-01', '2026-12-31', entriesTotal: 4210);

        $report = $this->service->report('2026-01-01', '2026-12-31');

        $this->assertSame(4210, $report['entries_total']);
        $this->assertSame(1000, AccountingService::MAX_ENTRIES);
    }

    /**
     * The dashboard's two money figures: what came in on the day, and what is
     * still owed whatever its date. An expense paid that day is money going
     * the other way and is no part of the takings; a write-off never reaches
     * here at all, the repository leaving it out.
     */
    public function test_the_days_money_is_what_came_in_that_day_and_what_is_still_owed(): void
    {
        $this->accounting->shouldReceive('paymentsByMethod')->once()->with('2026-10-31', '2026-10-31')->andReturn([
            (object) ['kind' => 'income', 'method' => 'cash', 'taken' => '40.00', 'payments' => 2],
            (object) ['kind' => 'income', 'method' => 'card', 'taken' => '55.50', 'payments' => 1],
            (object) ['kind' => 'expense', 'method' => 'cash', 'taken' => '400.00', 'payments' => 1],
        ]);
        $this->accounting->shouldReceive('outstanding')->once()->andReturn([
            (object) ['kind' => 'income', 'owed' => '1570.00', 'entries' => 6],
            // What the clinic itself still owes is somebody else's report.
            (object) ['kind' => 'expense', 'owed' => '200.00', 'entries' => 1],
        ]);

        $this->assertSame(['collected_eur' => 95.5, 'owed_eur' => 1570.0, 'owed_entries' => 6],
            $this->service->dayMoney('2026-10-31'));
    }

    public function test_a_day_with_no_money_in_it_answers_zeros(): void
    {
        $this->accounting->shouldReceive('paymentsByMethod')->once()->with('2026-11-01', '2026-11-01')->andReturn([]);
        $this->accounting->shouldReceive('outstanding')->once()->andReturn([]);

        $this->assertSame(['collected_eur' => 0.0, 'owed_eur' => 0.0, 'owed_entries' => 0],
            $this->service->dayMoney('2026-11-01'));
    }

    /** Every report call the service makes, answered with nothing unless said otherwise. */
    private function expectRange(string $from, string $to, array $totals = [], array $months = [],
        int $entriesTotal = 0, array $entries = []): void
    {
        $this->accounting->shouldReceive('totals')->once()->with($from, $to)->andReturn($totals);
        $this->accounting->shouldReceive('byCategory')->once()->with($from, $to)->andReturn([]);
        $this->accounting->shouldReceive('byMonth')->once()->with($from, $to)->andReturn($months);
        $this->accounting->shouldReceive('paymentsByMethod')->once()->with($from, $to)->andReturn([]);
        $this->accounting->shouldReceive('outstanding')->once()->andReturn([]);
        $this->accounting->shouldReceive('entries')->once()->with($from, $to, AccountingService::MAX_ENTRIES)->andReturn($entries);
        $this->accounting->shouldReceive('countEntries')->once()->with($from, $to)->andReturn($entriesTotal);
    }
}
