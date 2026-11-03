<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Services\PlanService;
use App\Services\StorageService;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Which plans a clinic may move to and what the move takes with it: the rules
 * on their own, with the files it holds mocked.
 *
 * The three questions, and they are separate: whether we sell the plan at all,
 * whether the clinic's files fit in it, and what its allowance becomes.
 */
class PlanServiceTest extends TestCase
{
    private const GB = 1024 ** 3;

    /** @var MockInterface&StorageService */
    private MockInterface $storage;

    private PlanService $service;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->storage = Mockery::mock(StorageService::class);
        $this->service = new PlanService($this->storage);
    }

    /** An account as these rules read it: its plan, the blocks it pays for, the room it is allowed. */
    private function clinic(string $plan = 'basic', int $blocks = 0, ?int $limit = null, bool $admin = false): User
    {
        $clinic = new User;
        $clinic->id = 7;
        $clinic->plan = $plan;
        $clinic->paid_blocks = $blocks;
        $clinic->storage_limit = $limit;
        $clinic->is_admin = $admin;

        return $clinic;
    }

    /** What the clinic's files take, for a test that is about something else. */
    private function uses(int $bytes): void
    {
        $this->storage->shouldReceive('used')->andReturn($bytes);
    }

    /** What a refusal came to: its status and what it said. */
    private function refusal(callable $work): array
    {
        try {
            $work();
            $this->fail('nothing was refused');
        } catch (RecordException $e) {
            return [$e->status, $e->errors[0]];
        }
    }

    public function test_only_the_plans_we_sell_can_be_bought(): void
    {
        foreach (PlanService::SELLABLE as $plan) {
            $this->assertSame($plan, PlanService::sellable($plan));
        }
        // The trial is ours to give and belongs to the start of a subscription
        // (App\Services\AccountService), so it is not among them.
        foreach (['trial', '', 'gold', 'BASIC', null, 5] as $bad) {
            $this->assertSame([422, 'Plan: one of the plans we sell (basic, clinic, pro)'],
                $this->refusal(fn () => PlanService::sellable($bad)));
        }
    }

    public function test_the_blocks_the_files_need_are_counted_from_the_room_they_take(): void
    {
        // Exactly what the plan comes with still fits; one byte more does not.
        $this->assertSame(0, PlanService::blocksNeeded(5 * self::GB, 'basic'));
        $this->assertSame(1, PlanService::blocksNeeded(5 * self::GB + 1, 'basic'));
        // 60 GB against Basic's 5: 55 GB over, which is two whole blocks of 50.
        $this->assertSame(2, PlanService::blocksNeeded(60 * self::GB, 'basic'));
        // And nothing where the plan is big enough by itself.
        $this->assertSame(0, PlanService::blocksNeeded(60 * self::GB, 'pro'));
    }

    public function test_the_plans_on_offer_say_what_moving_to_each_would_cost(): void
    {
        $this->uses(40 * self::GB); // more than Basic comes with, inside Clinic's own room
        $cards = $this->service->catalogue($this->clinic('clinic'));

        $this->assertSame(['basic', 'clinic', 'pro'], array_column($cards, 'plan'));
        $this->assertSame([false, true, false], array_column($cards, 'current'));
        $this->assertSame([15, 29, 49], array_column($cards, 'price_eur'));
        $this->assertSame([5.0, 50.0, 150.0], array_column($cards, 'gb'));
        // Basic would have to carry the 35 GB the files are over it: one block,
        // so what it would cost is €15 + €4 and the card says 19, not 15.
        $this->assertSame([1, 0, 0], array_column($cards, 'blocks'));
        $this->assertSame([19, 29, 49], array_column($cards, 'monthly_eur'));
        $this->assertSame([false, false, false], array_column($cards, 'too_small'));
    }

    public function test_a_plan_the_files_could_not_be_carried_in_is_marked_on_its_card(): void
    {
        // 1100 GB of files: Basic would need 22 blocks and Clinic 21, where a
        // clinic may take on 20 by itself. Pro's own 150 GB leave 19.
        $this->uses(1100 * self::GB);
        $cards = $this->service->catalogue($this->clinic('pro'));

        $this->assertSame([true, true, false], array_column($cards, 'too_small'));
        $this->assertSame([22, 21, 19], array_column($cards, 'blocks'));
    }

    public function test_the_blocks_the_clinic_already_pays_for_are_the_floor_of_every_card(): void
    {
        $this->uses(0);
        // Nothing is given up here, exactly as the space slider's floor refuses
        // to go below what is already charged for.
        $cards = $this->service->catalogue($this->clinic('basic', 3));
        $this->assertSame([3, 3, 3], array_column($cards, 'blocks'));
        $this->assertSame([150.0, 150.0, 150.0], array_column($cards, 'extra_gb'));
    }

    public function test_the_plan_the_clinic_is_on_is_not_sold_to_it_again(): void
    {
        $this->assertSame([422, 'You are already on this plan.'],
            $this->refusal(fn () => $this->service->change($this->clinic('clinic'), 'clinic')));
    }

    public function test_an_administrator_never_moves_off_the_trial(): void
    {
        $this->assertSame([422, 'An administrator stays on the trial plan.'],
            $this->refusal(fn () => $this->service->change($this->clinic('trial', 0, null, true), 'pro')));
    }

    public function test_a_move_keeps_the_blocks_the_clinic_already_pays_for(): void
    {
        $this->uses(0);
        $this->assertSame(['plan' => 'pro', 'blocks' => 3, 'gb' => 300.0],
            $this->service->change($this->clinic('basic', 3), 'pro'));
    }

    public function test_a_move_takes_on_the_blocks_the_files_need(): void
    {
        $this->uses(40 * self::GB);
        // Down from Clinic to Basic with 40 GB of files: a block comes with it, so
        // the clinic is left with 55 GB rather than 5 — the files are never the
        // thing that gives way.
        $this->assertSame(['plan' => 'basic', 'blocks' => 1, 'gb' => 55.0],
            $this->service->change($this->clinic('clinic'), 'basic'));
    }

    public function test_a_move_needing_more_space_than_a_clinic_may_take_on_is_refused(): void
    {
        $this->uses(1100 * self::GB);
        $this->assertSame([422, 'Your files need more room than you can take on here. Write to us and we will sort it out.'],
            $this->refusal(fn () => $this->service->change($this->clinic('pro'), 'basic')));
    }

    public function test_the_allowance_keeps_the_room_an_administrator_gave(): void
    {
        // Basic with one block is 55 GB sold; 200 GB allowed makes 145 GB of it a
        // gift, and a gift follows the clinic onto another plan.
        $clinic = $this->clinic('basic', 1, 200 * self::GB);
        $this->assertSame((int) (345 * self::GB), PlanService::allowance($clinic, 'pro', 1));
    }

    public function test_an_account_given_nothing_is_left_on_whatever_its_plan_comes_with(): void
    {
        // Null, and not a number: nothing has been sold or given, so the column
        // keeps meaning "its plan's room" instead of being pinned to today's.
        $this->assertNull(PlanService::allowance($this->clinic('clinic'), 'basic', 0));
        // A block bought does pin it, to the room that block buys.
        $this->assertSame((int) (55 * self::GB), PlanService::allowance($this->clinic('clinic'), 'basic', 1));
    }

    public function test_moving_to_a_smaller_plan_brings_the_allowance_down_to_what_is_paid_for(): void
    {
        // 105 GB allowed on Clinic with one block: 100 GB of it sold, 5 GB a gift.
        $clinic = $this->clinic('clinic', 1, 105 * self::GB);
        // Basic with the same block sells 55 GB, and the 5 GB gift is still there.
        $this->assertSame((int) (60 * self::GB), PlanService::allowance($clinic, 'basic', 1));
    }
}
