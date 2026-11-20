<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Services\RecordService;
use App\Services\StockService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** Stock moved by saving batches and uses through RecordService (as the API does). */
class StockServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private RecordService $records;

    private string $product;

    private string $visit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->records = app(RecordService::class);
        $this->product = $this->records->create('products', ['name' => 'Rabies vaccine', 'category' => 'vaccine', 'stock' => '2', 'min_stock' => '5'])['id'];
        $patient = $this->makePatient();
        $this->visit = $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => '2026-10-20'])->record_id;
    }

    private function stock(): int
    {
        return (int) DB::table('products')->where('product_id', $this->product)->value('stock');
    }

    private function left(string $batch): ?int
    {
        return DB::table('stock_batches')->where('batch_id', $batch)->value('quantity');
    }

    private function batch(array $data = []): string
    {
        return $this->records->create('stock_batches', $data + [
            'product_id' => $this->product, 'lot_number' => 'X123', 'expiry_date' => '2027-03-31', 'received_quantity' => '10',
        ])['id'];
    }

    public function test_a_new_batch_adds_all_it_received_unless_told_what_is_left(): void
    {
        $batch = $this->batch();
        $this->assertSame(10, $this->left($batch));
        $this->assertSame(12, $this->stock());

        $this->batch(['lot_number' => 'Y1', 'quantity' => '4']);
        $this->assertSame(16, $this->stock());
    }

    public function test_changing_or_deleting_a_batch_moves_the_stock_by_what_was_left(): void
    {
        $batch = $this->batch();
        $this->records->update('stock_batches', $batch, ['product_id' => $this->product, 'lot_number' => 'X123', 'received_quantity' => '10', 'quantity' => '7']);
        $this->assertSame(9, $this->stock());

        $this->records->delete('stock_batches', $batch); // discarded: the 7 left go
        $this->assertSame(2, $this->stock());
    }

    public function test_a_use_takes_from_the_product_and_its_lot_and_gives_back_when_changed_or_deleted(): void
    {
        $batch = $this->batch();
        $use = $this->records->create('stock_usage', ['record_id' => $this->visit, 'product_id' => $this->product, 'batch_id' => $batch, 'quantity' => '3'])['id'];
        $this->assertSame([9, 7], [$this->stock(), $this->left($batch)]);

        $this->records->update('stock_usage', $use, ['record_id' => $this->visit, 'product_id' => $this->product, 'batch_id' => $batch, 'quantity' => '1']);
        $this->assertSame([11, 9], [$this->stock(), $this->left($batch)]);

        $this->records->delete('stock_usage', $use);
        $this->assertSame([12, 10], [$this->stock(), $this->left($batch)]);
    }

    public function test_a_use_without_a_lot_and_stock_never_below_zero(): void
    {
        $this->records->create('stock_usage', ['record_id' => $this->visit, 'product_id' => $this->product, 'quantity' => '5']);
        $this->assertSame(0, $this->stock());
    }

    public function test_an_expired_lot_or_one_of_another_material_is_refused(): void
    {
        $batch = $this->batch(['expiry_date' => '2026-10-19']); // the day before the visit
        try {
            $this->records->create('stock_usage', ['record_id' => $this->visit, 'product_id' => $this->product, 'batch_id' => $batch, 'quantity' => '1']);
            $this->fail('expired lot accepted');
        } catch (RecordException $e) {
            $this->assertSame(['Lot X123 expired on 2026-10-19.'], $e->errors);
        }

        $other = $this->records->create('products', ['name' => 'Gauze', 'category' => 'consumable'])['id'];
        $this->expectException(RecordException::class);
        $this->records->create('stock_usage', ['record_id' => $this->visit, 'product_id' => $other, 'batch_id' => $this->batch(), 'quantity' => '1']);
    }

    public function test_a_scanned_pack_names_the_material_and_its_lot(): void
    {
        $this->records->update('products', $this->product, ['name' => 'Rabies vaccine', 'category' => 'vaccine', 'gtin' => '5012345678900']);
        $batch = $this->batch(['lot_number' => 'AB12']);
        $service = app(StockService::class);

        $pack = $service->scan('0105012345678900'.'17270131'.'10AB12');
        $this->assertSame($this->product, $pack['product']['product_id'] ?? null);
        $this->assertSame($batch, $pack['batch']['batch_id'] ?? null);
        $this->assertSame('2027-01-31', $pack['expiry'] ?? null);
        // A lot the clinic has not received: the material, and no batch.
        $fresh = $service->scan('(01)05012345678900(10)NEW1');
        $this->assertSame($this->product, $fresh['product']['product_id'] ?? null);
        $this->assertNull($fresh['batch'] ?? null);
    }

    public function test_a_barcode_is_refused_unless_a_gtin_and_kept_once_per_clinic(): void
    {
        try {
            $this->records->update('products', $this->product, ['name' => 'Rabies vaccine', 'category' => 'vaccine', 'gtin' => '5012345678901']);
            $this->fail('a wrong check digit accepted');
        } catch (RecordException $e) {
            $this->assertCount(1, $e->errors);
        }
        $this->records->update('products', $this->product, ['name' => 'Rabies vaccine', 'category' => 'vaccine', 'gtin' => '5012345678900']);
        // Saved again with it: its own barcode is no clash.
        $this->records->update('products', $this->product, ['name' => 'Rabies vaccine', 'category' => 'vaccine', 'gtin' => '5012345678900']);
        // The same pack written with its leading zero is still the same pack.
        $this->expectException(RecordException::class);
        $this->records->create('products', ['name' => 'Twin', 'category' => 'vaccine', 'gtin' => '05012345678900']);
    }

    public function test_alerts_list_low_stock_and_batches_expiring_within_sixty_days(): void
    {
        $this->batch(['lot_number' => 'SOON', 'expiry_date' => '2026-11-30', 'quantity' => '1']);
        $this->batch(['lot_number' => 'GONE', 'expiry_date' => '2026-10-01', 'quantity' => '1']);
        $this->batch(['lot_number' => 'LATER', 'expiry_date' => '2027-06-01', 'quantity' => '1']);
        $this->batch(['lot_number' => 'EMPTY', 'expiry_date' => '2026-11-01', 'quantity' => '0']);

        $alerts = app(StockService::class)->alerts(CarbonImmutable::parse('2026-10-25'));
        $this->assertSame([[$this->product, 5, 5]], array_map(fn ($p) => [$p['product_id'], $p['stock'], $p['min_stock']], $alerts['low']));
        $this->assertSame([['GONE', -24], ['SOON', 36]], array_map(fn ($b) => [$b['lot_number'], $b['days_left']], $alerts['expiring']));
    }

    public function test_register_lists_receipts_and_uses_of_controlled_drugs(): void
    {
        $ketamine = $this->records->create('products', ['name' => 'Ketamine', 'category' => 'controlled', 'unit' => 'ml'])['id'];
        $lot = $this->records->create('stock_batches', ['product_id' => $ketamine, 'lot_number' => 'K9', 'received_date' => '2026-10-02', 'received_quantity' => '50'])['id'];
        $this->records->create('stock_usage', ['record_id' => $this->visit, 'product_id' => $ketamine, 'batch_id' => $lot, 'quantity' => '2']);
        $this->records->create('stock_usage', ['record_id' => $this->visit, 'product_id' => $this->product, 'quantity' => '1']); // not controlled

        $register = app(StockService::class)->register('2026-10-31', '2026-10-01'); // reversed: swapped
        $this->assertSame(['2026-10-01', '2026-10-31'], [$register['from'], $register['to']]);
        $this->assertSame([['received', '2026-10-02', 'K9', 50], ['used', '2026-10-20', 'K9', 2]],
            array_map(fn ($e) => [$e['type'], $e['date'], $e['lot_number'], $e['quantity']], $register['entries']));
        $this->assertSame('Λούνα', $register['entries'][1]['patient']);
        $this->assertSame([['Ketamine', 48]], array_map(fn ($p) => [$p['name'], $p['stock']], $register['products']));
    }
}
