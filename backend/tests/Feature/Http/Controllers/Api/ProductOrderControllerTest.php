<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * Orders from the portal over the API, from both ends: the owner reading
 * the price list, ordering and taking it back; the clinic reading an order's
 * card and answering it. The doors are what matter most — each session
 * reaches its own routes only, a clinic answers its own orders only, and the
 * clinic cannot type an order in itself.
 */
class ProductOrderControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private object $food;

    private object $owner;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->seedClinic();
        $this->owner = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com']);
        $this->food = $this->create('products', ['name' => 'Renal diet', 'category' => 'food', 'price' => '24.80',
            'stock' => 5, 'portal' => 'yes', 'vat_rate' => 24]);
    }

    private function placeOne(): string
    {
        return $this->portal()->postJson("/api/portal/orders/{$this->user->id}", [
            'lines' => [['product_id' => $this->food->product_id, 'quantity' => 2]],
            'message' => 'Αύριο',
        ])->assertCreated()->json('data.id');
    }

    public function test_the_owner_reads_the_price_list_without_the_stock_figure(): void
    {
        $r = $this->portal()->getJson('/api/portal/shop')->assertOk();

        $r->assertJsonPath('products.0.name', 'Renal diet');
        $r->assertJsonPath('products.0.price', '24.80');
        $r->assertJsonPath('products.0.available', true);
        $this->assertArrayNotHasKey('stock', $r->json('products.0'));
        $r->assertJsonPath('orders', []);
        // And the first page offers the shop, because there is something in it.
        $this->portal()->getJson('/api/portal/pets')->assertOk()->assertJsonPath('shop', true);
    }

    public function test_a_clinic_selling_nothing_offers_no_shop(): void
    {
        Tenant::table('products')->update(['portal' => 'no']);

        $this->portal()->getJson('/api/portal/pets')->assertOk()->assertJsonPath('shop', false);
    }

    public function test_the_owner_orders_and_reads_it_back(): void
    {
        $id = $this->placeOne();

        $r = $this->portal()->getJson('/api/portal/shop')->assertOk();
        $r->assertJsonPath('orders.0.id', $id);
        $r->assertJsonPath('orders.0.total', '49.60');
        $r->assertJsonPath('orders.0.lines.0.quantity', 2);
        $this->assertArrayNotHasKey('note', $r->json('orders.0'));
    }

    public function test_the_owner_withdraws_while_it_waits(): void
    {
        $id = $this->placeOne();

        $this->portal()->deleteJson("/api/portal/orders/{$this->user->id}/{$id}")->assertOk();
        $this->portal()->deleteJson("/api/portal/orders/{$this->user->id}/{$id}")->assertStatus(409);
    }

    public function test_an_owner_nobody_lists_orders_nothing(): void
    {
        $stranger = $this->portalUser('stranger@example.com', 'Κανένας');

        $this->portal($stranger)->getJson('/api/portal/shop')->assertOk()->assertJsonPath('products', []);
        $this->portal($stranger)->postJson("/api/portal/orders/{$this->user->id}", [
            'lines' => [['product_id' => $this->food->product_id, 'quantity' => 1]],
        ])->assertNotFound();
    }

    public function test_the_clinic_reads_and_answers_its_order(): void
    {
        $id = $this->placeOne();

        $this->api()->getJson('/api/nav-counts')->assertOk()->assertJsonPath('product_orders', 1);
        $this->api()->getJson("/api/product-orders/{$id}")->assertOk()
            ->assertJsonPath('data.owner', 'Μαρία Παπαδοπούλου')
            ->assertJsonPath('data.lines.0.name', 'Renal diet');
        $this->api()->postJson("/api/product-orders/{$id}/ready")->assertOk()->assertJsonPath('data.status', 'ready');
        $this->api()->postJson("/api/product-orders/{$id}/collected", ['method' => 'cash'])->assertOk()
            ->assertJsonPath('data.status', 'collected');
        $this->api()->postJson("/api/product-orders/{$id}/declined")->assertStatus(409);

        $this->assertSame(3, (int) Tenant::table('products')->where('product_id', $this->food->product_id)->value('stock'));
        $this->assertSame(0, $this->api()->getJson('/api/nav-counts')->json('product_orders'));
        $this->assertSame(['order_ready', 'order_collected'],
            Tenant::table('activity_log')->orderBy('id')->pluck('action')->all());
    }

    public function test_the_clinic_cannot_type_an_order_in(): void
    {
        $this->api()->postJson('/api/records/product_orders', ['owner_id' => $this->owner->owner_id])->assertForbidden();
    }

    public function test_the_clinic_notes_an_order_and_the_owner_never_reads_it(): void
    {
        $id = $this->placeOne();

        $this->api()->putJson("/api/records/product_orders/{$id}", ['note' => 'Πληρώνει ο σύζυγος', 'status' => 'collected'])->assertOk();

        $this->assertSame('pending', Tenant::table('product_orders')->value('status'), 'the state moves by its buttons alone');
        $this->assertStringNotContainsString('σύζυγος', $this->portal()->getJson('/api/portal/shop')->getContent());
    }

    public function test_another_practice_cannot_answer_it(): void
    {
        $id = $this->placeOne();
        $other = $this->otherClinic();

        $this->apiAs($other)->postJson("/api/product-orders/{$id}/ready")->assertNotFound();
        $this->assertSame('pending', Tenant::table('product_orders')->value('status'));
    }

    public function test_each_session_reaches_its_own_routes_only(): void
    {
        $id = $this->placeOne();

        $this->portal()->getJson("/api/product-orders/{$id}")->assertUnauthorized();
        $this->portal()->postJson("/api/product-orders/{$id}/collected")->assertUnauthorized();
    }

    /** Apart from the one above: a test's app keeps the portal guard it signed in with. */
    public function test_a_clinic_session_reaches_no_shop(): void
    {
        $this->api()->getJson('/api/portal/shop')->assertUnauthorized();
        $this->api()->postJson("/api/portal/orders/{$this->user->id}", [
            'lines' => [['product_id' => $this->food->product_id, 'quantity' => 1]],
        ])->assertUnauthorized();
    }
}
