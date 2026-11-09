<?php

namespace Tests\Feature\Http\Controllers\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** The books over the real endpoints, as the app asks for them. */
class AccountingControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private object $patient;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-31 09:00:00');
        $this->seedClinic();
        $this->patient = $this->makePatient();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_visit_billed_from_the_price_list_shows_up_in_both_reports(): void
    {
        $service = $this->api()->postJson('/api/records/services',
            ['name' => 'Εξέταση', 'price' => '30,00', 'vat_rate' => 24])->assertCreated()->json('data');
        $visit = $this->create('clinical_history',
            ['patient_id' => $this->patient->patient_id, 'visit_date' => '2026-10-25']);

        // A comma is a decimal point, as everywhere else in the app.
        $this->api()->postJson('/api/records/charges', ['record_id' => $visit->record_id,
            'service_id' => $service['service_id'], 'description' => 'Εξέταση',
            'quantity' => 2, 'price' => '30,00', 'vat_rate' => 24])->assertCreated();

        $entries = $this->api()->getJson('/api/records/ledger_entries')->assertOk()->json('data');
        $this->assertCount(1, $entries);
        $this->assertSame('60.00', $entries[0]['amount']);
        $this->assertSame('unpaid', $entries[0]['status']);
        $this->assertSame($this->patient->owner_id, $entries[0]['owner_id']);

        $report = $this->api()->getJson('/api/accounting/report?from=2026-10-01&to=2026-10-31')->assertOk()->json();
        // A whole euro figure crosses the wire as an int (json_encode writes 60.0 as 60),
        // so these read loosely; the service's own tests pin the floats exactly.
        $this->assertEquals(60.0, $report['income_eur']);
        $this->assertEquals(0.0, $report['expense_eur']);
        $this->assertEquals(60.0, $report['outstanding']['income']['owed_eur']);
        // The VAT is the part of those 60 that is the state's (24%: 60 × 24/124),
        // so the income itself — what the clinic earned — is what is left, and
        // with nothing spent the whole of that VAT is owed to the state.
        $this->assertEquals(11.61, $report['totals']['income']['vat_eur']);
        $this->assertEquals(48.39, $report['income_net_eur']);
        $this->assertEquals(48.39, $report['result_net_eur']);
        $this->assertEquals(11.61, $report['vat_due_eur']);
        $this->assertEquals(11.61, $report['months'][0]['income_vat_eur']);

        $debtors = $this->api()->getJson('/api/accounting/debtors')->assertOk()->json();
        $this->assertSame('Μαρία Παπαδοπούλου', $debtors['debtors'][0]['name']);
        $this->assertEquals(60.0, $debtors['debtors'][0]['owed_eur']);
        $this->assertEquals(60.0, $debtors['debtors'][0]['owed_30_eur']);

        // Paying half of it, from the entry's own card.
        $this->api()->postJson('/api/records/payments', ['entry_id' => $entries[0]['entry_id'],
            'paid_on' => '2026-10-30', 'amount' => '30', 'method' => 'cash'])->assertCreated();

        $this->assertSame('partly', $this->api()->getJson('/api/records/ledger_entries/'.$entries[0]['entry_id'])
            ->assertOk()->json('data.status'));
        $this->assertEquals(30.0, $this->api()->getJson('/api/accounting/debtors')
            ->assertOk()->json('debtors.0.owed_eur'));
    }

    public function test_a_batch_cost_shows_up_as_an_expense(): void
    {
        $product = $this->create('products', ['name' => 'Εμβόλιο', 'category' => 'vaccine', 'stock' => 0]);

        $this->api()->postJson('/api/records/stock_batches', ['product_id' => $product->product_id,
            'lot_number' => 'L-77', 'received_date' => '2026-10-20', 'received_quantity' => 10,
            'total_cost' => '120,50'])->assertCreated();

        $report = $this->api()->getJson('/api/accounting/report?from=2026-10-01&to=2026-10-31')->assertOk()->json();
        $this->assertSame(120.5, $report['expense_eur']);
        $this->assertSame(-120.5, $report['result_eur']);
        $this->assertSame('materials', $report['categories'][0]['category']);
        // A delivery's invoice names no rate, so the cost carries no VAT and
        // counts whole as what it cost — until the clinic fills one in by hand.
        $this->assertEquals(0.0, $report['totals']['expense']['vat_eur']); // 0 over the wire, as above
        $this->assertSame(-120.5, $report['result_net_eur']);
    }

    public function test_the_report_defaults_to_the_last_twelve_months(): void
    {
        $report = $this->api()->getJson('/api/accounting/report')->assertOk()->json();

        $this->assertSame('2025-11-01', $report['from']);
        $this->assertSame('2026-10-31', $report['to']);
        $this->assertCount(12, $report['months']);
    }

    public function test_a_list_can_be_asked_for_one_status_or_one_owner(): void
    {
        $owed = $this->api()->postJson('/api/records/ledger_entries', ['kind' => 'income', 'category' => 'products',
            'entry_date' => '2026-10-10', 'description' => 'Τροφή', 'amount' => '25', 'status' => 'unpaid',
            'owner_id' => $this->patient->owner_id])->assertCreated()->json('data');
        // Settled the one way an entry is settled: by a payment. The status is
        // the books' own column (the Registry's `readonly`), so asking for
        // «paid» here would have left it owed and this filter would see two.
        $rent = $this->api()->postJson('/api/records/ledger_entries', ['kind' => 'expense', 'category' => 'rent',
            'entry_date' => '2026-10-01', 'description' => 'Ενοίκιο', 'amount' => '400'])->assertCreated()->json('data');
        $this->api()->postJson('/api/records/payments', ['entry_id' => $rent['entry_id'],
            'paid_on' => '2026-10-02', 'amount' => '400', 'method' => 'bank'])->assertCreated();

        // An enum is a filter now, which is what «show me only the οφειλούμενες» needs.
        $unpaid = $this->api()->getJson('/api/records/ledger_entries?status=unpaid')->assertOk()->json('data');
        $this->assertSame([$owed['entry_id']], array_column($unpaid, 'entry_id'));

        $mine = $this->api()->getJson('/api/records/ledger_entries?owner_id='.$this->patient->owner_id)
            ->assertOk()->json('data');
        $this->assertCount(1, $mine);

        // Not a real option: no filter at all rather than an empty list.
        $this->assertCount(2, $this->api()->getJson('/api/records/ledger_entries?status=nonsense')->assertOk()->json('data'));
    }

    public function test_a_charge_on_neither_a_visit_nor_an_appointment_is_refused(): void
    {
        $this->api()->postJson('/api/records/charges',
            ['description' => 'Nothing', 'quantity' => 1, 'price' => '10'])
            ->assertStatus(422)
            ->assertJsonFragment(['errors' => ['A charge needs a visit or an appointment.']]);
    }

    public function test_a_colleague_of_the_clinic_sees_and_keeps_its_books(): void
    {
        $nurse = $this->subUser();

        $this->apiAs($nurse)->postJson('/api/records/ledger_entries', ['kind' => 'income', 'category' => 'products',
            'entry_date' => '2026-10-10', 'description' => 'Τροφή', 'amount' => '25', 'status' => 'unpaid'])->assertCreated();
        $this->apiAs($nurse)->getJson('/api/accounting/report')->assertOk();
        $this->apiAs($nurse)->getJson('/api/accounting/debtors')->assertOk();

        // The clinic's own till is open to its people; VetPal's bill is not.
        $this->apiAs($nurse)->getJson('/api/user/bills')->assertForbidden();
        // And what they entered is the clinic's, not a set of their own.
        $this->assertEquals(25.0, $this->api()->getJson('/api/accounting/report')->assertOk()->json('income_eur'));
    }

    public function test_another_clinic_reads_its_own_books_only(): void
    {
        $this->api()->postJson('/api/records/ledger_entries', ['kind' => 'income', 'category' => 'products',
            'entry_date' => '2026-10-10', 'description' => 'Τροφή', 'amount' => '25', 'status' => 'unpaid'])->assertCreated();
        $other = $this->otherClinic();

        $this->assertEquals(0.0, $this->apiAs($other)->getJson('/api/accounting/report')->assertOk()->json('income_eur'));
        $this->assertSame([], $this->apiAs($other)->getJson('/api/accounting/debtors')->assertOk()->json('debtors'));
    }

    public function test_both_reports_need_a_signed_in_clinic(): void
    {
        $this->getJson('/api/accounting/report')->assertUnauthorized();
        $this->getJson('/api/accounting/debtors')->assertUnauthorized();
    }
}
