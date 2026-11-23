<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Repositories\RecordRepository;
use App\Services\RecordService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The books keeping themselves, driven through RecordService as the API does,
 * so the events really fire and App\Listeners\AdjustLedger really runs — the
 * rollups are worth nothing if the wiring is only tested with a mock.
 */
class LedgerServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private RecordService $records;

    private object $patient;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-31 09:00:00');
        $this->seedClinic();
        $this->records = app(RecordService::class);
        $this->patient = $this->makePatient();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /* --------------------------------------------------- expenses from batches */

    public function test_a_batch_with_a_cost_becomes_one_owed_expense(): void
    {
        $this->receiveBatch('120.00');

        $entry = $this->entry();
        $this->assertSame('expense', $entry->kind);
        $this->assertSame('materials', $entry->category);
        $this->assertSame('120.00', $entry->amount);
        $this->assertSame('0.00', $entry->paid_amount);
        $this->assertSame('unpaid', $entry->status);
        $this->assertSame('2026-10-20', $entry->entry_date);   // the day it was received
        $this->assertStringContainsString('L001', $entry->description);
    }

    public function test_changing_what_a_batch_cost_moves_the_expense_rather_than_adding_one(): void
    {
        $batch = $this->receiveBatch('120.00');

        // The override goes first: array union keeps the left side's key.
        $this->records->update('stock_batches', $batch->batch_id, ['total_cost' => '150.50'] + (array) $batch);

        $this->assertSame(1, Tenant::table('ledger_entries')->count());
        $this->assertSame('150.50', $this->entry()->amount);
    }

    public function test_clearing_what_a_batch_cost_takes_the_expense_away(): void
    {
        $batch = $this->receiveBatch('120.00');

        $this->records->update('stock_batches', $batch->batch_id, ['total_cost' => ''] + (array) $batch);

        $this->assertSame(0, Tenant::table('ledger_entries')->count());
    }

    public function test_a_batch_with_no_cost_makes_no_entry(): void
    {
        $this->receiveBatch(null);

        $this->assertSame(0, Tenant::table('ledger_entries')->count());
    }

    public function test_deleting_the_batch_leaves_the_expense_standing(): void
    {
        $batch = $this->receiveBatch('120.00');

        $this->records->delete('stock_batches', $batch->batch_id);

        // The expense happened; only the link to the delivery goes.
        $entry = $this->entry();
        $this->assertSame('120.00', $entry->amount);
        $this->assertNull($entry->batch_id);
    }

    /* ----------------------------------------------------- income from charges */

    public function test_the_charges_of_a_visit_become_one_income_entry_owed_by_its_owner(): void
    {
        $visit = $this->visit();
        $service = $this->priceList('Examination', '30.00', 24);

        $this->charge(['record_id' => $visit->record_id, 'service_id' => $service->service_id,
            'description' => 'Examination', 'quantity' => 2, 'price' => '30.00', 'vat_rate' => 24]);

        $entry = $this->entry();
        $this->assertSame('income', $entry->kind);
        $this->assertSame('services', $entry->category);
        $this->assertSame('60.00', $entry->amount);
        $this->assertSame('11.61', $entry->vat_amount);     // 2 × round(30 × 24/124, 2)
        $this->assertSame('unpaid', $entry->status);
        $this->assertSame($this->patient->owner_id, $entry->owner_id);
        $this->assertSame($visit->record_id, $entry->record_id);
        $this->assertStringContainsString('Λούνα', $entry->description);
    }

    /**
     * The entry says what it is about in the words the card's own links use
     * — «Επίσκεψη» and «Ραντεβού», not the visits table's name — and in
     * the language it is written in: the column is the fallback for an entry
     * whose own record has since been tidied away.
     */
    public function test_the_entry_is_named_by_the_word_the_card_uses_for_it(): void
    {
        $this->app->setLocale('el');
        $visit = $this->visit();
        $appointment = $this->create('appointments', ['patient_id' => $this->patient->patient_id,
            'start_time' => '2026-10-28 10:00:00', 'status' => 'completed']);

        $this->charge(['record_id' => $visit->record_id, 'description' => 'Examination', 'price' => '30.00']);
        $this->charge(['appointment_id' => $appointment->appointment_id, 'description' => 'Nail clip', 'price' => '10.00']);

        $said = Tenant::table('ledger_entries')->orderBy('entry_id')->pluck('description')->all();
        $this->assertSame([
            'Επίσκεψη '.$visit->visit_date.' — Λούνα',
            'Ραντεβού 2026-10-28 — Λούνα',
        ], $said);
    }

    /**
     * Every way the app reads an entry names it in the reader's own language —
     * the list, the card, the box a payment picks an entry from and the name a
     * payment's own row shows for it — although the column holds one
     * language's words (the Registry's 'describer' on 'ledger_entries', asked
     * by App\Services\RecordService on each of those four reads).
     */
    public function test_the_books_are_read_in_the_readers_own_language(): void
    {
        $this->app->setLocale('en');
        $visit = $this->visit('2026-10-25');
        $this->charge(['record_id' => $visit->record_id, 'description' => 'Examination', 'price' => '30.00']);
        $entry = $this->entry();
        $this->assertSame('Visit 2026-10-25 — Λούνα', $entry->description);

        $this->app->setLocale('el');
        $said = 'Επίσκεψη 2026-10-25 — Λούνα';
        // A reader of its own: RecordService is scoped and caches a dropdown's
        // labels for the request, which is one language long.
        $reader = new RecordService(app(RecordRepository::class));
        $list = $reader->list('ledger_entries', ['filters' => [], 'q' => '', 'sort' => 'entry_date', 'dir' => 'desc'], 0, 25);
        $this->assertSame($said, $list['data'][0]['description']);
        $this->assertSame($said, $reader->show('ledger_entries', (string) $entry->entry_id)['data']['description']);
        $this->assertSame([$said], array_column($reader->options('ledger_entries'), 'label'));
        $this->assertSame([$entry->entry_id => $said], $reader->labelsOf('ledger_entries', [(string) $entry->entry_id]));

        // The column itself is untouched: it is what a list searches and sorts
        // by, and what an entry with nothing left to name it is left saying.
        $this->assertSame('Visit 2026-10-25 — Λούνα', $this->reload((string) $entry->entry_id)->description);
    }

    /**
     * And when the visit is gone the words it was written with are all it has:
     * the link is cleared (ON DELETE SET NULL), so there is nothing to name it
     * from and nothing is said over it.
     */
    public function test_an_entry_whose_visit_is_gone_keeps_the_words_it_was_written_with(): void
    {
        $this->app->setLocale('en');
        $visit = $this->visit('2026-10-25');
        $this->charge(['record_id' => $visit->record_id, 'description' => 'Examination', 'price' => '30.00']);
        $id = (string) $this->entry()->entry_id;
        $this->records->delete('clinical_history', (string) $visit->record_id);

        $this->app->setLocale('el');
        $reader = new RecordService(app(RecordRepository::class));
        $this->assertNull($this->reload($id)->record_id);
        $this->assertSame('Visit 2026-10-25 — Λούνα', $reader->show('ledger_entries', $id)['data']['description']);
    }

    public function test_a_second_charge_adds_to_the_same_entry(): void
    {
        $visit = $this->visit();
        $this->charge(['record_id' => $visit->record_id, 'description' => 'Examination', 'price' => '30.00']);
        $this->charge(['record_id' => $visit->record_id, 'description' => 'Vaccine', 'price' => '18.50']);

        $this->assertSame(1, Tenant::table('ledger_entries')->count());
        $this->assertSame('48.50', $this->entry()->amount);
    }

    public function test_a_discount_on_a_line_is_taken_off_the_entry_and_changing_it_moves_the_entry(): void
    {
        $visit = $this->visit();
        $this->charge(['record_id' => $visit->record_id, 'description' => 'Examination', 'price' => '30.00']);
        $vaccine = $this->charge(['record_id' => $visit->record_id, 'description' => 'Vaccine', 'price' => '20.00',
            'quantity' => 2, 'discount' => 25]);

        $this->assertSame('60.00', $this->entry()->amount); // 30 + 40 less a quarter

        $this->records->update('charges', $vaccine['id'], ['record_id' => $visit->record_id,
            'description' => 'Vaccine', 'quantity' => 2, 'price' => '20.00', 'discount' => 0]);
        $this->assertSame('70.00', $this->entry()->amount);
    }

    public function test_a_discount_over_a_hundred_percent_is_refused(): void
    {
        $visit = $this->visit();

        $this->expectException(RecordException::class);
        $this->charge(['record_id' => $visit->record_id, 'description' => 'Vaccine', 'price' => '20.00', 'discount' => 101]);
    }

    public function test_an_appointment_can_be_billed_too(): void
    {
        $appointment = $this->create('appointments', ['patient_id' => $this->patient->patient_id,
            'start_time' => '2026-10-28 10:00:00', 'status' => 'completed']);

        $this->charge(['appointment_id' => $appointment->appointment_id, 'description' => 'Nail clip', 'price' => '10.00']);

        $entry = $this->entry();
        $this->assertSame('10.00', $entry->amount);
        $this->assertSame($appointment->appointment_id, $entry->appointment_id);
        $this->assertSame('2026-10-28', $entry->entry_date);
        $this->assertNull($entry->record_id);
    }

    public function test_taking_the_last_charge_off_takes_the_entry_with_it(): void
    {
        $visit = $this->visit();
        $charge = $this->charge(['record_id' => $visit->record_id, 'description' => 'Examination', 'price' => '30.00']);

        $this->records->delete('charges', $charge['id']);

        $this->assertSame(0, Tenant::table('ledger_entries')->count());
    }

    public function test_an_entry_something_has_been_paid_against_is_kept_when_its_last_charge_goes(): void
    {
        $visit = $this->visit();
        $charge = $this->charge(['record_id' => $visit->record_id, 'description' => 'Examination', 'price' => '30.00']);
        $this->pay($this->entry()->entry_id, '30.00');

        $this->records->delete('charges', $charge['id']);

        // Money that came in is not unsaid by deleting the line it was for.
        $entry = $this->entry();
        $this->assertSame('30.00', $entry->paid_amount);
        $this->assertSame('30.00', $entry->amount);
        $this->assertSame('paid', $entry->status);
    }

    /**
     * …and it is brought down to what was actually paid, or the books would go
     * on reporting income nobody is charged for and the owner would owe the
     * difference with nothing behind it.
     */
    public function test_a_part_paid_bill_whose_lines_all_go_is_brought_down_to_what_was_paid(): void
    {
        $visit = $this->visit();
        $charge = $this->charge(['record_id' => $visit->record_id, 'description' => 'Examination', 'price' => '100.00']);
        $this->pay($this->entry()->entry_id, '20.00');

        $this->records->delete('charges', $charge['id']);

        $entry = $this->entry();
        $this->assertSame('20.00', $entry->amount);
        $this->assertSame('20.00', $entry->paid_amount);
        $this->assertSame('0.00', $entry->vat_amount);
        $this->assertSame('paid', $entry->status);
    }

    public function test_a_batch_costing_nothing_makes_no_expense(): void
    {
        // The hint says clearing the cost takes the expense away; a reader may
        // well clear it by typing a 0, and a free delivery is not an expense.
        $batch = $this->receiveBatch('120.00');
        $this->assertSame(1, Tenant::table('ledger_entries')->count());

        $this->records->update('stock_batches', $batch->batch_id, ['total_cost' => '0'] + (array) $batch);

        $this->assertSame(0, Tenant::table('ledger_entries')->count());
    }

    public function test_a_charge_moved_to_another_visit_is_worked_out_on_both(): void
    {
        [$first, $second] = [$this->visit('2026-10-20'), $this->visit('2026-10-21')];
        $charge = $this->charge(['record_id' => $first->record_id, 'description' => 'Examination', 'price' => '30.00']);
        $this->charge(['record_id' => $first->record_id, 'description' => 'Vaccine', 'price' => '20.00']);

        $this->records->update('charges', $charge['id'], ['record_id' => $second->record_id,
            'description' => 'Examination', 'quantity' => 1, 'price' => '30.00']);

        // This is the case the Registry's 'ledger' flag exists for: without the
        // stored row the entry it came from would still say 50.00.
        $this->assertSame('20.00', $this->entryFor('record_id', $first->record_id)->amount);
        $this->assertSame('30.00', $this->entryFor('record_id', $second->record_id)->amount);
    }

    /* ------------------------------------------------------------ the payments */

    public function test_a_part_payment_leaves_the_entry_partly_paid(): void
    {
        $entry = $this->billedVisit('100.00');

        $this->pay($entry->entry_id, '40.00');

        $entry = $this->entry();
        $this->assertSame('40.00', $entry->paid_amount);
        $this->assertSame('partly', $entry->status);
    }

    public function test_paying_the_rest_settles_it(): void
    {
        $entry = $this->billedVisit('100.00');
        $this->pay($entry->entry_id, '40.00');

        $this->pay($entry->entry_id, '60.00');

        $entry = $this->entry();
        $this->assertSame('100.00', $entry->paid_amount);
        $this->assertSame('paid', $entry->status);
    }

    public function test_a_deposit_larger_than_the_bill_is_allowed_and_settles_it(): void
    {
        $entry = $this->billedVisit('100.00');

        $this->pay($entry->entry_id, '150.00');

        $entry = $this->entry();
        $this->assertSame('150.00', $entry->paid_amount);
        $this->assertSame('paid', $entry->status);
    }

    public function test_deleting_a_payment_puts_the_entry_back_to_being_owed(): void
    {
        $entry = $this->billedVisit('100.00');
        $payment = $this->pay($entry->entry_id, '100.00');

        $this->records->delete('payments', $payment['id']);

        $entry = $this->entry();
        $this->assertSame('0.00', $entry->paid_amount);
        $this->assertSame('unpaid', $entry->status);
    }

    public function test_a_payment_moved_to_another_entry_is_counted_off_both(): void
    {
        $first = $this->billedVisit('100.00', '2026-10-20');
        $second = $this->billedVisit('80.00', '2026-10-21');
        $payment = $this->pay($first->entry_id, '50.00');

        $this->records->update('payments', $payment['id'],
            ['entry_id' => $second->entry_id, 'paid_on' => '2026-10-22', 'amount' => '50.00', 'method' => 'cash']);

        $this->assertSame('0.00', $this->reload($first->entry_id)->paid_amount);
        $this->assertSame('unpaid', $this->reload($first->entry_id)->status);
        $this->assertSame('50.00', $this->reload($second->entry_id)->paid_amount);
        $this->assertSame('partly', $this->reload($second->entry_id)->status);
    }

    public function test_a_bigger_bill_unsettles_an_entry_that_was_paid(): void
    {
        $visit = $this->visit();
        $this->charge(['record_id' => $visit->record_id, 'description' => 'Examination', 'price' => '30.00']);
        $this->pay($this->entry()->entry_id, '30.00');
        $this->assertSame('paid', $this->entry()->status);

        $this->charge(['record_id' => $visit->record_id, 'description' => 'Vaccine', 'price' => '20.00']);

        $entry = $this->entry();
        $this->assertSame('50.00', $entry->amount);
        $this->assertSame('30.00', $entry->paid_amount);
        $this->assertSame('partly', $entry->status);
    }

    /* ------------------------------------------------------------ typed by hand */

    public function test_a_manual_entry_is_left_alone(): void
    {
        $this->records->create('ledger_entries', ['kind' => 'expense', 'entry_date' => '2026-10-15',
            'category' => 'rent', 'description' => 'October rent', 'amount' => '400.00']);

        $entry = $this->entry();
        $this->assertSame('400.00', $entry->amount);
        $this->assertNull($entry->batch_id);
        $this->assertNull($entry->record_id);
    }

    /**
     * An entry typed by hand is owed until it is paid, whatever the request
     * says: the paid amount and the status are the books' own (the Registry's
     * `readonly`), and a payment is the only thing that moves them.
     */
    public function test_an_entry_is_owed_until_a_payment_says_otherwise(): void
    {
        $made = $this->records->create('ledger_entries', ['kind' => 'expense', 'entry_date' => '2026-10-15',
            'category' => 'rent', 'description' => 'October rent', 'amount' => '400.00',
            'status' => 'paid', 'paid_amount' => '400.00']);

        $entry = $this->entry();
        $this->assertSame('0.00', $entry->paid_amount);
        $this->assertSame('unpaid', $entry->status);

        // Said with a payment instead, which is the one way of saying it.
        $this->pay((string) $entry->entry_id, '400.00');
        $this->assertSame('400.00', $this->entry()->paid_amount);
        $this->assertSame('paid', $this->entry()->status);

        // And typing over them again is refused the same way, the entry keeping what it has.
        $this->records->update('ledger_entries', $made['id'], ['kind' => 'expense', 'entry_date' => '2026-10-15',
            'category' => 'rent', 'description' => 'October rent', 'amount' => '400.00',
            'status' => 'unpaid', 'paid_amount' => '0.00']);
        $this->assertSame('400.00', $this->entry()->paid_amount);
        $this->assertSame('paid', $this->entry()->status);
    }

    public function test_a_category_of_the_other_kind_is_refused(): void
    {
        $this->expectExceptionMessageMatches('/Rent/');
        $this->records->create('ledger_entries', ['kind' => 'income', 'entry_date' => '2026-10-15',
            'category' => 'rent', 'description' => 'Wrong', 'amount' => '10.00', 'status' => 'unpaid']);
    }

    public function test_another_clinic_never_sees_these_books(): void
    {
        $this->billedVisit('100.00');
        $other = $this->otherClinic();

        $this->assertSame(0, Tenant::act($other->id, fn () => Tenant::table('ledger_entries')->count()));
    }

    /* ------------------------------------------------------------------ helpers */

    private function receiveBatch(?string $cost): object
    {
        $product = $this->create('products', ['name' => 'Rabies vaccine', 'category' => 'vaccine', 'stock' => 0]);
        $created = $this->records->create('stock_batches', ['product_id' => $product->product_id, 'lot_number' => 'L001',
            'received_date' => '2026-10-20', 'received_quantity' => 10] + ($cost === null ? [] : ['total_cost' => $cost]));

        return (object) $created['data'];
    }

    private function priceList(string $name, string $price, int $vat): object
    {
        return (object) $this->records->create('services', ['name' => $name, 'price' => $price, 'vat_rate' => $vat])['data'];
    }

    private function visit(string $date = '2026-10-25'): object
    {
        return $this->create('clinical_history', ['patient_id' => $this->patient->patient_id, 'visit_date' => $date]);
    }

    /** @return array{id: string, data: array} */
    private function charge(array $data): array
    {
        return $this->records->create('charges', $data + ['quantity' => 1, 'vat_rate' => 0]);
    }

    /** @return array{id: string, data: array} */
    private function pay(string $entryId, string $amount): array
    {
        return $this->records->create('payments',
            ['entry_id' => $entryId, 'paid_on' => '2026-10-30', 'amount' => $amount, 'method' => 'cash']);
    }

    /** A visit billed a round amount, and its entry. */
    private function billedVisit(string $price, string $date = '2026-10-25'): object
    {
        $visit = $this->visit($date);
        $this->charge(['record_id' => $visit->record_id, 'description' => 'Examination', 'price' => $price]);

        return $this->entryFor('record_id', $visit->record_id);
    }

    private function entry(): object
    {
        return Tenant::table('ledger_entries')->orderBy('entry_id')->first();
    }

    private function entryFor(string $column, string $id): object
    {
        return Tenant::table('ledger_entries')->where($column, $id)->first();
    }

    private function reload(string $entryId): object
    {
        return Tenant::table('ledger_entries')->where('entry_id', $entryId)->first();
    }
}
