<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\SmsRepository;
use App\Services\BillingService;
use App\Services\OrderService;
use App\Services\SmsService;
use App\Services\StorageService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Buying against the real database: that picking adds nothing, that paying
 * adds it exactly once however many times the button is pressed, and that
 * what was bought still reaches the bill — the package in full, the space as
 * the rest of the period it was taken on in.
 *
 * The clock is frozen so the share of the period is an exact figure: the
 * account's month runs 1–30 November and it is noon on the 2nd, so 95% of it
 * is still to come (28 days and 12 hours of 30 days).
 */
class OrderServiceTest extends TestCase
{
    use RefreshDatabase;

    /** Two blocks on top of Basic's 5 GB. */
    private const GB = 105;

    /** 2 blocks × €4 × 95% of the month left. */
    private const UP_FRONT = 7.6;

    private User $clinic;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Carbon::setTestNow('2026-11-02 12:00:00');
        $this->clinic = User::factory()->create();
        $this->clinic->forceFill(['created_at' => '2026-11-01 00:00:00'])->save();
        // What App\Http\Middleware\UseTenant does on every request: how full the
        // space is, which paying for space answers with, is read per clinic.
        Tenant::set((int) $this->clinic->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function service(): OrderService
    {
        return app(OrderService::class);
    }

    /** What the row holds: given, sent. */
    private function counts(): array
    {
        $row = app(SmsRepository::class)->counts((int) $this->clinic->id);

        return [(int) $row->sms_credits, (int) $row->sms_used];
    }

    /** What the row holds of its space: the blocks it is charged for, and its allowance in GB. */
    private function space(): array
    {
        $row = $this->clinic->fresh();

        return [(int) $row->paid_blocks, $row->storage_limit === null ? null : round($row->storage_limit / 1024 ** 3, 2)];
    }

    private function events(): array
    {
        return DB::table('account_events')->where('user_id', $this->clinic->id)->orderBy('id')->get()->all();
    }

    private function orders(): int
    {
        return DB::table('orders')->where('user_id', $this->clinic->id)->count();
    }

    public function test_picking_a_package_adds_nothing_until_it_is_paid_for(): void
    {
        $order = $this->service()->startSms($this->clinic->fresh(), 500);

        // An order, and not a single message yet — this is the whole change.
        $this->assertSame([0, 0], $this->counts());
        $this->assertSame([], $this->events());
        $this->assertSame(['sms', 500, 38.0], [$order['kind'], $order['sms'], $order['price_eur']]);

        $row = DB::table('orders')->where('user_id', $this->clinic->id)->first();
        $this->assertNotNull($row);
        // What is kept is the hash; the token itself exists only in the answer.
        $this->assertSame(hash('sha256', $order['token']), $row->token);
        $this->assertSame([3800, 'sms'], [(int) $row->price_cents, $row->kind]);
        $this->assertNull($row->paid_at);
    }

    public function test_paying_adds_the_messages_and_writes_one_line_in_the_accounts_log(): void
    {
        $order = $this->service()->startSms($this->clinic->fresh(), 500);

        $paid = $this->service()->pay($this->clinic->fresh(), $order['token']);

        $this->assertSame(['sms', 500], [$paid['kind'], $paid['sms']['left']]);
        $this->assertSame([500, 0], $this->counts());

        $rows = $this->events();
        $this->assertCount(1, $rows);
        // Bought by the clinic itself, which is what makes it billable.
        $this->assertSame(['sms', '0', '500', (int) $this->clinic->id],
            [$rows[0]->kind, $rows[0]->from, $rows[0]->to, (int) $rows[0]->by_user_id]);
    }

    public function test_pressing_pay_twice_adds_the_package_once(): void
    {
        $order = $this->service()->startSms($this->clinic->fresh(), 1000);
        $this->service()->pay($this->clinic->fresh(), $order['token']);

        // The second request loses the one conditional UPDATE and must credit
        // nothing: a package paid for once is added once.
        try {
            $this->service()->pay($this->clinic->fresh(), $order['token']);
            $this->fail('paid twice');
        } catch (RecordException $e) {
            $this->assertSame(409, $e->status);
            $this->assertSame('This payment has already been made.', $e->errors[0]);
        }

        $this->assertSame([1000, 0], $this->counts());
        $this->assertCount(1, $this->events());
    }

    public function test_taking_space_on_adds_nothing_until_it_is_paid_for(): void
    {
        $order = $this->service()->startSpace($this->clinic->fresh(), self::GB);

        // Not a byte of it, and not a line in the log: the space arrives with
        // the payment, exactly as the messages do.
        $this->assertSame([0, null], $this->space());
        $this->assertSame([], $this->events());
        // The rest of this period, and what it is on the month after.
        $this->assertSame(['space', 105.0, 100.0, 2, self::UP_FRONT, 8, '2026-11-30'],
            [$order['kind'], $order['gb'], $order['extra_gb'], $order['blocks'], $order['price_eur'],
                $order['monthly_eur'], $order['until']]);

        $row = DB::table('orders')->where('user_id', $this->clinic->id)->first();
        $this->assertSame(['space', '105.00', 2, 760, null],
            [$row->kind, $row->gb, (int) $row->blocks, (int) $row->price_cents, $row->sms]);
    }

    public function test_paying_for_space_adds_the_blocks_and_writes_one_line_in_the_accounts_log(): void
    {
        $order = $this->service()->startSpace($this->clinic->fresh(), self::GB);

        $paid = $this->service()->pay($this->clinic->fresh(), $order['token']);

        $this->assertSame('space', $paid['kind']);
        $this->assertSame([2, 105.0], $this->space());
        $this->assertSame(2, $paid['storage']['blocks']);

        $rows = $this->events();
        $this->assertCount(1, $rows);
        // The clinic's own purchase, and the rate it leaves behind: Basic and two blocks.
        $this->assertSame(['space', '0', '2', (int) $this->clinic->id, StorageService::monthlyRate('basic', 2)],
            [$rows[0]->kind, $rows[0]->from, $rows[0]->to, (int) $rows[0]->by_user_id, (int) $rows[0]->monthly_rate_eur]);
    }

    public function test_paying_for_space_twice_adds_it_once(): void
    {
        $order = $this->service()->startSpace($this->clinic->fresh(), self::GB);
        $this->service()->pay($this->clinic->fresh(), $order['token']);

        try {
            $this->service()->pay($this->clinic->fresh(), $order['token']);
            $this->fail('paid twice');
        } catch (RecordException $e) {
            $this->assertSame(409, $e->status);
        }

        $this->assertSame([2, 105.0], $this->space());
        $this->assertCount(1, $this->events());
    }

    /**
     * The point of the whole change, and the reason nothing in billing had to
     * move: what is paid up front *is* the running period's own space line —
     * the rest of the period, at the rate a block costs for a month — so the
     * clinic is never charged for those days twice. From the next period the
     * blocks are simply part of the monthly rate, which periods() has always
     * worked out from the account's log.
     */
    public function test_what_is_paid_up_front_is_the_running_periods_own_space_line(): void
    {
        $before = app(BillingService::class)->periods($this->clinic->fresh());
        $this->assertSame(0.0, (float) $before[0]['space_eur']);

        $order = $this->service()->startSpace($this->clinic->fresh(), self::GB);
        $this->service()->pay($this->clinic->fresh(), $order['token']);

        $after = app(BillingService::class)->periods($this->clinic->fresh());
        $this->assertSame(self::UP_FRONT, $order['price_eur']);
        $this->assertSame(self::UP_FRONT, (float) $after[0]['space_eur']);
        // So this period is the plan whole plus that share and nothing more; the
        // whole €8 a month only starts with the period after it.
        $this->assertSame(round(StorageService::planPrice('basic') + self::UP_FRONT, 2),
            (float) $after[0]['total_eur']);
    }

    public function test_picking_a_plan_changes_nothing_until_it_is_paid_for(): void
    {
        $order = $this->service()->startPlan($this->clinic->fresh(), 'clinic');

        $this->assertSame(1, $this->orders());
        // The whole of the period the payment would start: Clinic's €29, paid in
        // advance, because entering a plan is what starts the period.
        $this->assertSame([29.0, 29, '2026-12-01'], [$order['price_eur'], $order['monthly_eur'], $order['until']]);
        // And nothing of the account has moved: not the plan, not the log.
        $this->assertSame('basic', (string) $this->clinic->fresh()->plan);
        $this->assertSame([], $this->events());
    }

    public function test_paying_moves_the_plan_and_writes_one_line_in_the_accounts_log(): void
    {
        $order = $this->service()->startPlan($this->clinic->fresh(), 'clinic');
        $paid = $this->service()->pay($this->clinic->fresh(), $order['token']);

        $this->assertSame('clinic', $paid['plan']);
        $this->assertSame('clinic', (string) $this->clinic->fresh()->plan);
        $events = $this->events();
        $this->assertCount(1, $events);
        // The clinic itself as who did it, so the Log reads it as its own purchase.
        $this->assertSame(['plan', 'basic', 'clinic', 29, (int) $this->clinic->id],
            [$events[0]->kind, $events[0]->from, $events[0]->to, (int) $events[0]->monthly_rate_eur, (int) $events[0]->by_user_id]);
    }

    public function test_pressing_pay_twice_moves_the_plan_once(): void
    {
        $order = $this->service()->startPlan($this->clinic->fresh(), 'clinic');
        $this->service()->pay($this->clinic->fresh(), $order['token']);

        try {
            $this->service()->pay($this->clinic->fresh(), $order['token']);
            $this->fail('paid twice');
        } catch (RecordException $e) {
            $this->assertSame(409, $e->status);
        }
        // One plan, one line: the second press moved neither.
        $this->assertSame('clinic', (string) $this->clinic->fresh()->plan);
        $this->assertCount(1, $this->events());
    }

    /**
     * The same invariant as space, for the other reason: what is paid up front
     * is the new period's own plan and space lines, not a charge beside them.
     *
     * A plan is paid in advance because entering one starts the period it pays
     * for — so the whole month is the figure, and the blocks the clinic already
     * holds are held through all of it. periods() then prices that very period
     * out of the account's log and has to come to the same money.
     */
    public function test_what_is_paid_up_front_is_the_new_periods_own_plan_and_space_lines(): void
    {
        // A block an administrator sold it earlier, so the period has space in it.
        $this->clinic->forceFill(['paid_blocks' => 1])->save();

        $order = $this->service()->startPlan($this->clinic->fresh(), 'clinic');
        $this->assertSame(33.0, $order['price_eur']); // €29 + €4, both whole
        $this->service()->pay($this->clinic->fresh(), $order['token']);

        $running = app(BillingService::class)->periods($this->clinic->fresh())[0];
        $this->assertSame(['2026-11-02', 'clinic', true], [$running['from'], $running['plan'], $running['estimate']]);
        $this->assertSame([29.0, 4.0, 0.0, 33.0], array_map('floatval',
            [$running['plan_eur'], $running['space_eur'], $running['sms_eur'], $running['total_eur']]));
        $this->assertSame($order['price_eur'], (float) $running['total_eur']);
    }

    public function test_a_plan_an_administrator_moved_meanwhile_is_not_paid_for(): void
    {
        $order = $this->service()->startPlan($this->clinic->fresh(), 'clinic');
        // An administrator puts it on Clinic while the payment page is open.
        DB::table('users')->where('id', $this->clinic->id)->update(['plan' => 'clinic']);

        try {
            $this->service()->pay($this->clinic->fresh(), $order['token']);
            $this->fail('paid for the plan it is already on');
        } catch (RecordException $e) {
            $this->assertSame(409, $e->status);
            $this->assertSame('Your plan has changed since this payment was made ready. Choose it again.', $e->errors[0]);
        }
        // Nothing claimed, so nothing logged as the clinic's own purchase either.
        $this->assertSame([], $this->events());
        $this->assertNull(DB::table('orders')->where('user_id', $this->clinic->id)->first()->paid_at);
    }

    public function test_the_trial_is_not_for_sale(): void
    {
        // Ours to give, and only at the start of a subscription
        // (App\Services\AccountService): it is in no catalogue and in no order.
        foreach (['trial', 'basic', 'gold', ''] as $bad) {
            try {
                $this->service()->startPlan($this->clinic->fresh(), $bad);
                $this->fail("sold '$bad'");
            } catch (RecordException $e) {
                $this->assertSame(422, $e->status);
            }
        }
        $this->assertSame(0, $this->orders());
    }

    public function test_space_the_clinic_has_been_given_meanwhile_is_not_charged_for(): void
    {
        $order = $this->service()->startSpace($this->clinic->fresh(), self::GB);
        // An administrator gives it those two blocks while the page is open.
        DB::table('users')->where('id', $this->clinic->id)->update(['paid_blocks' => 2]);

        try {
            $this->service()->pay($this->clinic->fresh(), $order['token']);
            $this->fail('paid for space it already had');
        } catch (RecordException $e) {
            $this->assertSame(409, $e->status);
            $this->assertSame('Your space has changed since this payment was made ready. Choose it again.', $e->errors[0]);
        }
        // Nothing claimed, so nothing logged as a sale either.
        $this->assertSame([], $this->events());
        $this->assertNull(DB::table('orders')->where('user_id', $this->clinic->id)->first()->paid_at);
    }

    public function test_space_outside_what_a_clinic_may_set_itself_is_refused(): void
    {
        foreach ([4, 0, -50, 'lots', null, 5 + 21 * StorageService::BLOCK_GB] as $bad) {
            try {
                $this->service()->startSpace($this->clinic->fresh(), $bad);
                $this->fail('took on '.var_export($bad, true));
            } catch (RecordException $e) {
                $this->assertSame(422, $e->status);
            }
        }
        $this->assertSame(0, $this->orders());
    }

    public function test_a_paid_address_says_it_was_paid_rather_than_that_it_never_existed(): void
    {
        $order = $this->service()->startSms($this->clinic->fresh(), 100);
        $this->service()->pay($this->clinic->fresh(), $order['token']);

        // Pressing Back onto the payment page: the token is still there, so the
        // page can tell the clinic what really happened.
        try {
            $this->service()->look($this->clinic->fresh(), $order['token']);
            $this->fail('looked at a spent payment');
        } catch (RecordException $e) {
            $this->assertSame(409, $e->status);
        }
    }

    public function test_an_order_cannot_be_paid_once_its_time_is_up(): void
    {
        $order = $this->service()->startSms($this->clinic->fresh(), 500);

        $this->travel(OrderService::MINUTES + 1)->minutes();

        try {
            $this->service()->pay($this->clinic->fresh(), $order['token']);
            $this->fail('paid an expired order');
        } catch (RecordException $e) {
            $this->assertSame(410, $e->status);
        }
        $this->assertSame([0, 0], $this->counts());
    }

    public function test_cancelling_leaves_nothing_to_pay(): void
    {
        $order = $this->service()->startSpace($this->clinic->fresh(), self::GB);

        $this->service()->cancel($this->clinic->fresh(), $order['token']);

        $this->assertSame(0, $this->orders());
        try {
            $this->service()->pay($this->clinic->fresh(), $order['token']);
            $this->fail('paid a cancelled order');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
        $this->assertSame([0, null], $this->space());
    }

    public function test_another_clinic_can_do_nothing_with_the_address(): void
    {
        $order = $this->service()->startSms($this->clinic->fresh(), 500);
        $other = User::factory()->create();

        // The token narrows the search; the signed-in clinic is what grants the
        // right. So someone else's address is simply not there.
        foreach (['look', 'pay', 'cancel'] as $what) {
            try {
                $this->service()->{$what}($other->fresh(), $order['token']);
                $this->fail("another clinic could $what it");
            } catch (RecordException $e) {
                $this->assertSame(404, $e->status);
            }
        }
        $this->assertSame([0, 0], $this->counts());
    }

    public function test_picking_clears_the_orders_left_behind(): void
    {
        $stale = $this->service()->startSms($this->clinic->fresh(), 100);
        $this->travel(OrderService::MINUTES + 1)->minutes();

        // Of either kind: one table, one lifetime, one clearing out.
        $fresh = $this->service()->startSpace($this->clinic->fresh(), self::GB);

        $tokens = DB::table('orders')->where('user_id', $this->clinic->id)->pluck('token')->all();
        $this->assertSame([hash('sha256', $fresh['token'])], $tokens);
        $this->assertNotContains(hash('sha256', $stale['token']), $tokens);
    }

    public function test_an_account_that_is_full_is_refused_before_it_pays(): void
    {
        app(SmsService::class)->credit($this->clinic->fresh(), null, SmsService::MAX_CREDITS);

        try {
            $this->service()->startSms($this->clinic->fresh(), 100);
            $this->fail('ordered into a full account');
        } catch (RecordException $e) {
            $this->assertSame(422, $e->status);
        }
        $this->assertSame(0, $this->orders());
    }

    /**
     * The other half of the regression above: a package the clinic paid for
     * still reaches the bill. App\Services\BillingService bills an SMS line
     * only where the account's log says the clinic ordered it itself, so pay()
     * has to go through SmsService::credit() with the clinic as both the
     * account and who did it — which is exactly why that method was left alone.
     */
    public function test_a_package_paid_for_is_billed_in_the_period_it_was_paid_in(): void
    {
        $before = app(BillingService::class)->periods($this->clinic->fresh());
        $this->assertSame(0.0, (float) $before[0]['sms_eur']);

        $order = $this->service()->startSms($this->clinic->fresh(), 500);
        $this->service()->pay($this->clinic->fresh(), $order['token']);

        $after = app(BillingService::class)->periods($this->clinic->fresh());
        $this->assertSame(38.0, (float) $after[0]['sms_eur']);
        $this->assertSame(round((float) $before[0]['total_eur'] + 38, 2), round((float) $after[0]['total_eur'], 2));
    }
}
