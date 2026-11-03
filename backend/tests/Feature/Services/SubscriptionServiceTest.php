<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Services\BillingService;
use App\Services\PlanService;
use App\Services\ProfileService;
use App\Services\SubscriptionService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Leaving against the real database: the day it ends really is the end of the
 * period the clinic had paid for, the bill stops there and not a day further,
 * and taking it back leaves a subscription that was never interrupted.
 *
 * The clock is frozen: the account's first period runs from 1 November and it
 * is noon on the 3rd.
 */
class SubscriptionServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $clinic;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Carbon::setTestNow('2026-11-03 12:00:00');
        $this->clinic = User::factory()->create();
        $this->clinic->forceFill(['created_at' => '2026-11-01 00:00:00', 'plan' => 'clinic'])->save();
        // What App\Http\Middleware\UseTenant does on every request: starting a
        // trial measures the clinic's own files, which are read per clinic.
        Tenant::set((int) $this->clinic->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function service(): SubscriptionService
    {
        return app(SubscriptionService::class);
    }

    /** The clinic's periods, oldest first: the plan, what it comes to, and whether it is still running. */
    private function periods(): array
    {
        return array_map(fn (array $p) => [$p['from'], $p['to'], (float) $p['total_eur'], $p['estimate']],
            array_reverse(app(BillingService::class)->periods($this->clinic->fresh())));
    }

    /** The account's log, oldest first. */
    private function log(): array
    {
        return array_map(fn (object $e) => [$e->kind, $e->from, $e->to],
            DB::table('account_events')->where('user_id', $this->clinic->id)->orderBy('id')->get()->all());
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

    public function test_the_day_it_ends_is_the_last_day_of_the_period_already_paid_for(): void
    {
        // The period runs 1–30 November, so that is where the subscription ends.
        $state = $this->service()->cancel($this->clinic->fresh());

        $this->assertSame(['ends_at' => '2026-11-30', 'ended' => false, 'keeps_until' => '2027-01-29'], $state);
        $this->assertSame('2026-12-01 00:00:00', (string) $this->clinic->fresh()->ends_at);
        $this->assertSame([['end', null, '2026-11-30']], $this->log());
    }

    public function test_nothing_changes_until_the_day_comes(): void
    {
        $this->service()->cancel($this->clinic->fresh());

        // The period it is leaving is charged whole — it was paid whole — and it
        // is still the one that is running.
        $this->assertSame([['2026-11-01', '2026-11-30', 29.0, true]], $this->periods());
    }

    public function test_the_bill_stops_at_the_end_and_the_last_period_is_not_an_estimate(): void
    {
        $this->service()->cancel($this->clinic->fresh());

        // A fortnight after the end: the November period is complete and no
        // December one was ever made, however long ago it ran out.
        Carbon::setTestNow('2026-12-15 09:00:00');
        $this->assertSame([['2026-11-01', '2026-11-30', 29.0, false]], $this->periods());
        $this->assertTrue(SubscriptionService::ended($this->clinic->fresh()));

        Carbon::setTestNow('2027-06-01 09:00:00');
        $this->assertSame([['2026-11-01', '2026-11-30', 29.0, false]], $this->periods());
    }

    public function test_taking_it_back_leaves_a_subscription_that_was_never_interrupted(): void
    {
        $this->service()->cancel($this->clinic->fresh());
        $this->service()->keep($this->clinic->fresh());

        $this->assertNull($this->clinic->fresh()->ends_at);
        $this->assertSame([['end', null, '2026-11-30'], ['end', '2026-11-30', null]], $this->log());

        // And the months go on being made, as if nothing had been pressed.
        Carbon::setTestNow('2026-12-15 09:00:00');
        $this->assertSame([
            ['2026-11-01', '2026-11-30', 29.0, false],
            ['2026-12-01', '2026-12-31', 29.0, true],
        ], $this->periods());
    }

    public function test_coming_back_on_a_plan_takes_the_ending_back_by_itself(): void
    {
        $this->service()->cancel($this->clinic->fresh());
        Carbon::setTestNow('2026-12-15 09:00:00'); // the subscription has run out

        // Buying a plan is a new subscription (App\Services\ProfileService::changePlan).
        // It answers with how full the clinic is, which is read per clinic, as
        // App\Http\Middleware\UseTenant does on every request.
        Tenant::set((int) $this->clinic->id);
        app(ProfileService::class)->changePlan($this->clinic->fresh(), 'pro', 0);

        $saved = $this->clinic->fresh();
        $this->assertNull($saved->ends_at);
        $this->assertFalse(SubscriptionService::ended($saved));
        // The period it starts is the new plan's, from the day it was bought.
        $this->assertSame(['2026-12-15', '2027-01-14', 49.0, true], $this->periods()[1]);
    }

    /**
     * The point of the whole shape: a clinic that left and came back is not
     * billed for the months it was locked out. The chain of periods jumps the
     * stretch it was not subscribed for and starts again on the day it came
     * back (App\Services\BillingService::gaps).
     */
    public function test_the_months_the_clinic_was_gone_are_not_billed(): void
    {
        $this->service()->cancel($this->clinic->fresh());

        // Half a year later it comes back on Pro.
        Carbon::setTestNow('2027-05-20 10:00:00');
        Tenant::set((int) $this->clinic->id);
        app(ProfileService::class)->changePlan($this->clinic->fresh(), 'pro', 0);

        // November, which it had paid for, and then nothing until May.
        $this->assertSame([
            ['2026-11-01', '2026-11-30', 29.0, false],
            ['2027-05-20', '2027-06-19', 49.0, true],
        ], $this->periods());
        // The log holds both ends of the stretch: the day it was ending, and the
        // day that ending was taken back by buying a plan.
        $this->assertSame([
            ['end', null, '2026-11-30'],
            ['end', '2026-11-30', null],
            ['plan', 'clinic', 'pro'],
        ], $this->log());
    }

    /**
     * The common way back: a clinic whose subscription ran out is still ON the
     * plan it left, and buying that very plan again is what it presses. It is
     * a purchase, not a no-op — it starts a charging period and clears the
     * ending — so the one rule that refuses the plan a clinic is already on
     * makes an exception of it (App\Services\PlanService::change).
     */
    public function test_a_clinic_comes_back_on_the_plan_it_left(): void
    {
        $this->service()->cancel($this->clinic->fresh());
        Carbon::setTestNow('2026-12-15 09:00:00');
        Tenant::set((int) $this->clinic->id);

        // On a plan it is not on, it would have been allowed anyway; this is the
        // same plan, which before this was refused as "you are already on it".
        $move = app(PlanService::class)->change($this->clinic->fresh(), 'clinic');
        $this->assertSame(['plan' => 'clinic', 'blocks' => 0, 'gb' => 50.0], $move);

        app(ProfileService::class)->changePlan($this->clinic->fresh(), 'clinic', 0);
        $this->assertNull($this->clinic->fresh()->ends_at);
        // One line, and it is the ending taken back: the plan did not move, and
        // the log is a record of changes.
        $this->assertSame([['end', null, '2026-11-30'], ['end', '2026-11-30', null]], $this->log());
        // The months it was gone are billed to nobody, and the new one runs from today.
        $this->assertSame([
            ['2026-11-01', '2026-11-30', 29.0, false],
            ['2026-12-15', '2027-01-14', 29.0, true],
        ], $this->periods());
    }

    /**
     * The trial: a month of Clinic's features for nothing, taken once. It ends
     * the way a cancelled subscription does, which is why it lives in this
     * service — the day is written in the same column and everything after it
     * is what a clinic that has left already meets.
     */
    public function test_a_clinic_starts_its_trial_and_it_ends_a_month_on(): void
    {
        $state = $this->service()->startTrial($this->clinic->fresh());

        $saved = $this->clinic->fresh();
        $this->assertSame('trial', (string) $saved->plan);
        // Entered on 3 November, so the month runs to the end of 2 December.
        $this->assertSame('2026-12-03 00:00:00', (string) $saved->ends_at);
        $this->assertSame(['trial', '2026-12-02', false, '2027-01-31'],
            [$state['plan'], $state['ends_at'], $state['ended'], $state['keeps_until']]);
        // The plan it entered, and the day it is ending: the two lines billing
        // and the lock read (the space did not move, so there is no third).
        $this->assertSame([['plan', 'clinic', 'trial'], ['end', null, '2026-12-02']], $this->log());
        // Two periods: the few days of the plan it was on, and the trial's own
        // month, free, running to that day and no further.
        $this->assertSame([
            ['2026-11-01', '2026-11-02', round(29 * 2 / 30, 2), false],   // the plan it left, for its two days
            ['2026-11-03', '2026-12-02', 0.0, true],                      // the trial's own month, free
        ], $this->periods());
        // And months later there is still nothing after it.
        Carbon::setTestNow('2027-02-01 09:00:00');
        $this->assertSame(['2026-11-03', '2026-12-02', 0.0, false], $this->periods()[1]);
        $this->assertCount(2, $this->periods());
    }

    public function test_a_trial_is_taken_once_and_never_again(): void
    {
        $this->service()->startTrial($this->clinic->fresh());
        $this->assertFalse($this->service()->mayTrial($this->clinic->fresh()));

        // Even once it is over and the clinic has come back on a plan: the log
        // remembers that it has changed plan, which is the whole of the rule.
        Carbon::setTestNow('2026-12-20 09:00:00');
        Tenant::set((int) $this->clinic->id);
        app(ProfileService::class)->changePlan($this->clinic->fresh(), 'clinic', 0);
        $this->assertFalse($this->service()->mayTrial($this->clinic->fresh()));
        try {
            $this->service()->startTrial($this->clinic->fresh());
            $this->fail('took a second trial');
        } catch (RecordException $e) {
            $this->assertSame('A trial is only for the start of a subscription, and this account has already changed plan.',
                $e->errors[0]);
        }
    }

    public function test_the_trials_own_end_is_not_a_cancellation_to_take_back(): void
    {
        $this->service()->startTrial($this->clinic->fresh());

        // Neither half of leaving applies to it: it ends by itself, and what is
        // left is to choose a plan.
        $this->assertSame([422, 'Your trial ends on 2026-12-02. Choose a plan to go on.'],
            $this->refusal(fn () => $this->service()->keep($this->clinic->fresh())));
        $this->assertSame([422, 'Your subscription is already ending on 2026-12-02.'],
            $this->refusal(fn () => $this->service()->cancel($this->clinic->fresh())));
    }

    public function test_a_lapsed_trial_closes_the_clinic_and_is_purged_like_any_other(): void
    {
        $this->service()->startTrial($this->clinic->fresh());

        Carbon::setTestNow('2026-12-03 00:00:01');
        $this->assertTrue(SubscriptionService::ended($this->clinic->fresh()));
        // 60 days of records after it, then the command may take them.
        Carbon::setTestNow('2027-01-20 09:00:00');
        $this->assertSame([], $this->service()->purgeable());
        Carbon::setTestNow('2027-02-01 09:00:00');
        $this->assertSame([$this->clinic->id], array_map(fn (User $u) => $u->id, $this->service()->purgeable()));
    }

    public function test_an_administrators_account_takes_no_trial(): void
    {
        $this->clinic->forceFill(['is_admin' => true])->save();

        $this->assertFalse($this->service()->mayTrial($this->clinic->fresh()));
        $this->assertSame([422, 'An administrator stays on the trial plan.'],
            $this->refusal(fn () => $this->service()->startTrial($this->clinic->fresh())));
    }

    public function test_only_a_clinic_whose_grace_period_is_over_may_be_purged(): void
    {
        $this->service()->cancel($this->clinic->fresh());
        $other = User::factory()->create(['email' => 'other@example.com']);

        // On the day it ends, and a month after it, there is nothing to delete.
        // (Each answer in a variable of its own: PHPStan reads two identical
        // calls as the same value and calls the second comparison impossible.)
        $onTheDay = $this->service()->purgeable();
        Carbon::setTestNow('2026-12-31 09:00:00');
        $aMonthOn = $this->service()->purgeable();
        $this->assertSame([[], []], [$onTheDay, $aMonthOn]);

        // 60 days after the end (1 December), which is 30 January.
        Carbon::setTestNow('2027-01-30 09:00:00');
        $ids = array_map(fn (User $u) => $u->id, $this->service()->purgeable());
        // And never a clinic that has not cancelled.
        $this->assertSame([$this->clinic->id], $ids);
        $this->assertNotContains($other->id, $ids);
    }

    public function test_an_administrators_account_is_never_purgeable(): void
    {
        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $admin->forceFill(['is_admin' => true, 'ends_at' => '2026-01-01 00:00:00'])->save();

        $this->assertSame([], $this->service()->purgeable());
    }

    public function test_a_colleague_of_a_clinic_is_never_purgeable_on_their_own(): void
    {
        // A colleague's row carries no subscription; the clinic's does.
        $nurse = User::factory()->create(['email' => 'nurse@example.com']);
        $nurse->forceFill(['clinic_id' => $this->clinic->id, 'ends_at' => '2026-01-01 00:00:00'])->save();

        $this->assertSame([], $this->service()->purgeable());
    }
}
