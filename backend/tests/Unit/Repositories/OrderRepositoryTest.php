<?php

namespace Tests\Unit\Repositories;

use App\Repositories\OrderRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

/**
 * What a clinic is paying for — a package of SMS or more space. What matters
 * here is the shape of the statements: every one scoped to the clinic it is for, every user value a
 * binding, and the payment made by one conditional UPDATE — never a read of
 * paid_at followed by a write, which two requests arriving together would both
 * get through.
 */
class OrderRepositoryTest extends TestCase
{
    use CapturesQueries;

    public function test_an_order_is_written_with_every_value_bound(): void
    {
        $q = $this->captureQueries(fn () => (new OrderRepository)
            ->add(7, 'sms', ['sms' => 500], 3800, str_repeat('a', 64), '2026-11-02 12:30:00'));

        $this->assertStringContainsString('insert into `orders`', $q[0]['query']);
        // The hash, never the token; the price as it was quoted; nothing interpolated.
        // The columns of the other kind are simply null.
        $this->assertSame([7, 'sms', null, 500, null, null, 3800, str_repeat('a', 64), '2026-11-02 12:30:00'],
            array_slice($q[0]['bindings'], 0, 9));
    }

    public function test_space_is_written_with_the_columns_of_its_own_kind(): void
    {
        $q = $this->captureQueries(fn () => (new OrderRepository)
            ->add(7, 'space', ['gb' => 105.0, 'blocks' => 2], 760, str_repeat('a', 64), '2026-11-02 12:30:00'));

        // The room asked for and the blocks it is charged for; no plan, no messages.
        $this->assertSame([7, 'space', null, null, 105.0, 2, 760, str_repeat('a', 64), '2026-11-02 12:30:00'],
            array_slice($q[0]['bindings'], 0, 9));
    }

    public function test_a_plan_is_written_with_the_blocks_the_move_takes_on(): void
    {
        $q = $this->captureQueries(fn () => (new OrderRepository)
            ->add(7, 'plan', ['plan' => 'clinic', 'blocks' => 1], 3300, str_repeat('a', 64), '2026-11-02 12:30:00'));

        // The plan and the blocks a downgrade had to take on with it; no room asked
        // for by the gigabyte, and no messages (App\Services\PlanService).
        $this->assertSame([7, 'plan', 'clinic', null, null, 1, 3300, str_repeat('a', 64), '2026-11-02 12:30:00'],
            array_slice($q[0]['bindings'], 0, 9));
    }

    public function test_an_order_is_looked_up_by_its_clinic_as_well_as_its_token(): void
    {
        $q = $this->captureQueries(fn () => (new OrderRepository)->byToken(7, str_repeat('b', 64)));

        // Scoped to the clinic: a token belonging to someone else is simply not
        // there. Unlike an invitation's, this token never stands in for an account.
        $this->assertSame('select `id`, `user_id`, `kind`, `plan`, `sms`, `gb`, `blocks`, `price_cents`, `expires_at`, `paid_at` '
            .'from `orders` '
            .'where `user_id` = ? and `token` = ? limit 1', $q[0]['query']);
        $this->assertSame([7, str_repeat('b', 64)], $q[0]['bindings']);
    }

    public function test_the_payment_is_one_conditional_update(): void
    {
        $q = $this->captureQueries(fn () => (new OrderRepository)->claim(31, '2026-11-02 12:00:00'));

        // The row's own state decides, inside the one statement: of two requests
        // arriving together exactly one moves the row, so nothing is bought twice.
        $this->assertSame('update `orders` set `paid_at` = ? where `id` = ? and `paid_at` is null', $q[0]['query']);
        $this->assertSame(['2026-11-02 12:00:00', 31], $q[0]['bindings']);
    }

    public function test_only_the_clinics_own_unpaid_order_is_dropped(): void
    {
        $q = $this->captureQueries(fn () => (new OrderRepository)->delete(7, 31));

        $this->assertSame('delete from `orders` where `user_id` = ? and `id` = ? and `paid_at` is null', $q[0]['query']);
        $this->assertSame([7, 31], $q[0]['bindings']);
    }

    public function test_clearing_stale_orders_leaves_the_paid_ones_and_other_clinics_alone(): void
    {
        $q = $this->captureQueries(fn () => (new OrderRepository)->clearStale(7, '2026-11-02 12:00:00'));

        $this->assertSame('delete from `orders` where `user_id` = ? and `paid_at` is null and `expires_at` < ?', $q[0]['query']);
        $this->assertSame([7, '2026-11-02 12:00:00'], $q[0]['bindings']);
    }
}
