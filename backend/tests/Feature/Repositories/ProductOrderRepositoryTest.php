<?php

namespace Tests\Feature\Repositories;

use App\Repositories\ProductOrderRepository;
use App\Support\PortalOwner;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The orders' reads against a real database, where codes repeat between
 * clinics: F001 and O001 are everybody's first, so only the pair says whose.
 */
class ProductOrderRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private ProductOrderRepository $orders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->orders = new ProductOrderRepository;
    }

    /** An order with one line, in whichever clinic is the tenant. */
    private function orderFor(string $ownerName, string $email): object
    {
        $owner = $this->create('owners', ['name' => $ownerName, 'email' => $email]);
        $order = $this->create('product_orders', ['owner_id' => $owner->owner_id, 'status' => 'pending',
            'total' => '5.00', 'ordered_at' => '2026-11-24 09:00:00', 'note' => 'ours']);
        $this->orders->addLines($order->order_id, [['product_id' => null, 'product_name' => 'Food', 'unit' => null,
            'quantity' => 1, 'price' => '5.00', 'vat_rate' => 24]]);

        return $order;
    }

    public function test_the_same_codes_at_another_clinic_are_not_theirs(): void
    {
        $mine = $this->orderFor('Μαρία', 'maria@example.com');
        $other = $this->otherClinic();
        $theirs = Tenant::act($other->id, fn () => $this->orderFor('Κώστας', 'kostas@example.com'));
        $this->assertSame($mine->order_id, $theirs->order_id, 'codes repeat');

        $who = PortalOwner::of('maria@example.com', [(object) ['user_id' => $this->user->id, 'owner_id' => 'O001',
            'clinic' => 'A', 'clinic_email' => 'a@example.com']]);

        $rows = $this->orders->forOwner($who, 30);
        $this->assertCount(1, $rows);
        $this->assertSame($this->user->id, (int) $rows[0]->user_id);
        $this->assertFalse(property_exists($rows[0], 'note'));

        $lines = $this->orders->linesOf([[$this->user->id, $mine->order_id]]);
        $this->assertCount(1, $lines);
        $this->assertSame($this->user->id, (int) $lines[0]->user_id);

        $this->assertNull($this->orders->findForOwner($who->at($other->id), $theirs->order_id));
    }

    public function test_the_clinic_counts_its_own_waiting_orders_only(): void
    {
        $this->orderFor('Μαρία', 'maria@example.com');
        $other = $this->otherClinic();
        Tenant::act($other->id, fn () => $this->orderFor('Κώστας', 'kostas@example.com'));

        $this->assertSame(1, $this->orders->pendingCount());
    }
}
