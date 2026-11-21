<?php

namespace Tests\Feature\Services;

use App\Services\AccountingService;
use App\Services\RecordService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** The reports over real records, with real sums. */
class AccountingServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private AccountingService $service;

    private RecordService $records;

    private object $patient;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-31 09:00:00');
        $this->seedClinic();
        $this->service = app(AccountingService::class);
        $this->records = app(RecordService::class);
        $this->patient = $this->makePatient();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_adds_the_books_up_by_kind_month_and_category(): void
    {
        $this->entry('income', 'services', '2026-09-15', '200.00', vat: '39.00');
        $this->entry('income', 'products', '2026-10-05', '50.00');
        $this->entry('expense', 'rent', '2026-10-01', '400.00');
        $this->entry('expense', 'materials', '2026-10-02', '120.50', vat: '23.32');

        $report = $this->service->report('2026-09-01', '2026-10-31');

        $this->assertSame(250.0, $report['income_eur']);
        $this->assertSame(520.5, $report['expense_eur']);
        $this->assertSame(-270.5, $report['result_eur']);
        $this->assertSame(39.0, $report['totals']['income']['vat_eur']);
        // The gross without the state's share, both ways, and what is owed of it.
        $this->assertSame(211.0, $report['income_net_eur']);
        $this->assertSame(497.18, $report['expense_net_eur']);
        $this->assertSame(-286.18, $report['result_net_eur']);
        $this->assertSame(15.68, $report['vat_due_eur']);
        $this->assertSame([
            ['month' => '2026-09', 'income_eur' => 200.0, 'income_vat_eur' => 39.0,
                'expense_eur' => 0.0, 'expense_vat_eur' => 0.0],
            ['month' => '2026-10', 'income_eur' => 50.0, 'income_vat_eur' => 0.0,
                'expense_eur' => 520.5, 'expense_vat_eur' => 23.32],
        ], $report['months']);
        // Biggest category first, per kind, each with the VAT in it and what is
        // left — the rent carries none, so its net is the whole of it.
        $this->assertSame(['income' => 'services', 'expense' => 'rent'], [
            'income' => $report['categories'][0]['category'],
            'expense' => $report['categories'][2]['category'],
        ]);
        $this->assertSame(['gross_eur' => 200.0, 'vat_eur' => 39.0, 'net_eur' => 161.0],
            array_intersect_key($report['categories'][0], ['gross_eur' => 1, 'vat_eur' => 1, 'net_eur' => 1]));
        $this->assertSame(['gross_eur' => 400.0, 'vat_eur' => 0.0, 'net_eur' => 400.0],
            array_intersect_key($report['categories'][2], ['gross_eur' => 1, 'vat_eur' => 1, 'net_eur' => 1]));
        $this->assertSame(4, $report['entries_total']);
    }

    /** The month a day is in, and nothing of the months either side. */
    public function test_the_month_adds_up_that_month_alone(): void
    {
        $this->entry('income', 'services', '2026-09-30', '999.00');
        $this->entry('income', 'services', '2026-10-01', '200.00');
        $this->entry('expense', 'rent', '2026-10-31', '50.00');
        $this->entry('expense', 'rent', '2026-11-01', '999.00');

        $this->assertSame(['from' => '2026-10-01', 'to' => '2026-10-31', 'income_eur' => 200.0, 'expense_eur' => 50.0,
            'result_eur' => 150.0], $this->service->month('2026-10-17'));
    }

    public function test_a_date_outside_the_range_is_left_out(): void
    {
        $this->entry('income', 'services', '2026-08-31', '999.00');
        $this->entry('income', 'services', '2026-09-01', '10.00');

        $report = $this->service->report('2026-09-01', '2026-09-30');

        $this->assertSame(10.0, $report['income_eur']);
    }

    public function test_what_is_owed_comes_from_the_amounts_not_the_status_column(): void
    {
        $entry = $this->entry('income', 'services', '2026-10-10', '100.00');
        $this->pay($entry['id'], '30.00');
        // Someone types the status over by hand; the report must not believe it.
        // The stored row is read back first, so the part payment is kept.
        $stored = (array) Tenant::table('ledger_entries')->where('entry_id', $entry['id'])->first();
        $this->records->update('ledger_entries', $entry['id'], ['status' => 'paid'] + $stored);

        $report = $this->service->report('2026-10-01', '2026-10-31');

        $this->assertSame(70.0, $report['outstanding']['income']['owed_eur']);
        $this->assertSame(70.0, $report['entries'][0]['owed_eur']);
    }

    public function test_the_takings_are_split_by_how_they_were_paid_and_a_write_off_is_not_money(): void
    {
        $cash = $this->entry('income', 'services', '2026-10-10', '100.00');
        $card = $this->entry('income', 'services', '2026-10-11', '60.00');
        $bad = $this->entry('income', 'services', '2026-10-12', '40.00');
        $this->pay($cash['id'], '100.00', 'cash');
        $this->pay($card['id'], '60.00', 'card');
        $this->pay($bad['id'], '40.00', 'write_off');

        $taken = $this->service->report('2026-10-01', '2026-10-31')['taken'];

        // MySQL orders an enum column by the order its values were declared in,
        // not alphabetically — so this is cash before card, which is the order
        // the Registry lists them in and the order a clinic reads them in.
        $this->assertSame([
            ['kind' => 'income', 'method' => 'cash', 'taken_eur' => 100.0, 'payments' => 1],
            ['kind' => 'income', 'method' => 'card', 'taken_eur' => 60.0, 'payments' => 1],
        ], $taken);
        // Written off settles the entry all the same.
        $this->assertSame('paid', Tenant::table('ledger_entries')->where('entry_id', $bad['id'])->value('status'));
    }

    public function test_the_debtors_are_oldest_first_with_their_ageing(): void
    {
        $recent = $this->entry('income', 'services', '2026-10-20', '20.00', owner: $this->patient->owner_id);
        $old = $this->entry('income', 'services', '2026-06-30', '100.00', owner: $this->patient->owner_id);
        $this->pay($recent['id'], '5.00');
        $other = $this->create('owners', ['name' => 'Νίκος Γεωργίου', 'phone' => '6977777777']);
        $this->entry('income', 'services', '2026-10-25', '70.00', owner: $other->owner_id);

        $debtors = $this->service->debtors();

        $this->assertCount(2, $debtors['debtors']);
        // Μαρία first: her oldest debt is June, his is October.
        $this->assertSame($this->patient->owner_id, $debtors['debtors'][0]['owner_id']);
        $this->assertSame(115.0, $debtors['debtors'][0]['owed_eur']);   // 100 + (20 - 5)
        $this->assertSame('2026-06-30', $debtors['debtors'][0]['oldest']);
        $this->assertSame(15.0, $debtors['debtors'][0]['owed_30_eur']);
        $this->assertSame(100.0, $debtors['debtors'][0]['owed_older_eur']);
        $this->assertSame(70.0, $debtors['debtors'][1]['owed_eur']);
        $this->assertSame(0.0, $debtors['unassigned_eur']);
        unset($old);
    }

    public function test_a_settled_bill_and_an_expense_are_no_debtor(): void
    {
        $paid = $this->entry('income', 'services', '2026-10-10', '100.00', owner: $this->patient->owner_id);
        $this->pay($paid['id'], '100.00');
        $this->entry('expense', 'rent', '2026-10-01', '400.00');

        $this->assertSame([], $this->service->debtors()['debtors']);
    }

    public function test_income_owed_by_nobody_is_counted_on_its_own(): void
    {
        $this->entry('income', 'products', '2026-10-10', '25.00');   // a walk-in, no owner

        $debtors = $this->service->debtors();

        $this->assertSame([], $debtors['debtors']);
        $this->assertSame(25.0, $debtors['unassigned_eur']);
        $this->assertSame(1, $debtors['unassigned_entries']);
    }

    public function test_a_deposit_does_not_eat_into_another_bill(): void
    {
        $over = $this->entry('income', 'services', '2026-10-10', '50.00', owner: $this->patient->owner_id);
        $this->pay($over['id'], '80.00');            // 30 more than the bill
        $this->entry('income', 'services', '2026-10-11', '40.00', owner: $this->patient->owner_id);

        $debtors = $this->service->debtors();

        // The 30 over does not cancel 30 of the other 40.
        $this->assertSame(40.0, $debtors['debtors'][0]['owed_eur']);
    }

    public function test_another_clinics_money_is_in_neither_report(): void
    {
        $this->entry('income', 'services', '2026-10-10', '100.00', owner: $this->patient->owner_id);
        $other = $this->otherClinic();

        Tenant::act($other->id, function () {
            $this->assertSame(0.0, $this->service->report('2026-10-01', '2026-10-31')['income_eur']);
            $this->assertSame([], $this->service->debtors()['debtors']);
        });
    }

    /**
     * The dashboard's two money figures over real payments: what was taken on
     * the day — a write-off and an expense paid the same day being neither —
     * and what is still owed, which has no day about it.
     */
    public function test_the_days_money_counts_what_came_in_and_what_is_still_owed(): void
    {
        $bill = $this->entry('income', 'services', '2026-10-20', '50.00', owner: $this->patient->owner_id);
        $this->pay($bill['id'], '20.00');                                   // 20 of it, on 2026-10-28
        $rent = $this->entry('expense', 'rent', '2026-10-01', '400.00');
        $this->pay($rent['id'], '400.00');                                  // the same day, the other way
        $forgiven = $this->entry('income', 'services', '2026-10-21', '10.00', owner: $this->patient->owner_id);
        $this->pay($forgiven['id'], '10.00', 'write_off');                  // settled without a cent

        $day = $this->service->dayMoney('2026-10-28');

        $this->assertSame(20.0, $day['collected_eur']);
        // 30 left of the bill; the forgiven one owes nothing any more.
        $this->assertSame(30.0, $day['owed_eur']);
        $this->assertSame(1, $day['owed_entries']);

        // Another day took nothing, and owes exactly the same.
        $quiet = $this->service->dayMoney('2026-10-27');
        $this->assertSame(0.0, $quiet['collected_eur']);
        $this->assertSame(30.0, $quiet['owed_eur']);
    }

    /* ------------------------------------------------------------------ helpers */

    /** @return array{id: string, data: array} */
    private function entry(string $kind, string $category, string $date, string $amount,
        string $vat = '0.00', ?string $owner = null): array
    {
        return $this->records->create('ledger_entries', ['kind' => $kind, 'category' => $category,
            'entry_date' => $date, 'description' => "$category $date", 'amount' => $amount,
            'vat_amount' => $vat, 'status' => 'unpaid'] + ($owner === null ? [] : ['owner_id' => $owner]));
    }

    private function pay(string $entryId, string $amount, string $method = 'cash'): void
    {
        $this->records->create('payments',
            ['entry_id' => $entryId, 'paid_on' => '2026-10-28', 'amount' => $amount, 'method' => $method]);
    }
}
