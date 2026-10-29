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
 * a plan and lasts a month: the plan is charged whole, the space for as long
 * as it was actually held, and the SMS it ordered inside the period.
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
        // It orders 500 SMS itself (€27); the 100 we give it later are not a sale.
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
        $this->assertSame([29.0, 8.0, 27.0, 64.0], $this->money($periods[1]));
        // The Basic period it left on the sixth day: six of its 30 days, so a fifth
        // of Basic (EUR 15 / 5), and not a whole month of a plan it stopped using.
        $this->assertSame([3.0, 0.0, 0.0, 3.0], $this->money($periods[2]));
        // The one before it ran its month out, so that one is whole.
        $this->assertSame([15.0, 0.0, 0.0, 15.0], $this->money($periods[3]));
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

    public function test_what_a_number_of_sms_costs(): void
    {
        // The packages at their own price (plans.txt), to the cent.
        $this->assertSame([600, 2700, 5000], array_map(fn (int $n) => SmsService::priceCents($n), [100, 500, 1000]));
        // Any other number at the best price per SMS we sell (1000 for €50 → 5c).
        $this->assertSame(1250, SmsService::priceCents(250));
        $this->assertSame([0, 0], [SmsService::priceCents(0), SmsService::priceCents(-100)]);
    }
}
