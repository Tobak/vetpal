<?php

namespace Tests\Feature\Services;

use App\Models\User;
use App\Repositories\AccountEventRepository;
use App\Services\BillingService;
use App\Services\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * What a clinic's charging periods come to. A period starts the day it enters
 * a plan and lasts a month: the plan is charged whole, the space by whole
 * months of it, and the SMS it ordered inside the period.
 */
class BillingServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function billing(): BillingService
    {
        return app(BillingService::class);
    }

    /** The money of a period, in the order a bill reads. */
    private function money(array $period): array
    {
        return [$period['plan_eur'], $period['space_eur'], $period['sms_eur'], $period['total_eur']];
    }

    /**
     * A month added to the 31st is the end of the month after, never the 3rd
     * of the one past it: an account opened on the 31st of January is billed
     * 31 Jan – 27 Feb, then 28 Feb – 27 Mar, and the chain stays on the day it
     * started from instead of drifting a few days further every month.
     */
    public function test_a_period_from_the_end_of_a_month_doesnt_overflow_into_the_next(): void
    {
        Carbon::setTestNow('2026-01-31 00:00:00');
        $user = User::factory()->create(['created_at' => '2026-01-31 00:00:00']);

        Carbon::setTestNow('2026-04-10 09:00:00');
        $periods = array_reverse($this->billing()->periods($user->fresh())); // oldest first, as they ran

        $this->assertSame([
            ['2026-01-31', '2026-02-27'], // February has no 31st: a month on is the 28th
            ['2026-02-28', '2026-03-27'],
            ['2026-03-28', '2026-04-27'],
        ], array_map(fn (array $p) => [$p['from'], $p['to']], $periods));
        // Each one the plan, whole: the length of a period never changes that.
        $this->assertSame([15.0, 15.0, 15.0], array_column($periods, 'plan_eur'));
    }

    /**
     * A period is a month from the day a plan was entered, not a calendar
     * month: an account opened on the 10th of August is billed 10th to 9th.
     */
    public function test_a_period_runs_a_month_from_the_day_the_plan_was_entered(): void
    {
        Carbon::setTestNow('2026-08-10 12:00:00');
        $user = User::factory()->create(['created_at' => '2026-08-10 12:00:00']); // Basic, no space bought

        Carbon::setTestNow('2026-10-05 09:00:00');
        $periods = $this->billing()->periods($user->fresh());

        // Newest first, and the one that is running is the one today falls in.
        $this->assertSame([['2026-09-10', '2026-10-09'], ['2026-08-10', '2026-09-09']],
            array_map(fn (array $p) => [$p['from'], $p['to']], $periods));
        $this->assertSame([true, false], array_column($periods, 'estimate'));
        // Basic, whole, in both: nothing else was ever bought.
        $this->assertSame([15.0, 0.0, 0.0, 15.0], $this->money($periods[0]));
        $this->assertSame([15.0, 0.0, 0.0, 15.0], $this->money($periods[1]));
        $this->assertSame(['basic', 'basic'], array_column($periods, 'plan'));
    }

    /**
     * Space is charged from the moment it is ordered, not for the whole
     * period: a block taken on at the start of the 3rd day of a 30-day period
     * is charged for the 28 days that are left, and nothing for the 2 gone.
     */
    public function test_space_is_charged_only_from_the_day_it_is_ordered(): void
    {
        $events = app(AccountEventRepository::class);
        Carbon::setTestNow('2026-09-01 00:00:00');
        $user = User::factory()->create(['created_at' => '2026-09-01 00:00:00']);

        // On the 3rd, the clinic orders one block (50 GB, €4 a month) itself.
        Carbon::setTestNow('2026-09-03 00:00:00');
        $events->add($user->id, $user, 'space', '0', '1', 19);
        $user->forceFill(['paid_blocks' => 1])->save();

        Carbon::setTestNow('2026-10-05 12:00:00');
        $periods = $this->billing()->periods($user->fresh());
        $first = $periods[1];

        // 28 of the period's 30 days: €4 × 28 / 30, and not a cent for the first two.
        $this->assertSame(['2026-09-01', '2026-09-30'], [$first['from'], $first['to']]);
        $this->assertSame(round(4 * 28 / 30, 2), $first['space_eur']);
        $this->assertSame([15.0, 3.73, 0.0, 18.73], $this->money($first));
        // The space it had while the period lasted: 50 GB for 28 of its 30 days.
        $this->assertSame(round(50 * 28 / 30, 1), $first['space_gb']);

        // The period that followed had the block all along, so it pays for all of it.
        $this->assertSame([15.0, 4.0, 0.0, 19.0], $this->money($periods[0]));
        $this->assertSame(50.0, $periods[0]['space_gb']);
    }

    /**
     * Entering another plan starts a period of its own there and then: the one
     * that was running ends at that moment, and a month of the new plan
     * starts. The period left behind is charged for the days it was used, so
     * the same days are never paid for twice.
     */
    public function test_entering_another_plan_starts_a_period_of_its_own(): void
    {
        $events = app(AccountEventRepository::class);
        $admin = User::factory()->create(['name' => 'Διαχειριστής']);
        Carbon::setTestNow('2026-08-10 12:00:00');
        $user = User::factory()->create(['created_at' => '2026-08-10 12:00:00']);

        // On 16 September it is moved to Clinic and sold two blocks of space.
        Carbon::setTestNow('2026-09-16 00:00:00');
        $events->add($user->id, $admin, 'plan', 'basic', 'clinic', 37);
        $events->add($user->id, $admin, 'space', '0', '2', 37);
        // It orders 500 SMS itself (€38); the 100 we give it later are not a sale.
        Carbon::setTestNow('2026-09-20 10:00:00');
        $events->add($user->id, $user, 'sms', '0', '500', 37);
        Carbon::setTestNow('2026-09-25 10:00:00');
        $events->add($user->id, $admin, 'sms', '500', '600', 37);
        $user->forceFill(['plan' => 'clinic', 'paid_blocks' => 2])->save();

        Carbon::setTestNow('2026-10-20 09:00:00');
        $periods = $this->billing()->periods($user->fresh());

        // Four: two on Basic from the 10th, then Clinic from the 16th of September.
        $this->assertSame([
            ['2026-10-16', '2026-11-15'],   // running
            ['2026-09-16', '2026-10-15'],   // the month of Clinic it entered on the 16th
            ['2026-09-10', '2026-09-15'],   // cut short by entering Clinic
            ['2026-08-10', '2026-09-09'],
        ], array_map(fn (array $p) => [$p['from'], $p['to']], $periods));
        $this->assertSame(['clinic', 'clinic', 'basic', 'basic'], array_column($periods, 'plan'));

        // The running one: Clinic and its two blocks, whole.
        $this->assertSame([29.0, 8.0, 0.0, 37.0], $this->money($periods[0]));
        $this->assertTrue($periods[0]['estimate']);
        // The one it entered Clinic for: the two blocks all month, and the package it ordered.
        $this->assertSame([29.0, 8.0, 38.0, 75.0], $this->money($periods[1]));
        // The Basic period it left on the sixth day: six of its 30 days, so a fifth
        // of Basic (EUR 15 / 5), and not a whole month of a plan it stopped using.
        $this->assertSame([3.0, 0.0, 0.0, 3.0], $this->money($periods[2]));
        // The one before it ran its month out, so that one is whole.
        $this->assertSame([15.0, 0.0, 0.0, 15.0], $this->money($periods[3]));
    }

    /**
     * Space is charged by whole months: a period another plan cut short pays
     * its space whole all the same, and so does the period that takes over.
     * Only the first period a block is held in is a share of anything — and
     * that share runs to the end of the month that period began, which is
     * exactly what the clinic paid up front when it took the block on, so
     * cutting the period short afterwards can neither take it back nor charge
     * those days twice.
     *
     * The plan is the other way round, and stays so: a period left early is
     * charged only for the days it was used, because the plan is dropped for
     * the one being entered. The space is not dropped — it is carried into
     * the new period, which charges it a month of its own.
     */
    public function test_space_is_charged_by_whole_months_however_a_period_went(): void
    {
        $events = app(AccountEventRepository::class);
        Carbon::setTestNow('2026-09-01 00:00:00');
        $user = User::factory()->create(['created_at' => '2026-09-01 00:00:00']); // Basic

        // On the 3rd it buys a block and pays for the rest of the month: 28 of 30 days.
        Carbon::setTestNow('2026-09-03 00:00:00');
        $paid = $this->billing()->spaceUpFront($user->fresh(), 1)['cents'];
        $this->assertSame((int) round(400 * 28 / 30), $paid);
        $events->add($user->id, $user, 'space', '0', '1', 19);
        $user->forceFill(['paid_blocks' => 1])->save();

        // Then two plans in a row, each one cutting the period that was running short.
        Carbon::setTestNow('2026-09-20 00:00:00');
        $events->add($user->id, $user, 'plan', 'basic', 'clinic', 33);
        $user->forceFill(['plan' => 'clinic'])->save();
        Carbon::setTestNow('2026-10-05 00:00:00');
        $events->add($user->id, $user, 'plan', 'clinic', 'pro', 53);
        $user->forceFill(['plan' => 'pro'])->save();

        Carbon::setTestNow('2026-10-10 12:00:00');
        $periods = array_reverse($this->billing()->periods($user->fresh())); // oldest first

        $this->assertSame([
            ['2026-09-01', '2026-09-19'], // cut short on the 20th by entering Clinic
            ['2026-09-20', '2026-10-04'], // and that one on the 5th by entering Pro
            ['2026-10-05', '2026-11-04'], // running
        ], array_map(fn (array $p) => [$p['from'], $p['to']], $periods));

        // The block's own first period: the 28 days of the month it was paid for,
        // and not the 17 it had before another plan ended the period. Basic for the
        // 19 days it was used (EUR 15 × 19 / 30).
        $this->assertSame([9.5, round($paid / 100, 2), 0.0, 9.5 + round($paid / 100, 2)],
            $this->money($periods[0]));
        // Fifteen days of Clinic, and the block whole: a month of space sold is a
        // month of space charged, however long the period that holds it lasted.
        $this->assertSame([14.5, 4.0, 0.0, 18.5], $this->money($periods[1]));
        // And every month after that, the same block for the same EUR 4.
        $this->assertSame([49.0, 4.0, 0.0, 53.0], $this->money($periods[2]));
    }

    /**
     * And no block is ever charged twice in one month: space dropped and taken
     * on again inside a period comes to a month of the blocks the clinic held,
     * never more — an increase pays only for what it takes the clinic above
     * the most it has already been charged for inside the period.
     */
    public function test_space_dropped_and_taken_on_again_is_still_one_month(): void
    {
        $events = app(AccountEventRepository::class);
        $admin = User::factory()->create(['name' => 'Διαχειριστής']);
        Carbon::setTestNow('2026-09-01 00:00:00');
        $user = User::factory()->create(['created_at' => '2026-09-01 00:00:00']);
        $user->forceFill(['paid_blocks' => 2])->save(); // two blocks from the first day

        // An administrator takes one off on the 10th and puts it back on the 20th.
        Carbon::setTestNow('2026-09-10 00:00:00');
        $events->add($user->id, $admin, 'space', '2', '1', 19);
        Carbon::setTestNow('2026-09-20 00:00:00');
        $events->add($user->id, $admin, 'space', '1', '2', 23);

        // The two blocks the period began with, whole — and not a cent more for the
        // one handed back, whose month had been charged once already.
        Carbon::setTestNow('2026-09-25 12:00:00');
        $this->assertSame([15.0, 8.0, 0.0, 23.0], $this->money($this->billing()->periods($user->fresh())[0]));
    }

    /**
     * What the clinic will be charged next month: the plan whole and a whole
     * month of the space it holds now, priced like any other period — the
     * figure it can be told precisely because space is charged by whole
     * months.
     *
     * Nothing where there is no next month to charge: an account of ours, and
     * a subscription that ends with the period that is running.
     */
    public function test_what_the_next_month_will_come_to(): void
    {
        Carbon::setTestNow('2026-09-01 00:00:00');
        $user = User::factory()->create(['created_at' => '2026-09-01 00:00:00']);
        $user->forceFill(['plan' => 'clinic', 'paid_blocks' => 2])->save();

        // The period running is 1–31 October, so the next month is November's.
        Carbon::setTestNow('2026-10-20 12:00:00');
        $next = $this->billing()->next($user->fresh());

        $this->assertNotNull($next);
        $this->assertSame(['2026-11-01', '2026-11-30'], [$next['from'], $next['to']]);
        $this->assertSame(['clinic', true], [$next['plan'], $next['estimate']]);
        // Clinic whole, both blocks for a whole month, and no SMS: none can have
        // been ordered in a month that has not begun.
        $this->assertSame([29.0, 8.0, 0.0, 37.0], $this->money($next));
        $this->assertSame(100.0, $next['space_gb']);

        // We run VetPal rather than buy it: our own account has no next month.
        $admin = User::factory()->create(['is_admin' => true, 'created_at' => '2026-09-01 00:00:00']);
        $this->assertNull($this->billing()->next($admin->fresh()));

        // Nor has a subscription ending with the period that is running: a
        // cancellation and a trial both end on a period's own last day, and the
        // month after it is one the clinic is not subscribed for.
        $user->forceFill(['ends_at' => '2026-11-01 00:00:00'])->save();
        $this->assertNull($this->billing()->next($user->fresh()));
    }

    /** With nothing ever logged, every period is simply what the account is on now. */
    public function test_an_account_that_never_changed_pays_its_plan(): void
    {
        Carbon::setTestNow('2026-09-01 00:00:00');
        $user = User::factory()->create(['created_at' => '2026-09-01 00:00:00']);
        $user->forceFill(['plan' => 'pro', 'paid_blocks' => 1])->save();

        Carbon::setTestNow('2026-10-29 12:00:00');
        $periods = $this->billing()->periods($user->fresh(), 3);

        $this->assertCount(2, $periods);
        foreach ($periods as $period) {
            $this->assertSame([49.0, 4.0, 0.0, 53.0], $this->money($period));
            $this->assertSame(50.0, $period['space_gb']);
        }
        $this->assertSame([true, false], array_column($periods, 'estimate'));

        // A trial costs nothing at all.
        $trial = User::factory()->create(['created_at' => '2026-10-01 00:00:00']);
        $trial->forceFill(['plan' => 'trial'])->save();
        $this->assertSame([0.0], array_column($this->billing()->periods($trial->fresh()), 'total_eur'));
    }

    /** We run VetPal rather than buy it: an administrator's own account is never charged. */
    public function test_an_administrator_is_not_charged(): void
    {
        Carbon::setTestNow('2026-09-01 00:00:00');
        $admin = User::factory()->create(['created_at' => '2026-09-01 00:00:00']);
        $admin->forceFill(['plan' => 'pro', 'paid_blocks' => 2, 'is_admin' => true])->save();

        Carbon::setTestNow('2026-10-29 12:00:00');
        $this->assertSame([], $this->billing()->periods($admin->fresh()));

        // The very same account, were it a clinic, would have two periods to pay for.
        $admin->forceFill(['is_admin' => false])->save();
        $this->assertCount(2, $this->billing()->periods($admin->fresh()));
    }

    /**
     * What space taken on right now costs up front: the share of the running
     * period that is still to come. It is the same money that period's own
     * space line holds once the space is held — paid early, never twice
     * (App\Services\OrderService).
     */
    public function test_what_space_taken_on_now_costs_for_the_rest_of_the_period(): void
    {
        Carbon::setTestNow('2026-09-01 00:00:00');
        $user = User::factory()->create(['created_at' => '2026-09-01 00:00:00']);

        // Noon on the 16th of a 30-day period, so 14 days and 12 hours are left.
        Carbon::setTestNow('2026-09-16 12:00:00');
        $quote = $this->billing()->spaceUpFront($user->fresh(), 2);

        // Two blocks at EUR 4 for a whole month, times the 14.5 days of 30 left.
        $this->assertSame((int) round(2 * 4 * 100 * 14.5 / 30), $quote['cents']);
        $this->assertSame('2026-09-30', $quote['until']);

        // And once it is held, the period charges exactly that and no more.
        app(AccountEventRepository::class)->add($user->id, $user, 'space', '0', '2', 23);
        $user->forceFill(['paid_blocks' => 2])->save();
        $this->assertSame(round($quote['cents'] / 100, 2),
            (float) $this->billing()->periods($user->fresh())[0]['space_eur']);

        // Nothing to pay up front on an account of ours: it is never charged at all.
        $admin = User::factory()->create(['is_admin' => true, 'created_at' => '2026-09-01 00:00:00']);
        $this->assertSame(['cents' => 0, 'until' => ''], $this->billing()->spaceUpFront($admin->fresh(), 2));
    }

    /**
     * What entering a plan costs up front: the whole of the period it starts,
     * because that period begins today — so unlike space there is no share of
     * anything to work out for the plan itself.
     *
     * The space beside it is the period's own space line all the same: blocks
     * the clinic already holds are held from the period's first instant and
     * cost a whole month, while blocks taken on by this very payment are held
     * from now and cost the rest of it.
     */
    public function test_what_entering_a_plan_costs_up_front(): void
    {
        Carbon::setTestNow('2026-09-01 00:00:00');
        $user = User::factory()->create(['created_at' => '2026-09-01 00:00:00']);

        // Noon on the 16th. The period the move starts is its own: 16 September
        // to 15 October, so 29 days and 12 hours of its 30 are still to come.
        Carbon::setTestNow('2026-09-16 12:00:00');
        // Nothing held and nothing taken on: the plan, whole, and its own month.
        $this->assertSame(['cents' => 2900, 'until' => '2026-10-15'],
            $this->billing()->planUpFront($user->fresh(), 'clinic', 0));

        // One block already paid for: a whole month of it on top, since it is held
        // from the moment the new period begins (midnight today).
        $user->forceFill(['paid_blocks' => 1])->save();
        $this->assertSame(2900 + 400, $this->billing()->planUpFront($user->fresh(), 'clinic', 1)['cents']);

        // A second block taken on by this payment is held only from now, so it
        // costs the rest of the period — all but the half day already gone.
        $this->assertSame(2900 + 400 + (int) round(400 * 29.5 / 30),
            $this->billing()->planUpFront($user->fresh(), 'clinic', 2)['cents']);
    }

    /**
     * And that figure is the new period's own plan and space lines: the same
     * money read back out of the account's log, never a charge beside them.
     */
    public function test_what_is_paid_for_a_plan_is_the_new_periods_own_lines(): void
    {
        Carbon::setTestNow('2026-09-01 00:00:00');
        $user = User::factory()->create(['created_at' => '2026-09-01 00:00:00']);

        Carbon::setTestNow('2026-09-16 12:00:00');
        $user->forceFill(['paid_blocks' => 1])->save();
        $quote = $this->billing()->planUpFront($user->fresh(), 'clinic', 1);

        // The plan entered, as App\Services\ProfileService::changePlan writes it.
        app(AccountEventRepository::class)->add($user->id, $user, 'plan', 'basic', 'clinic', 33);
        $user->forceFill(['plan' => 'clinic'])->save();

        $running = $this->billing()->periods($user->fresh())[0];
        $this->assertSame(['2026-09-16', 'clinic'], [$running['from'], $running['plan']]);
        $this->assertSame(round($quote['cents'] / 100, 2), (float) $running['total_eur']);
        $this->assertSame($quote['until'], $running['to']);
    }

    public function test_what_a_number_of_sms_costs(): void
    {
        // The packages at their own price (plans.txt), to the cent.
        $this->assertSame([800, 3800, 7200], array_map(fn (int $n) => SmsService::priceCents($n), [100, 500, 1000]));
        // Any other number at the best price per SMS we sell (1000 for €72 → 7.2c).
        $this->assertSame(1800, SmsService::priceCents(250));
        $this->assertSame([0, 0], [SmsService::priceCents(0), SmsService::priceCents(-100)]);
    }
}
