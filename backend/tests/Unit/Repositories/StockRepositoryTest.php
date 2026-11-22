<?php

namespace Tests\Unit\Repositories;

use App\Repositories\StockRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

class StockRepositoryTest extends TestCase
{
    use CapturesQueries;

    public function test_adjustments_clamp_at_zero_with_bound_values(): void
    {
        $q = $this->captureQueries(function () {
            (new StockRepository)->adjustProduct("M001'--", -3);
            (new StockRepository)->adjustBatch('L001', 2);
        });
        $this->assertSame('UPDATE products SET stock = GREATEST(stock + ?, 0) WHERE user_id = ? AND product_id = ?', $q[0]['query']);
        $this->assertSame([-3, self::TENANT, "M001'--"], $q[0]['bindings']);
        $this->assertSame('UPDATE stock_batches SET quantity = GREATEST(COALESCE(quantity, 0) + ?, 0) WHERE user_id = ? AND batch_id = ?', $q[1]['query']);
        $this->assertSame([2, self::TENANT, 'L001'], $q[1]['bindings']);
    }

    public function test_alert_queries(): void
    {
        $q = $this->captureQueries(function () {
            (new StockRepository)->lowStock();
            (new StockRepository)->expiringBy('2026-12-24');
        });
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('where `products`.`user_id` = ? and `min_stock` > ? and `stock` <= `min_stock` order by stock - min_stock', $sql);
        $this->assertStringContainsString('inner join `products` as `p` on `p`.`product_id` = `b`.`product_id` and `p`.`user_id` = `b`.`user_id`', $sql);
        $this->assertStringContainsString('where `b`.`user_id` = ? and `b`.`expiry_date` is not null and `b`.`expiry_date` <= ? and `b`.`quantity` > ?', $sql);
        $this->assertSame([self::TENANT, 0, self::TENANT, '2026-12-24', 0], $this->bindingsOf($q));
    }

    public function test_barcode_and_lot_lookups_are_the_clinics_own_and_bound(): void
    {
        $q = $this->captureQueries(function () {
            (new StockRepository)->productByGtin(['05012345678900', "5012345678900'--"]);
            (new StockRepository)->batchByLot('M001', "AB'12");
        });
        $this->assertSame('select `product_id`, `name`, `unit` from `products` where `products`.`user_id` = ? and `gtin` in (?, ?) limit 1', $q[0]['query']);
        $this->assertSame([self::TENANT, '05012345678900', "5012345678900'--"], $q[0]['bindings']);
        $this->assertStringContainsString('where `stock_batches`.`user_id` = ? and `product_id` = ? and `lot_number` = ? order by `expiry_date` desc', $q[1]['query']);
        $this->assertSame([self::TENANT, 'M001', "AB'12"], $q[1]['bindings']);
    }

    public function test_batches_with_a_lot_are_the_clinics_own_and_bound(): void
    {
        $q = $this->captureQueries(fn () => (new StockRepository)->batchesWithLot("AB'12", 5));

        $this->assertStringContainsString('inner join `products` as `p` on `p`.`product_id` = `b`.`product_id` and `p`.`user_id` = `b`.`user_id`', $q[0]['query']);
        $this->assertStringContainsString('where `b`.`user_id` = ? and `b`.`lot_number` = ? order by `b`.`expiry_date` desc, `b`.`batch_id` desc limit 5', $q[0]['query']);
        $this->assertSame([self::TENANT, "AB'12"], $q[0]['bindings']);
    }

    public function test_register_queries_filter_by_category_and_dates(): void
    {
        $q = $this->captureQueries(function () {
            (new StockRepository)->receivedBetween('controlled', '2026-10-01', '2026-10-31');
            (new StockRepository)->usedBetween('controlled', '2026-10-01', '2026-10-31');
            (new StockRepository)->productsIn('controlled');
        });
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('where `b`.`user_id` = ? and `p`.`category` = ? and `b`.`received_date` between ? and ?', $sql);
        $this->assertStringContainsString('left join `stock_batches` as `b` on `b`.`batch_id` = `u`.`batch_id` and `b`.`user_id` = `u`.`user_id`', $sql);
        $this->assertStringContainsString('where `u`.`user_id` = ? and `p`.`category` = ? and `h`.`visit_date` between ? and ?', $sql);
        $t = self::TENANT;
        $this->assertSame([$t, 'controlled', '2026-10-01', '2026-10-31', $t, 'controlled', '2026-10-01', '2026-10-31', $t, 'controlled'], $this->bindingsOf($q));
    }
}
