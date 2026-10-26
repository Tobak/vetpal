<?php

namespace Tests\Feature\Http\Controllers\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class StockControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_register_needs_a_login(): void
    {
        $this->getJson('/api/stock/register')->assertUnauthorized();
    }

    public function test_register_through_the_api_with_stock_moved_by_the_record_endpoints(): void
    {
        $this->seedClinic();
        $visit = $this->create('clinical_history', ['patient_id' => $this->makePatient()->patient_id, 'visit_date' => '2026-10-20']);
        $product = $this->api()->postJson('/api/records/products', ['name' => 'Ketamine', 'category' => 'controlled', 'min_stock' => 10])
            ->assertCreated()->json('data.product_id');
        $batch = $this->api()->postJson('/api/records/stock_batches', ['product_id' => $product, 'lot_number' => 'K9', 'received_date' => '2026-10-02', 'received_quantity' => 20])
            ->assertCreated()->json('data.batch_id');
        $this->api()->postJson('/api/records/stock_usage', ['record_id' => $visit->record_id, 'product_id' => $product, 'batch_id' => $batch, 'quantity' => 12])
            ->assertCreated();

        $this->api()->getJson('/api/stock/register?from=2026-10-01&to=2026-10-31')->assertOk()
            ->assertJsonCount(2, 'entries')->assertJsonPath('entries.1.type', 'used')->assertJsonPath('entries.1.patient', 'Λούνα')
            ->assertJsonPath('products.0.stock', 8);
        $this->api()->getJson('/api/dashboard?date=2026-10-25')->assertOk()
            ->assertJsonPath('stock.low.0.name', 'Ketamine')->assertJsonCount(0, 'stock.expiring');
    }
}
