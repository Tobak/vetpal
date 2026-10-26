<?php

namespace Tests\Feature\Repositories;

use App\Repositories\StockRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class StockRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
    }

    public function test_adjust_and_low_stock(): void
    {
        $low = $this->create('products', ['name' => 'Gauze', 'category' => 'consumable', 'stock' => 3, 'min_stock' => 5]);
        $this->create('products', ['name' => 'Syringes', 'category' => 'consumable', 'stock' => 9, 'min_stock' => 5]);
        $this->create('products', ['name' => 'No minimum', 'category' => 'other', 'stock' => 0, 'min_stock' => 0]);
        $repo = new StockRepository;

        $repo->adjustProduct($low->product_id, -10);
        $this->assertSame(0, DB::table('products')->where('product_id', $low->product_id)->value('stock'));
        $this->assertSame(['Gauze'], array_column($repo->lowStock(), 'name'));
    }

    public function test_expiring_by_skips_empty_and_undated_batches(): void
    {
        $p = $this->create('products', ['name' => 'Vaccine', 'category' => 'vaccine']);
        foreach ([['A', '2026-11-01', 2], ['B', '2026-10-01', 1], ['C', '2026-11-01', 0], ['D', null, 3], ['E', '2027-01-01', 3]] as [$lot, $date, $qty]) {
            $this->create('stock_batches', ['product_id' => $p->product_id, 'lot_number' => $lot, 'expiry_date' => $date, 'received_quantity' => 5, 'quantity' => $qty]);
        }
        $repo = new StockRepository;
        $repo->adjustBatch(DB::table('stock_batches')->where('lot_number', 'A')->value('batch_id'), -1);

        $rows = $repo->expiringBy('2026-12-01');
        $this->assertSame(['B', 'A'], array_column($rows, 'lot_number'));
        $this->assertSame(1, $rows[1]->quantity);
    }

    public function test_visit_date(): void
    {
        $visit = $this->create('clinical_history', ['patient_id' => $this->makePatient()->patient_id, 'visit_date' => '2026-10-20']);

        $this->assertSame('2026-10-20', (new StockRepository)->visitDate($visit->record_id));
        $this->assertNull((new StockRepository)->visitDate('H999'));
    }
}
