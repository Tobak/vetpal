<?php

namespace Tests\Unit\Services;

use App\Repositories\AccountingRepository;
use App\Repositories\RecordRepository;
use App\Services\LedgerService;
use App\Support\Registry;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class LedgerServiceTest extends TestCase
{
    private MockInterface&AccountingRepository $accounting;

    private MockInterface&RecordRepository $records;

    private LedgerService $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->accounting = Mockery::mock(AccountingRepository::class);
        $this->records = Mockery::mock(RecordRepository::class);
        $this->ledger = new LedgerService($this->accounting, $this->records);
    }

    /* ------------------------------------------------------------- the validator */

    public function test_a_category_has_to_belong_to_its_kind(): void
    {
        $this->assertSame([], $this->ledger->rowErrors(['kind' => 'income', 'category' => 'services']));
        $this->assertSame([], $this->ledger->rowErrors(['kind' => 'expense', 'category' => 'rent']));
        $this->assertSame(['«Category» Rent does not belong to income.'],
            $this->ledger->rowErrors(['kind' => 'income', 'category' => 'rent']));
        $this->assertSame(['«Category» Services does not belong to expense.'],
            $this->ledger->rowErrors(['kind' => 'expense', 'category' => 'services']));
        // Nothing to compare: the field rules have already said what is missing.
        $this->assertSame([], $this->ledger->rowErrors([]));
        $this->assertSame([], $this->ledger->rowErrors(['kind' => 'income']));
    }

    public function test_the_kinds_and_their_categories_are_the_registry_enum(): void
    {
        $options = array_keys(Registry::TABLES['ledger_entries']['fields']['category']['options']);

        $this->assertSame(['income', 'expense'], array_keys(LedgerService::CATEGORIES));
        // Every category belongs to exactly one kind, and none is left out.
        $this->assertSame($options, array_merge(...array_values(LedgerService::CATEGORIES)));
    }

    /* --------------------------------------------- what an entry is called */

    /**
     * The one sentence an entry is named by is said in the language it is
     * being read in, from the links the row still holds — so the same books
     * read «Visit 2026-11-03 — Λούνα» and «Επίσκεψη 2026-11-03 — Λούνα»
     * to two readers. The pet's name is the clinic's own data and is never
     * translated.
     */
    public function test_an_entry_is_named_in_the_language_it_is_read_in(): void
    {
        $parts = [
            (object) ['entry_id' => 'E001', 'record_id' => 'H001', 'appointment_id' => null, 'batch_id' => null,
                'visit_date' => '2026-11-03', 'start_time' => null, 'visit_patient' => 'Λούνα',
                'appointment_patient' => null, 'lot_number' => null, 'product' => null],
            (object) ['entry_id' => 'E002', 'record_id' => null, 'appointment_id' => 'A007', 'batch_id' => null,
                'visit_date' => null, 'start_time' => '2026-11-02 11:00:00', 'visit_patient' => null,
                'appointment_patient' => 'Τσάρλι', 'lot_number' => null, 'product' => null],
            (object) ['entry_id' => 'E003', 'record_id' => null, 'appointment_id' => null, 'batch_id' => 'L015',
                'visit_date' => null, 'start_time' => null, 'visit_patient' => null, 'appointment_patient' => null,
                'lot_number' => 'KT9043', 'product' => 'Κεταμίνη 100 mg/ml'],
        ];
        $this->accounting->shouldReceive('entryParts')->times(3)->with(null)->andReturn($parts);

        $this->assertSame([
            'E001' => 'Visit 2026-11-03 — Λούνα',
            'E002' => 'Appointment 2026-11-02 — Τσάρλι',
            'E003' => 'Κεταμίνη 100 mg/ml, lot KT9043',
        ], $this->ledger->descriptions());

        app()->setLocale('el');
        $this->assertSame([
            'E001' => 'Επίσκεψη 2026-11-03 — Λούνα',
            'E002' => 'Ραντεβού 2026-11-02 — Τσάρλι',
            'E003' => 'Κεταμίνη 100 mg/ml, παρτίδα KT9043',
        ], $this->ledger->descriptions());

        app()->setLocale('it');
        $this->assertSame([
            'E001' => 'Visita 2026-11-03 — Λούνα',
            'E002' => 'Appuntamento 2026-11-02 — Τσάρλι',
            'E003' => 'Κεταμίνη 100 mg/ml, lotto KT9043',
        ], $this->ledger->descriptions());
    }

    /**
     * A row with nothing left to name it — the delivery, the visit or the
     * appointment it was about has been tidied away, and the link with it —
     * is not answered for at all, so the words it was written with stand.
     */
    public function test_an_entry_whose_record_is_gone_is_left_with_its_own_words(): void
    {
        $this->accounting->shouldReceive('entryParts')->once()->with(['E004'])->andReturn([
            (object) ['entry_id' => 'E004', 'record_id' => null, 'appointment_id' => null, 'batch_id' => null,
                'visit_date' => null, 'start_time' => null, 'visit_patient' => null, 'appointment_patient' => null,
                'lot_number' => null, 'product' => null],
        ]);

        $this->assertSame([], $this->ledger->descriptions(['E004']));
    }

    /* ------------------------------------------------------------- the rollups */

    public function test_a_batch_cost_becomes_one_expense_dated_by_the_delivery(): void
    {
        $this->records->shouldReceive('find')->once()->with('stock_batches', 'L001')->andReturn(
            ['batch_id' => 'L001', 'product_id' => 'M001', 'lot_number' => 'ABC', 'received_date' => '2026-10-20', 'total_cost' => '120.00']);
        $this->records->shouldReceive('find')->once()->with('products', 'M001')->andReturn(['name' => 'Rabies vaccine']);
        $this->accounting->shouldReceive('entryFor')->once()->with('batch_id', 'L001')->andReturn(null);
        $this->records->shouldReceive('insertWithNewId')->once()->with('ledger_entries', Mockery::on(fn (array $v) => $v['kind'] === 'expense'
            && $v['category'] === 'materials'
            && $v['amount'] === '120.00'
            && $v['entry_date'] === '2026-10-20'
            && $v['status'] === 'unpaid'
            && $v['paid_amount'] === '0.00'
            && $v['batch_id'] === 'L001'
            && $v['description'] === 'Rabies vaccine, lot ABC'))->andReturn('E001');

        $this->ledger->saved('stock_batches', 'L001', []);
    }

    public function test_clearing_a_batch_cost_deletes_its_expense(): void
    {
        $this->records->shouldReceive('find')->once()->with('stock_batches', 'L001')
            ->andReturn(['batch_id' => 'L001', 'product_id' => 'M001', 'lot_number' => 'ABC', 'received_date' => null, 'total_cost' => null]);
        $this->accounting->shouldReceive('entryFor')->once()->with('batch_id', 'L001')
            ->andReturn((object) ['entry_id' => 'E001', 'amount' => '120.00', 'paid_amount' => '0.00', 'status' => 'unpaid']);
        $this->records->shouldReceive('delete')->once()->with('ledger_entries', 'E001')->andReturn(1);

        $this->ledger->saved('stock_batches', 'L001', []);
    }

    public function test_a_charge_rolls_its_visit_up_into_one_income_entry(): void
    {
        $this->records->shouldReceive('find')->once()->with('charges', 'G001')
            ->andReturn(['charge_id' => 'G001', 'record_id' => 'H001', 'appointment_id' => null]);
        $this->accounting->shouldReceive('chargeTotals')->once()->with('record_id', 'H001')
            ->andReturn((object) ['gross' => '60.00', 'vat' => '11.61', 'charged' => 2]);
        $this->records->shouldReceive('find')->once()->with('clinical_history', 'H001')
            ->andReturn(['record_id' => 'H001', 'patient_id' => 'P001', 'visit_date' => '2026-10-25']);
        $this->records->shouldReceive('find')->once()->with('patients', 'P001')
            ->andReturn(['patient_id' => 'P001', 'name' => 'Λούνα', 'owner_id' => 'O001']);
        $this->accounting->shouldReceive('entryFor')->once()->with('record_id', 'H001')->andReturn(null);
        $this->records->shouldReceive('insertWithNewId')->once()->with('ledger_entries', Mockery::on(fn (array $v) => $v['kind'] === 'income'
            && $v['category'] === 'services'
            && $v['amount'] === '60.00'
            && $v['vat_amount'] === '11.61'
            && $v['owner_id'] === 'O001'
            && $v['entry_date'] === '2026-10-25'
            && str_contains($v['description'], 'Λούνα')))->andReturn('E001');

        $this->ledger->saved('charges', 'G001', []);
    }

    /** The case the Registry's 'ledger' flag exists for. */
    public function test_a_charge_moved_to_another_visit_works_both_out(): void
    {
        $this->records->shouldReceive('find')->once()->with('charges', 'G001')
            ->andReturn(['charge_id' => 'G001', 'record_id' => 'H002', 'appointment_id' => null]);
        foreach (['H002' => '30.00', 'H001' => '20.00'] as $visit => $gross) {
            $this->accounting->shouldReceive('chargeTotals')->once()->with('record_id', $visit)
                ->andReturn((object) ['gross' => $gross, 'vat' => '0.00', 'charged' => 1]);
            $this->records->shouldReceive('find')->once()->with('clinical_history', $visit)
                ->andReturn(['record_id' => $visit, 'patient_id' => 'P001', 'visit_date' => '2026-10-25']);
            $this->accounting->shouldReceive('entryFor')->once()->with('record_id', $visit)
                ->andReturn((object) ['entry_id' => 'E'.$visit, 'amount' => '50.00', 'paid_amount' => '0.00', 'status' => 'unpaid']);
            $this->records->shouldReceive('update')->once()
                ->with('ledger_entries', 'E'.$visit, Mockery::on(fn (array $v) => $v['amount'] === $gross));
        }
        $this->records->shouldReceive('find')->twice()->with('patients', 'P001')
            ->andReturn(['patient_id' => 'P001', 'name' => 'Λούνα', 'owner_id' => 'O001']);

        $this->ledger->saved('charges', 'G001', ['charge_id' => 'G001', 'record_id' => 'H001', 'appointment_id' => null]);
    }

    public function test_the_last_charge_off_a_bill_nothing_was_paid_against_takes_the_entry(): void
    {
        $this->accounting->shouldReceive('chargeTotals')->once()->with('record_id', 'H001')
            ->andReturn((object) ['gross' => '0.00', 'vat' => '0.00', 'charged' => 0]);
        $this->records->shouldReceive('find')->once()->with('clinical_history', 'H001')
            ->andReturn(['record_id' => 'H001', 'patient_id' => 'P001', 'visit_date' => '2026-10-25']);
        $this->accounting->shouldReceive('entryFor')->once()->with('record_id', 'H001')
            ->andReturn((object) ['entry_id' => 'E001', 'amount' => '30.00', 'paid_amount' => '0.00', 'status' => 'unpaid']);
        $this->records->shouldReceive('delete')->once()->with('ledger_entries', 'E001')->andReturn(1);

        $this->ledger->deleted('charges', ['charge_id' => 'G001', 'record_id' => 'H001', 'appointment_id' => null]);
    }

    /**
     * An entry paid against survives its last charge — brought down to what was
     * actually paid, so no income is reported that nobody is charged for.
     */
    public function test_an_entry_already_paid_against_survives_its_last_charge(): void
    {
        $this->accounting->shouldReceive('chargeTotals')->once()->with('record_id', 'H001')
            ->andReturn((object) ['gross' => '0.00', 'vat' => '0.00', 'charged' => 0]);
        $this->records->shouldReceive('find')->once()->with('clinical_history', 'H001')
            ->andReturn(['record_id' => 'H001', 'patient_id' => 'P001', 'visit_date' => '2026-10-25']);
        $this->accounting->shouldReceive('entryFor')->once()->with('record_id', 'H001')
            ->andReturn((object) ['entry_id' => 'E001', 'amount' => '100.00', 'paid_amount' => '20.00', 'status' => 'partly']);
        $this->records->shouldReceive('update')->once()->with('ledger_entries', 'E001',
            ['amount' => '20.00', 'vat_amount' => '0.00', 'status' => 'paid']);
        $this->records->shouldNotReceive('delete');

        $this->ledger->deleted('charges', ['charge_id' => 'G001', 'record_id' => 'H001', 'appointment_id' => null]);
    }

    public function test_a_batch_costing_nothing_is_no_expense(): void
    {
        $this->records->shouldReceive('find')->once()->with('stock_batches', 'L001')
            ->andReturn(['batch_id' => 'L001', 'product_id' => 'M001', 'lot_number' => 'ABC',
                'received_date' => '2026-10-20', 'total_cost' => '0.00']);
        $this->accounting->shouldReceive('entryFor')->once()->with('batch_id', 'L001')->andReturn(null);
        $this->records->shouldNotReceive('insertWithNewId');

        $this->ledger->saved('stock_batches', 'L001', []);
    }

    public function test_what_has_been_paid_decides_the_status(): void
    {
        $written = [];
        // [paid so far, the bill]
        foreach ([['0', '100.00'], ['40.00', '100.00'], ['100.00', '100.00'],
            ['150.00', '100.00'],   // a deposit over the bill
            ['99.99', '100.00'],    // a cent short of it
        ] as [$paid, $amount]) {
            $accounting = Mockery::mock(AccountingRepository::class);
            $records = Mockery::mock(RecordRepository::class);
            $records->shouldReceive('find')->once()->with('payments', 'K001')
                ->andReturn(['payment_id' => 'K001', 'entry_id' => 'E001']);
            $records->shouldReceive('find')->once()->with('ledger_entries', 'E001')
                ->andReturn(['entry_id' => 'E001', 'amount' => $amount]);
            $accounting->shouldReceive('paidTotal')->once()->with('E001')->andReturn($paid);
            $records->shouldReceive('update')->once()
                ->with('ledger_entries', 'E001', Mockery::on(function (array $values) use (&$written) {
                    $written[] = $values;

                    return true;
                }));

            (new LedgerService($accounting, $records))->saved('payments', 'K001', []);
        }

        $this->assertSame([
            ['paid_amount' => '0.00', 'status' => 'unpaid'],
            ['paid_amount' => '40.00', 'status' => 'partly'],
            ['paid_amount' => '100.00', 'status' => 'paid'],
            ['paid_amount' => '150.00', 'status' => 'paid'],    // a deposit settles it
            ['paid_amount' => '99.99', 'status' => 'partly'],   // a cent short does not
        ], $written);
    }

    public function test_a_payment_moved_to_another_entry_is_counted_off_both(): void
    {
        $this->records->shouldReceive('find')->once()->with('payments', 'K001')
            ->andReturn(['payment_id' => 'K001', 'entry_id' => 'E002']);
        foreach (['E002', 'E001'] as $entry) {
            $this->records->shouldReceive('find')->once()->with('ledger_entries', $entry)
                ->andReturn(['entry_id' => $entry, 'amount' => '100.00']);
            $this->accounting->shouldReceive('paidTotal')->once()->with($entry)->andReturn('0');
            $this->records->shouldReceive('update')->once()->with('ledger_entries', $entry,
                ['paid_amount' => '0.00', 'status' => 'unpaid']);
        }

        $this->ledger->saved('payments', 'K001', ['payment_id' => 'K001', 'entry_id' => 'E001']);
    }

    public function test_a_row_that_has_gone_is_left_alone(): void
    {
        $this->records->shouldReceive('find')->once()->with('charges', 'G001')->andReturn(null);
        $this->records->shouldNotReceive('insertWithNewId');

        $this->ledger->saved('charges', 'G001', []);
    }

    public function test_a_payment_whose_entry_went_with_it_is_left_alone(): void
    {
        $this->records->shouldReceive('find')->once()->with('ledger_entries', 'E001')->andReturn(null);
        $this->records->shouldNotReceive('update');

        $this->ledger->deleted('payments', ['payment_id' => 'K001', 'entry_id' => 'E001']);
    }

    /** A deleted batch keeps its expense: the money went out whatever became of the record. */
    public function test_a_deleted_batch_leaves_the_books_alone(): void
    {
        $this->accounting->shouldNotReceive('entryFor');
        $this->records->shouldNotReceive('delete');

        $this->ledger->deleted('stock_batches', ['batch_id' => 'L001', 'total_cost' => '120.00']);
    }
}
