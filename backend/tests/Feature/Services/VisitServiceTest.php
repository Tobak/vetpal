<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Services\RecordService;
use App\Services\VisitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class VisitServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private string $patient;

    private string $product;

    private string $lot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->patient = $this->makePatient()->patient_id;
        $records = app(RecordService::class);
        $this->product = $records->create('products', ['name' => 'Rabies vaccine', 'category' => 'vaccine'])['id'];
        $this->lot = $records->create('stock_batches', ['product_id' => $this->product, 'lot_number' => 'X1', 'expiry_date' => '2027-01-01', 'received_quantity' => '10'])['id'];
    }

    private function stock(): int
    {
        return (int) DB::table('products')->where('product_id', $this->product)->value('stock');
    }

    public function test_a_new_visit_with_its_materials_then_edited_rows_replace_them(): void
    {
        $service = app(VisitService::class);
        $saved = $service->save(null, ['patient_id' => $this->patient, 'visit_date' => '2026-10-20', 'diagnosis' => 'Εμβολιασμός'], [
            ['product_id' => $this->product, 'batch_id' => $this->lot, 'quantity' => '2'],
            ['product_id' => $this->product, 'quantity' => '1'],
        ]);
        $this->assertSame('Εμβολιασμός', $saved['data']['diagnosis']);
        $uses = DB::table('stock_usage')->where('record_id', $saved['id'])->orderBy('usage_id')->get();
        $this->assertCount(2, $uses);
        $this->assertSame(7, $this->stock());

        // Keep the first (now 3), drop the second, add one; a usage_id of another visit is ignored.
        $service->save($saved['id'], ['patient_id' => $this->patient, 'visit_date' => '2026-10-20'], [
            ['usage_id' => $uses[0]->usage_id, 'product_id' => $this->product, 'batch_id' => $this->lot, 'quantity' => '3'],
            ['usage_id' => 'U999', 'product_id' => $this->product, 'quantity' => '1'],
        ]);
        $this->assertSame([3, 1], DB::table('stock_usage')->where('record_id', $saved['id'])->orderBy('usage_id')->pluck('quantity')->all());
        $this->assertSame(6, $this->stock());
        $this->assertTrue(DB::table('stock_usage')->where('usage_id', $uses[0]->usage_id)->exists());
    }

    public function test_a_refused_row_saves_nothing(): void
    {
        $expired = app(RecordService::class)->create('stock_batches', ['product_id' => $this->product, 'lot_number' => 'OLD', 'expiry_date' => '2026-01-01', 'received_quantity' => '5'])['id'];
        $before = $this->stock();
        try {
            app(VisitService::class)->save(null, ['patient_id' => $this->patient, 'visit_date' => '2026-10-20'], [
                ['product_id' => $this->product, 'batch_id' => $this->lot, 'quantity' => '1'],
                ['product_id' => $this->product, 'batch_id' => $expired, 'quantity' => '1'],
            ]);
            $this->fail('expired lot accepted');
        } catch (RecordException $e) {
            $this->assertSame(['Material 2: Lot OLD expired on 2026-01-01.'], $e->errors);
        }
        $this->assertSame(0, DB::table('clinical_history')->count());
        $this->assertSame(0, DB::table('stock_usage')->count());
        $this->assertSame($before, $this->stock());
    }

    public function test_no_rows_removes_the_visits_uses_and_gives_them_back(): void
    {
        $service = app(VisitService::class);
        $id = $service->save(null, ['patient_id' => $this->patient, 'visit_date' => '2026-10-20'], [['product_id' => $this->product, 'quantity' => '4']])['id'];
        $service->save($id, ['patient_id' => $this->patient, 'visit_date' => '2026-10-20'], 'not a list');

        $this->assertSame(0, DB::table('stock_usage')->count());
        $this->assertSame(10, $this->stock());
    }
}
