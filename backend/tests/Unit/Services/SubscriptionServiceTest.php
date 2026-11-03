<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\AccountEventRepository;
use App\Repositories\UserRepository;
use App\Services\BillingService;
use App\Services\PlanService;
use App\Services\SubscriptionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Leaving, with the rows mocked: what is written, what is refused, and the
 * three dates the clinic is told.
 *
 * The clock is frozen, since every answer here is a date.
 */
class SubscriptionServiceTest extends TestCase
{
    /** @var MockInterface&UserRepository */
    private MockInterface $users;

    /** @var MockInterface&AccountEventRepository */
    private MockInterface $events;

    /** @var MockInterface&BillingService */
    private MockInterface $billing;

    /** @var MockInterface&PlanService */
    private MockInterface $plans;

    private SubscriptionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Carbon::setTestNow('2026-11-03 12:00:00');
        $this->users = Mockery::mock(UserRepository::class);
        $this->events = Mockery::mock(AccountEventRepository::class);
        $this->billing = Mockery::mock(BillingService::class);
        $this->plans = Mockery::mock(PlanService::class);
        $this->service = new SubscriptionService($this->users, $this->events, $this->billing, $this->plans);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A clinic as these rules read it: its plan, its blocks, and when it ends. */
    private function clinic(?string $endsAt = null, bool $admin = false): User
    {
        $clinic = new User;
        $clinic->id = 7;
        $clinic->plan = 'clinic';
        $clinic->paid_blocks = 2;
        $clinic->is_admin = $admin;
        $clinic->ends_at = $endsAt;

        return $clinic;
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

    public function test_it_ends_with_the_period_the_clinic_has_paid_for(): void
    {
        // The period that is running ends at midnight on 1 December, so the last
        // day the clinic works is 30 November.
        $this->billing->shouldReceive('endOfRunningPeriod')->once()
            ->andReturn(CarbonImmutable::parse('2026-12-01 00:00:00'));
        $clinic = $this->clinic();
        // The repository writes through the row itself, which is why the service
        // reads the answer off it without going back to the database.
        $this->users->shouldReceive('setEndsAt')->once()->with($clinic, '2026-12-01 00:00:00')
            ->andReturnUsing(fn (User $user, ?string $at) => $user->ends_at = $at);
        // A line in the account's log, with the rate it still has: Clinic and two
        // blocks. Its kind is its own, so no rate is rebuilt from it.
        $this->events->shouldReceive('add')->once()->with(7, $clinic, 'end', null, '2026-11-30', 37);

        $this->assertSame(['ends_at' => '2026-11-30', 'ended' => false, 'keeps_until' => '2027-01-29'],
            $this->service->cancel($clinic));
    }

    public function test_an_administrators_account_has_nothing_to_end(): void
    {
        $this->assertSame([422, 'An administrator stays on the trial plan.'],
            $this->refusal(fn () => $this->service->cancel($this->clinic(null, true))));
    }

    public function test_a_subscription_that_is_already_ending_is_not_ended_again(): void
    {
        $this->assertSame([422, 'Your subscription is already ending on 2026-11-30.'],
            $this->refusal(fn () => $this->service->cancel($this->clinic('2026-12-01 00:00:00'))));
    }

    public function test_taking_it_back_clears_the_day_and_says_so_in_the_log(): void
    {
        $clinic = $this->clinic('2026-12-01 00:00:00');
        $this->users->shouldReceive('setEndsAt')->once()->with($clinic, null)
            ->andReturnUsing(fn (User $user, ?string $at) => $user->ends_at = $at);
        // The mirror of the line that ended it: from the day it was ending, to nothing.
        $this->events->shouldReceive('add')->once()->with(7, $clinic, 'end', '2026-11-30', null, 37);

        $this->assertSame(['ends_at' => null, 'ended' => false, 'keeps_until' => null], $this->service->keep($clinic));
    }

    public function test_there_is_nothing_to_take_back_before_it_is_ending(): void
    {
        $this->assertSame([422, 'Your subscription is not ending.'],
            $this->refusal(fn () => $this->service->keep($this->clinic())));
    }

    public function test_once_it_has_ended_the_way_back_is_a_plan(): void
    {
        $this->assertSame([422, 'Your subscription has already ended. Choose a plan to come back.'],
            $this->refusal(fn () => $this->service->keep($this->clinic('2026-11-01 00:00:00'))));
    }

    public function test_what_the_clinic_is_told_about_where_it_stands(): void
    {
        // Nothing at all for one that has not cancelled.
        $this->assertSame(['ends_at' => null, 'ended' => false, 'keeps_until' => null],
            $this->service->state($this->clinic()));
        // Ending ahead: the last day it works, and the day its records are kept to.
        $this->assertSame(['ends_at' => '2026-11-30', 'ended' => false, 'keeps_until' => '2027-01-29'],
            $this->service->state($this->clinic('2026-12-01 00:00:00')));
        // And ended: the same two dates, with the answer the lock reads.
        $this->assertSame(['ends_at' => '2026-10-31', 'ended' => true, 'keeps_until' => '2026-12-30'],
            $this->service->state($this->clinic('2026-11-01 00:00:00')));
    }

    public function test_the_end_is_the_moment_after_the_last_day(): void
    {
        // The instant it ends is not the day the clinic is told: a period's own
        // `to` is the last day it covers (App\Services\BillingService::bill).
        $this->assertFalse(SubscriptionService::ended($this->clinic('2026-11-03 12:00:01')));
        $this->assertTrue(SubscriptionService::ended($this->clinic('2026-11-03 12:00:00')));
        $this->assertFalse(SubscriptionService::ended($this->clinic()));
    }

    public function test_the_grace_period_is_counted_from_the_end(): void
    {
        $this->users->shouldReceive('endedBefore')->once()->with('2026-09-04 12:00:00', null)->andReturn([]);
        $this->assertSame([], $this->service->purgeable());
        // 60 days: the records of a clinic that ended on 4 September are the
        // first that may go, and one id can be asked for on its own.
        $this->assertSame(60, SubscriptionService::GRACE_DAYS);
        $this->users->shouldReceive('endedBefore')->once()->with('2026-09-04 12:00:00', 7)->andReturn([]);
        $this->assertSame([], $this->service->purgeable(7));
    }
}
