<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Repositories\ProductOrderRepository;
use App\Repositories\RecordRepository;
use App\Repositories\StockRepository;
use App\Services\PortalPushService;
use App\Services\ProductOrderService;
use App\Support\PortalNews;
use App\Support\PortalOwner;
use Illuminate\Support\Facades\Event;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The decisions of ordering from the portal, with no database: what is
 * refused before anything is written, and that the owner is told — and the
 * stock and the books moved — only by the call that really moved the state.
 */
class ProductOrderServiceTest extends TestCase
{
    private MockInterface&ProductOrderRepository $orders;

    private MockInterface&RecordRepository $records;

    private MockInterface&StockRepository $stock;

    private MockInterface&PortalPushService $push;

    private ProductOrderService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        $this->orders = Mockery::mock(ProductOrderRepository::class);
        $this->records = Mockery::mock(RecordRepository::class);
        $this->stock = Mockery::mock(StockRepository::class);
        $this->push = Mockery::mock(PortalPushService::class);
        $this->service = new ProductOrderService($this->orders, $this->records, $this->stock, $this->push);
    }

    private function who(): PortalOwner
    {
        return PortalOwner::of('maria@example.com', [
            (object) ['user_id' => 7, 'owner_id' => 'O004', 'clinic' => 'B', 'clinic_email' => 'b@example.com'],
        ]);
    }

    private function order(string $status = 'pending'): object
    {
        return (object) ['user_id' => 7, 'order_id' => 'F001', 'owner_id' => 'O004', 'owner_name' => null,
            'owner' => 'Μαρία', 'status' => $status, 'message' => null, 'total' => '10.00',
            'ordered_at' => '2026-11-24 09:00:00', 'ready_at' => null, 'answered_at' => null, 'entry_id' => null];
    }

    public function test_a_material_not_on_sale_refuses_the_whole_order_before_anything_is_written(): void
    {
        $this->orders->shouldReceive('saleable')->once()->with(7, ['M001', 'M002'])
            ->andReturn(['M001' => (object) ['product_id' => 'M001', 'name' => 'Food', 'unit' => null, 'price' => '1.00', 'vat_rate' => 24]]);
        $this->orders->shouldNotReceive('countPending');
        $this->records->shouldNotReceive('insertWithNewId');

        $this->expectException(RecordException::class);
        $this->service->place($this->who(), 7, ['lines' => [
            ['product_id' => 'M001', 'quantity' => 1], ['product_id' => 'M002', 'quantity' => 1],
        ]]);
    }

    public function test_a_clinic_that_does_not_list_them_is_asked_nothing(): void
    {
        $this->orders->shouldNotReceive('saleable');

        try {
            $this->service->place($this->who(), 8, ['lines' => [['product_id' => 'M001', 'quantity' => 1]]]);
            $this->fail('ordered from a stranger');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
    }

    public function test_withdrawing_an_answered_order_is_a_409_without_an_update(): void
    {
        $this->orders->shouldReceive('findForOwner')->andReturn($this->order('ready'));
        $this->orders->shouldNotReceive('withdraw');

        try {
            $this->service->withdraw($this->who(), 7, 'F001');
            $this->fail('withdrew an answered order');
        } catch (RecordException $e) {
            $this->assertSame(409, $e->status);
        }
    }

    public function test_the_owner_is_told_only_by_the_call_that_moved_it(): void
    {
        $this->orders->shouldReceive('find')->andReturn($this->order());
        $this->orders->shouldReceive('move')->once()->with('F001', ['pending'], 'ready', Mockery::type('array'))->andReturn(false);
        $this->push->shouldNotReceive('aboutOrder');

        $this->expectException(RecordException::class);
        $this->service->ready('F001');
    }

    public function test_ready_tells_the_owner_with_nothing_of_what_was_ordered(): void
    {
        $this->orders->shouldReceive('find')->andReturn($this->order());
        $this->orders->shouldReceive('move')->andReturn(true);
        $this->orders->shouldReceive('lines')->andReturn([]);
        $this->push->shouldReceive('aboutOrder')->once()->with('O004', PortalNews::ORDER_READY, 'product_orders:F001');

        $this->assertSame('pending', $this->service->ready('F001')['status'], 'as the mocked row reads');
    }

    public function test_handing_over_twice_moves_no_stock_the_second_time(): void
    {
        $this->orders->shouldReceive('find')->andReturn($this->order('collected'));
        $this->orders->shouldReceive('lines')->andReturn([(object) ['product_id' => 'M001', 'product_name' => 'Food',
            'unit' => null, 'quantity' => 2, 'price' => '5.00', 'vat_rate' => 24]]);
        $this->orders->shouldReceive('move')->once()->andReturn(false);
        $this->stock->shouldNotReceive('adjustProduct');
        $this->records->shouldNotReceive('insertWithNewId');

        $this->expectException(RecordException::class);
        $this->service->collect('F001', 'cash');
    }

    public function test_a_method_that_is_not_one_takes_no_payment(): void
    {
        $this->orders->shouldReceive('find')->andReturn($this->order());
        $this->orders->shouldReceive('lines')->andReturn([]);
        $this->orders->shouldReceive('move')->andReturn(true);
        $this->records->shouldReceive('insertWithNewId')->once()
            ->with('ledger_entries', Mockery::on(fn ($e) => $e['status'] === 'unpaid' && $e['paid_amount'] === '0.00'))
            ->andReturn('E001');

        $this->service->collect('F001', 'write_off');
    }
}
