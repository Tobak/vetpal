<?php

namespace Tests\Unit\Services;

use App\Repositories\RecordRepository;
use App\Repositories\StockRepository;
use App\Services\StockService;
use Carbon\CarbonImmutable;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class StockServiceTest extends TestCase
{
    private MockInterface&StockRepository $stock;

    private MockInterface&RecordRepository $records;

    private StockService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stock = Mockery::mock(StockRepository::class);
        $this->records = Mockery::mock(RecordRepository::class);
        $this->service = new StockService($this->stock, $this->records);
    }

    public function test_a_new_batch_with_nothing_left_given_gets_all_it_received(): void
    {
        $this->records->shouldReceive('find')->with('stock_batches', 'L001')
            ->andReturn(['product_id' => 'M001', 'received_quantity' => 10, 'quantity' => null]);
        $this->stock->shouldReceive('setBatchQuantity')->once()->with('L001', 10);
        $this->stock->shouldReceive('adjustProduct')->once()->with('M001', 10);

        $this->service->saved('stock_batches', 'L001', []);
    }

    public function test_a_batch_moved_to_another_material_moves_its_stock_too(): void
    {
        $this->records->shouldReceive('find')->andReturn(['product_id' => 'M002', 'received_quantity' => 10, 'quantity' => 6]);
        $this->stock->shouldReceive('adjustProduct')->once()->ordered()->with('M001', -8);
        $this->stock->shouldReceive('adjustProduct')->once()->ordered()->with('M002', 6);

        $this->service->saved('stock_batches', 'L001', ['product_id' => 'M001', 'quantity' => 8]);
    }

    public function test_an_updated_use_gives_back_the_old_quantity_then_takes_the_new(): void
    {
        $this->records->shouldReceive('find')->andReturn(['product_id' => 'M001', 'batch_id' => null, 'quantity' => 1]);
        $this->stock->shouldReceive('adjustProduct')->once()->ordered()->with('M001', 3);
        $this->stock->shouldReceive('adjustBatch')->once()->ordered()->with('L001', 3);
        $this->stock->shouldReceive('adjustProduct')->once()->ordered()->with('M001', -1);

        $this->service->saved('stock_usage', 'U001', ['product_id' => 'M001', 'batch_id' => 'L001', 'quantity' => 3]);
    }

    public function test_other_tables_and_vanished_rows_change_nothing(): void
    {
        $this->records->shouldReceive('find')->with('stock_usage', 'U404')->andReturnNull();
        $this->records->shouldReceive('find')->with('products', 'M001')->andReturn(['stock' => 1]);
        $this->stock->shouldNotReceive('adjustProduct');

        $this->service->saved('stock_usage', 'U404', []);
        $this->service->saved('products', 'M001', []);
        $this->service->deleted('products', ['product_id' => 'M001']);
    }

    public function test_deletes(): void
    {
        $this->stock->shouldReceive('adjustProduct')->once()->with('M001', -4); // a discarded batch
        $this->stock->shouldReceive('adjustProduct')->once()->with('M001', 2);  // a use given back
        $this->stock->shouldReceive('adjustBatch')->once()->with('L001', 2);

        $this->service->deleted('stock_batches', ['product_id' => 'M001', 'quantity' => 4]);
        $this->service->deleted('stock_usage', ['product_id' => 'M001', 'batch_id' => 'L001', 'quantity' => 2]);
    }

    public function test_row_errors_refuse_a_lot_expired_before_the_visit(): void
    {
        $this->records->shouldReceive('find')->with('stock_batches', 'L001')->andReturn(['lot_number' => 'X1', 'expiry_date' => '2026-10-19']);
        $this->stock->shouldReceive('visitDate')->with('H001')->andReturn('2026-10-20', '2026-10-19');

        $this->assertSame(['Lot X1 expired on 2026-10-19.'], $this->service->rowErrors(['record_id' => 'H001', 'batch_id' => 'L001']));
        $this->assertSame([], $this->service->rowErrors(['record_id' => 'H001', 'batch_id' => 'L001'])); // used on its last day
        $this->assertSame([], $this->service->rowErrors(['record_id' => 'H001', 'batch_id' => null]));
    }

    public function test_row_errors_refuse_a_barcode_that_is_not_a_gtin(): void
    {
        $this->stock->shouldNotReceive('productByGtin');
        $this->assertSame([], $this->service->rowErrors(['gtin' => null]));
        $this->assertCount(1, $this->service->rowErrors(['gtin' => '5012345678901']));
        $this->assertCount(1, $this->service->rowErrors(['gtin' => 'ABC']));
    }

    /** Sold in the portal: nothing a prescription is needed for, and never without a price. */
    public function test_row_errors_keep_prescription_medicines_out_of_the_portal(): void
    {
        $sold = ['category' => 'food', 'antimicrobial' => 'no', 'portal' => 'yes', 'price' => '12.00', 'gtin' => null];

        $this->assertSame([], $this->service->rowErrors($sold));
        $this->assertSame([], $this->service->rowErrors(['category' => 'medicine', 'portal' => 'no'] + $sold), 'not offered: anything goes');
        foreach (['medicine', 'vaccine', 'controlled'] as $category) {
            $this->assertCount(1, $this->service->rowErrors(['category' => $category] + $sold), $category);
        }
        $this->assertCount(1, $this->service->rowErrors(['antimicrobial' => 'yes'] + $sold));
        $this->assertSame(['Give it a selling price before owners can order it.'], $this->service->rowErrors(['price' => null] + $sold));
    }

    public function test_row_errors_refuse_a_barcode_another_material_has_in_any_form(): void
    {
        $this->stock->shouldReceive('productByGtin')->with(['05012345678900', '5012345678900'])
            ->andReturn((object) ['product_id' => 'M001', 'name' => 'Rabies vaccine', 'unit' => null]);

        $this->assertSame([], $this->service->rowErrors(['product_id' => 'M001', 'gtin' => '5012345678900']), 'its own');
        $this->assertSame(['«Rabies vaccine» already has this barcode.'], $this->service->rowErrors(['product_id' => 'M002', 'gtin' => '05012345678900']));
        $this->assertCount(1, $this->service->rowErrors(['gtin' => '5012345678900']), 'a new material');
    }

    public function test_scan_matches_the_material_by_any_form_of_its_barcode_and_the_lot_within_it(): void
    {
        $this->stock->shouldReceive('productByGtin')->once()->with(['05012345678900', '5012345678900'])
            ->andReturn((object) ['product_id' => 'M001', 'name' => 'Rabies vaccine', 'unit' => 'dose']);
        $this->stock->shouldReceive('batchByLot')->once()->with('M001', 'AB12')
            ->andReturn((object) ['batch_id' => 'L001', 'lot_number' => 'AB12', 'expiry_date' => '2027-01-31', 'quantity' => 4]);

        $this->assertSame(['gtin' => '05012345678900', 'lot' => 'AB12', 'expiry' => '2027-01-31', 'serial' => null,
            'product' => ['product_id' => 'M001', 'name' => 'Rabies vaccine', 'unit' => 'dose'],
            'batch' => ['batch_id' => 'L001', 'lot_number' => 'AB12', 'expiry_date' => '2027-01-31', 'quantity' => 4]],
            $this->service->scan('(01)05012345678900(17)270131(10)AB12'));
    }

    public function test_scan_of_an_unknown_barcode_or_not_a_pack(): void
    {
        $this->stock->shouldReceive('productByGtin')->once()->andReturnNull();
        $this->stock->shouldNotReceive('batchByLot');

        $this->assertNull($this->service->scan('941000024685123'), 'a microchip');
        $this->assertSame(['gtin' => '05012345678900', 'lot' => null, 'expiry' => null, 'serial' => null, 'product' => null, 'batch' => null],
            $this->service->scan('5012345678900'));
    }

    public function test_alerts_count_days_to_expiry_from_the_date(): void
    {
        $this->stock->shouldReceive('lowStock')->andReturn([(object) ['product_id' => 'M001']]);
        $this->stock->shouldReceive('expiringBy')->once()->with('2026-12-24')
            ->andReturn([(object) ['batch_id' => 'L001', 'expiry_date' => '2026-10-24'], (object) ['batch_id' => 'L002', 'expiry_date' => '2026-11-01']]);

        $alerts = $this->service->alerts(CarbonImmutable::parse('2026-10-25'));
        $this->assertSame([['product_id' => 'M001']], $alerts['low']);
        $this->assertSame([-1, 7], array_column($alerts['expiring'], 'days_left'));
    }

    public function test_register_defaults_to_this_month(): void
    {
        $from = now()->startOfMonth()->format('Y-m-d');
        $to = now()->endOfMonth()->format('Y-m-d');
        $this->stock->shouldReceive('receivedBetween')->once()->with('controlled', $from, $to)->andReturn([]);
        $this->stock->shouldReceive('usedBetween')->once()->with('controlled', $from, $to)->andReturn([]);
        $this->stock->shouldReceive('productsIn')->once()->with('controlled')->andReturn([]);

        $this->assertSame(['from' => $from, 'to' => $to, 'entries' => [], 'products' => []], $this->service->register('', '2026-02-30'));
    }

    public function test_batches_with_a_lot_are_handed_on_as_arrays(): void
    {
        $this->stock->shouldReceive('batchesWithLot')->once()->with('AB12', 5)
            ->andReturn([(object) ['batch_id' => 'L001', 'lot_number' => 'AB12', 'product_id' => 'M001', 'name' => 'Gauze']]);

        $this->assertSame([['batch_id' => 'L001', 'lot_number' => 'AB12', 'product_id' => 'M001', 'name' => 'Gauze']],
            $this->service->batchesWithLot('AB12', 5));
    }
}
