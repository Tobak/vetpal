<?php

namespace Tests\Unit\Repositories;

use App\Repositories\ProductOrderRepository;
use App\Support\PortalOwner;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

/**
 * The orders' queries, as prepared: the owner's side narrowed by both halves
 * of every pair, the lines by the keys of orders already narrowed, the price
 * list by the reader's clinics and never the stock figure, the clinic's side
 * by App\Support\Tenant — and nobody's client reading nothing at all.
 */
class ProductOrderRepositoryTest extends TestCase
{
    use CapturesQueries;

    private ProductOrderRepository $orders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->orders = new ProductOrderRepository;
    }

    private function who(): PortalOwner
    {
        return PortalOwner::of('maria@example.com', [
            (object) ['user_id' => 1, 'owner_id' => 'O001', 'clinic' => 'A', 'clinic_email' => 'a@example.com'],
            (object) ['user_id' => 7, 'owner_id' => 'O004', 'clinic' => 'B', 'clinic_email' => 'b@example.com'],
        ]);
    }

    private function nobody(): PortalOwner
    {
        return PortalOwner::of('maria@example.com', []);
    }

    public function test_an_owners_orders_are_narrowed_by_both_halves_of_every_pair(): void
    {
        $queries = $this->captureQueries(fn () => $this->orders->forOwner($this->who(), 30));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('from `product_orders` as `o`', $sql);
        $this->assertStringContainsString('(`o`.`user_id` = ? and `o`.`owner_id` = ?)', $sql);
        $this->assertStringNotContainsString('note', $sql, 'the clinic\'s own words are never read for the owner');
        $this->assertContains('O001', $this->bindingsOf($queries));
        $this->assertContains('O004', $this->bindingsOf($queries));
    }

    public function test_an_owner_nobody_lists_matches_nothing_rather_than_everything(): void
    {
        $queries = $this->captureQueries(fn () => $this->orders->forOwner($this->nobody(), 30));
        $this->assertStringContainsString('`o`.`user_id` = ?', $this->sqlOf($queries));
        $this->assertContains(-1, $this->bindingsOf($queries));

        // The price list and the lines ask nothing at all.
        $this->assertSame([], $this->captureQueries(fn () => $this->orders->catalogue($this->nobody())));
        $this->assertSame([], $this->captureQueries(fn () => $this->orders->linesOf([])));
        $this->assertSame([], $this->captureQueries(fn () => $this->orders->saleable(1, [])));
    }

    public function test_the_lines_are_read_by_both_halves_of_each_orders_key(): void
    {
        $queries = $this->captureQueries(fn () => $this->orders->linesOf([[1, 'F001'], [7, 'F002']]));

        $this->assertStringContainsString('(`l`.`user_id` = ? and `l`.`order_id` = ?) or (`l`.`user_id` = ? and `l`.`order_id` = ?)',
            $this->sqlOf($queries));
        $this->assertSame([1, 'F001', 7, 'F002'], $this->bindingsOf($queries));
    }

    public function test_the_price_list_never_reads_the_stock_figure_the_cost_or_a_prescription_medicine(): void
    {
        $queries = $this->captureQueries(fn () => $this->orders->catalogue($this->who()));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('`m`.`user_id` in (?, ?)', $sql);
        $this->assertStringContainsString('`m`.`portal` = ?', $sql);
        $this->assertStringContainsString('`m`.`category` in (?, ?, ?)', $sql);
        $this->assertStringContainsString('`m`.`antimicrobial` != ?', $sql);
        // Whether there is any, never how many; nothing of a batch, a barcode or a note.
        $this->assertStringContainsString('(m.stock > 0) as available', $sql);
        $this->assertStringNotContainsString('`m`.`stock`', $sql);
        $this->assertStringNotContainsString('gtin', $sql);
        $this->assertStringNotContainsString('notes', $sql);
        $this->assertStringNotContainsString('batch', $sql);
    }

    public function test_a_state_moves_by_one_conditional_update_on_the_clinics_own_row(): void
    {
        $queries = $this->captureQueries(fn () => $this->orders->move('F001', ['pending', 'ready'], 'collected', ['answered_at' => '2026-11-24 10:00:00']));

        $sql = $this->sqlOf($queries);
        $this->assertStringStartsWith('update `product_orders` set', $sql);
        $this->assertStringContainsString('`user_id` = ?', $sql);
        $this->assertStringContainsString('`order_id` = ?', $sql);
        $this->assertStringContainsString('`status` in (?, ?)', $sql);
        $this->assertStringNotContainsString('join', $sql);
        $this->assertContains(self::TENANT, $this->bindingsOf($queries));
    }

    public function test_the_entry_link_carries_its_user_copy(): void
    {
        $queries = $this->captureQueries(fn () => $this->orders->move('F001', ['collected'], 'collected', ['entry_id' => 'E009']));

        $this->assertStringContainsString('`entry_user_id` = ?', $this->sqlOf($queries));
    }

    public function test_withdrawing_is_conditional_on_still_waiting(): void
    {
        $queries = $this->captureQueries(fn () => $this->orders->withdraw(7, 'F002', '2026-11-24 10:00:00'));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('`status` = ?', $sql);
        $this->assertSame(['withdrawn', '2026-11-24 10:00:00', 7, 'F002', 'pending'], $this->bindingsOf($queries));
    }
}
