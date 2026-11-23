<?php

namespace Tests\Feature\Repositories;

use App\Repositories\AccountingRepository;
use App\Repositories\RecordRepository;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The sums against the real engine: what the unit test cannot say is whether
 * MySQL and MariaDB both answer DATE_FORMAT, GREATEST and a per-line ROUND the
 * way the reports read them.
 */
class AccountingRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private AccountingRepository $accounting;

    private RecordRepository $records;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->accounting = app(AccountingRepository::class);
        $this->records = app(RecordRepository::class);
    }

    public function test_the_months_are_grouped_the_way_both_engines_can(): void
    {
        $this->entry('income', '2026-09-30', '100.00');
        $this->entry('income', '2026-10-01', '40.00');
        $this->entry('income', '2026-10-31', '60.00');

        $months = $this->accounting->byMonth('2026-09-01', '2026-10-31');

        $this->assertSame(['2026-09', '2026-10'], array_map(fn ($r) => $r->month, $months));
        $this->assertSame(100.0, (float) $months[0]->gross);
        $this->assertSame(100.0, (float) $months[1]->gross);   // 40 + 60, both in October
    }

    public function test_a_deposit_is_clamped_so_it_cannot_cancel_another_debt(): void
    {
        $over = $this->entry('income', '2026-10-10', '50.00');
        $this->records->update('ledger_entries', $over, ['paid_amount' => '80.00', 'status' => 'paid']);
        $this->entry('income', '2026-10-11', '40.00');

        $owed = $this->accounting->outstanding();

        // GREATEST(amount - paid_amount, 0): the 30 over counts as nothing, not as -30.
        $this->assertCount(1, $owed);
        $this->assertSame(40.0, (float) $owed[0]->owed);
    }

    public function test_the_vat_of_a_bill_is_rounded_line_by_line(): void
    {
        $patient = $this->makePatient();
        $visit = $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => '2026-10-25']);
        // 24% inside 10.00 is 1.935…, which rounds to 1.94 a line — 3.88 for two
        // lines, not the 3.87 that rounding one sum of 20.00 would give.
        foreach ([1, 2] as $n) {
            $this->records->insertWithNewId('charges', ['record_id' => $visit->record_id,
                'description' => "Line $n", 'quantity' => 1, 'price' => '10.00', 'vat_rate' => 24]);
        }

        $totals = $this->accounting->chargeTotals('record_id', $visit->record_id);

        $this->assertSame(20.0, (float) $totals->gross);
        $this->assertSame(3.88, (float) $totals->vat);
        $this->assertSame(2, (int) $totals->charged);
    }

    public function test_a_lines_discount_comes_off_it_before_its_vat_is_worked_out(): void
    {
        $patient = $this->makePatient();
        $visit = $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => '2026-10-25']);
        // 3 × 12.35 = 37.05, less 15% = 31.4925 → 31.49; 24% inside that is 6.09.
        $this->records->insertWithNewId('charges', ['record_id' => $visit->record_id,
            'description' => 'Vaccine', 'quantity' => 3, 'price' => '12.35', 'discount' => 15, 'vat_rate' => 24]);
        // No discount: the line whole.
        $this->records->insertWithNewId('charges', ['record_id' => $visit->record_id,
            'description' => 'Exam', 'quantity' => 1, 'price' => '20.00', 'vat_rate' => 0]);

        $totals = $this->accounting->chargeTotals('record_id', $visit->record_id);

        $this->assertSame(51.49, (float) $totals->gross);
        $this->assertSame(6.09, (float) $totals->vat);
    }

    public function test_a_visit_with_nothing_charged_answers_zero_rather_than_null(): void
    {
        $totals = $this->accounting->chargeTotals('record_id', 'H999');

        $this->assertSame(0.0, (float) $totals->gross);
        $this->assertSame(0, (int) $totals->charged);
        $this->assertSame('0', $this->accounting->paidTotal('E999'));
        $this->assertNull($this->accounting->entryFor('batch_id', 'L999'));
    }

    public function test_every_sum_is_this_clinics_alone(): void
    {
        $this->entry('income', '2026-10-10', '100.00');
        $other = $this->otherClinic();
        Tenant::act($other->id, fn () => $this->records->insertWithNewId('ledger_entries',
            ['kind' => 'income', 'entry_date' => '2026-10-10', 'category' => 'products',
                'description' => 'Theirs', 'amount' => '999.00', 'paid_amount' => '0.00', 'status' => 'unpaid']));

        $this->assertSame(100.0, (float) $this->accounting->totals('2026-10-01', '2026-10-31')[0]->gross);
        $this->assertSame(1, $this->accounting->countEntries('2026-10-01', '2026-10-31'));
        $this->assertSame(999.0, Tenant::act($other->id,
            fn () => (float) $this->accounting->totals('2026-10-01', '2026-10-31')[0]->gross));
    }

    private function entry(string $kind, string $date, string $amount): string
    {
        return $this->records->insertWithNewId('ledger_entries', ['kind' => $kind, 'entry_date' => $date,
            'category' => $kind === 'income' ? 'products' : 'rent', 'description' => "x $date",
            'amount' => $amount, 'paid_amount' => '0.00', 'status' => 'unpaid']);
    }
}
