<?php

namespace Tests\Feature\Seeders;

use App\Support\Tenant;
use Database\Seeders\DemoShopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The demo clinic's shop: priced materials on sale in the portal, the food
 * already on the shelf put beside them, nothing a prescription is needed for,
 * and the same on a second run.
 */
class DemoShopSeederTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->create('products', ['name' => 'Τροφή γαστρεντερική 400 g', 'category' => 'food', 'stock' => 18]);
        $this->create('products', ['name' => 'Εμβόλιο λύσσας', 'category' => 'vaccine']);
    }

    public function test_it_puts_the_demo_shop_on_sale_once(): void
    {
        $this->seed(DemoShopSeeder::class);
        $this->seed(DemoShopSeeder::class);

        $onSale = Tenant::table('products')->where('portal', 'yes')->get();
        $this->assertCount(count(DemoShopSeeder::PRODUCTS) + 1, $onSale);
        $this->assertNotContains(null, $onSale->pluck('price')->all());
        $this->assertSame([], array_values(array_diff($onSale->pluck('category')->unique()->all(), ['food', 'consumable', 'other'])));
        $this->assertSame('2.60', Tenant::table('products')->where('name', 'Τροφή γαστρεντερική 400 g')->value('price'));
        $this->assertSame('no', Tenant::table('products')->where('name', 'Εμβόλιο λύσσας')->value('portal'));
        // Two out of stock, so the portal has something to say about one.
        $this->assertSame(2, $onSale->where('stock', 0)->count());
    }
}
