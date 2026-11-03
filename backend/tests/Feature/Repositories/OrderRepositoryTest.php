<?php

namespace Tests\Feature\Repositories;

use App\Repositories\OrderRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** A clinic's orders against the real database: what each query really does. */
class OrderRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private OrderRepository $orders;

    private int $clinic;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->clinic = (int) $this->user->id;
        $this->orders = new OrderRepository;
    }

    private function add(string $hash = 'hash-1', string $expires = '+30 minutes', int $sms = 500): int
    {
        return $this->orders->add($this->clinic, 'sms', ['sms' => $sms], 3800, $hash,
            date('Y-m-d H:i:s', strtotime($expires)));
    }

    public function test_an_order_is_written_and_found_by_its_token(): void
    {
        $id = $this->add();

        $found = $this->orders->byToken($this->clinic, 'hash-1');
        $this->assertNotNull($found);
        $this->assertSame($id, (int) $found->id);
        $this->assertSame(['sms', 500], [$found->kind, (int) $found->sms]);
        // The price as it was quoted, so a pending order can't be paid at another one.
        $this->assertSame(3800, (int) $found->price_cents);
        $this->assertNull($found->paid_at);
    }

    public function test_space_keeps_the_room_asked_for_and_no_number_of_messages(): void
    {
        $id = $this->orders->add($this->clinic, 'space', ['gb' => 105.0, 'blocks' => 2], 760, 'hash-space',
            date('Y-m-d H:i:s', strtotime('+30 minutes')));

        $found = $this->orders->byToken($this->clinic, 'hash-space');
        $this->assertNotNull($found);
        $this->assertSame([$id, 'space', '105.00', 2, 760], [(int) $found->id, $found->kind, $found->gb,
            (int) $found->blocks, (int) $found->price_cents]);
        // One row is one kind: the other kind's column stays empty.
        $this->assertNull($found->sms);
    }

    public function test_another_clinics_token_is_not_found(): void
    {
        $this->add();
        $other = (int) $this->otherClinic()->id;

        // The token narrows the search; the clinic is what grants the right.
        $this->assertNull($this->orders->byToken($other, 'hash-1'));
        $this->assertNotNull($this->orders->byToken($this->clinic, 'hash-1'));
    }

    public function test_the_payment_is_made_once_and_once_only(): void
    {
        $id = $this->add();

        $this->assertTrue($this->orders->claim($id, $this->at()));
        // A second request changes no row and is told so, which is what stops a
        // double submit crediting twice.
        $this->assertFalse($this->orders->claim($id, $this->at()));
        $this->assertNotNull($this->orders->byToken($this->clinic, 'hash-1')->paid_at);
    }

    public function test_a_paid_order_keeps_its_token_so_it_can_say_it_was_paid(): void
    {
        $id = $this->add();
        $this->orders->claim($id, $this->at());

        // Not nulled, unlike an invitation's: the row is still found, and it is
        // the paid_at on it that says "you have already paid this" rather than
        // "there is no such payment".
        $found = $this->orders->byToken($this->clinic, 'hash-1');
        $this->assertNotNull($found);
        $this->assertNotNull($found->paid_at);
    }

    public function test_only_the_clinics_own_unpaid_order_is_dropped(): void
    {
        $mine = $this->add();
        $paid = $this->add('hash-2');
        $this->orders->claim($paid, $this->at());
        $other = (int) $this->otherClinic()->id;

        $this->assertFalse($this->orders->delete($other, $mine));      // not theirs to drop
        $this->assertFalse($this->orders->delete($this->clinic, $paid)); // paid for: it stays
        $this->assertTrue($this->orders->delete($this->clinic, $mine));
        $this->assertNull($this->orders->byToken($this->clinic, 'hash-1'));
        $this->assertNotNull($this->orders->byToken($this->clinic, 'hash-2'));
    }

    public function test_clearing_stale_orders_takes_only_this_clinics_unpaid_expired_ones(): void
    {
        $stale = $this->add('hash-stale', '-1 hour');
        $live = $this->add('hash-live', '+30 minutes');
        $paidButOld = $this->add('hash-paid', '-1 hour');
        $this->orders->claim($paidButOld, $this->at());

        $other = $this->otherClinic();
        $theirs = $this->orders->add((int) $other->id, 'sms', ['sms' => 100], 800, 'hash-other',
            date('Y-m-d H:i:s', strtotime('-1 hour')));

        $this->orders->clearStale($this->clinic, $this->at());

        $this->assertNull($this->orders->byToken($this->clinic, 'hash-stale'));
        $this->assertNotNull($this->orders->byToken($this->clinic, 'hash-live'));
        // A paid one is never touched: it is what the account's log is matched against.
        $this->assertNotNull($this->orders->byToken($this->clinic, 'hash-paid'));
        $this->assertNotNull($this->orders->byToken((int) $other->id, 'hash-other'));
        $this->assertSame($theirs, (int) $this->orders->byToken((int) $other->id, 'hash-other')->id);
    }

    public function test_closing_an_account_takes_its_orders_with_it(): void
    {
        $this->add();
        $this->assertSame(1, DB::table('orders')->where('user_id', $this->clinic)->count());

        DB::table('users')->where('id', $this->clinic)->delete();

        $this->assertSame(0, DB::table('orders')->where('user_id', $this->clinic)->count());
    }

    private function at(): string
    {
        return now()->format('Y-m-d H:i:s');
    }
}
