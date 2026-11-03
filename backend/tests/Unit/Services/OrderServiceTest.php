<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\OrderRepository;
use App\Repositories\SmsRepository;
use App\Services\BillingService;
use App\Services\OrderService;
use App\Services\PlanService;
use App\Services\ProfileService;
use App\Services\SmsService;
use App\Services\StorageService;
use Illuminate\Support\Carbon;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * What may be ordered, what a payment address is worth and what it is refused
 * for: the rules on their own, with the rows mocked. Both kinds are here —
 * a package of SMS and space on top of the plan — because they share one
 * order and one payment.
 */
class OrderServiceTest extends TestCase
{
    /** A token of the right shape, so the service looks it up at all. */
    private const TOKEN = 'ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12cd34ef56ab12';

    /** @var MockInterface&OrderRepository */
    private MockInterface $orders;

    /** @var MockInterface&SmsRepository */
    private MockInterface $counters;

    /** @var MockInterface&SmsService */
    private MockInterface $sms;

    /** @var MockInterface&ProfileService */
    private MockInterface $profile;

    /** @var MockInterface&StorageService */
    private MockInterface $storage;

    /** @var MockInterface&BillingService */
    private MockInterface $billing;

    /** @var MockInterface&PlanService */
    private MockInterface $plans;

    private OrderService $service;

    private User $clinic;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Carbon::setTestNow('2026-11-02 10:00:00');
        $this->orders = Mockery::mock(OrderRepository::class);
        $this->counters = Mockery::mock(SmsRepository::class);
        $this->sms = Mockery::mock(SmsService::class);
        $this->profile = Mockery::mock(ProfileService::class);
        $this->storage = Mockery::mock(StorageService::class);
        $this->billing = Mockery::mock(BillingService::class);
        $this->plans = Mockery::mock(PlanService::class);
        $this->service = new OrderService($this->orders, $this->counters, $this->sms,
            $this->profile, $this->storage, $this->billing, $this->plans);
        $this->clinic = new User;
        $this->clinic->id = 7;
        $this->clinic->plan = 'basic';   // 5 GB, so 105 GB is two blocks on top
        $this->clinic->paid_blocks = 0;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** What the counters answer when nothing in particular is being tested. */
    private function holds(int $credits, int $used = 0): void
    {
        $this->counters->shouldReceive('counts')->with(7)
            ->andReturn((object) ['sms_credits' => $credits, 'sms_used' => $used]);
    }

    /** A pending order, as the repository would hand it over. */
    private function order(array $with = []): object
    {
        return (object) array_merge([
            'id' => 31, 'user_id' => 7, 'kind' => 'sms', 'sms' => 500, 'gb' => null, 'blocks' => null,
            'price_cents' => 3800, 'expires_at' => '2026-11-02 10:30:00', 'paid_at' => null,
        ], $with);
    }

    /** A pending space order: 105 GB, two blocks on top of Basic's five. */
    private function spaceOrder(array $with = []): object
    {
        return $this->order(array_merge(['kind' => 'space', 'sms' => null, 'gb' => '105.00',
            'blocks' => 2, 'price_cents' => 213], $with));
    }

    /** A pending plan order: Clinic, with one block of space the files need. */
    private function planOrder(array $with = []): object
    {
        return $this->order(array_merge(['kind' => 'plan', 'sms' => null, 'plan' => 'clinic',
            'gb' => '100.00', 'blocks' => 1, 'price_cents' => 3300], $with));
    }

    /** What the rest of the period comes to for two blocks, as billing works it out. */
    private function quote(int $blocks = 2, int $cents = 213): void
    {
        $this->billing->shouldReceive('spaceUpFront')->with($this->clinic, $blocks)
            ->andReturn(['cents' => $cents, 'until' => '2026-11-30']);
    }

    public function test_only_the_packages_we_sell_can_be_picked(): void
    {
        // Refused before anything is written or read: the rule is
        // SmsService::packageSize, beside the list it is about.
        $this->orders->shouldNotReceive('add');

        foreach ([0, 50, 600, 1001, -500, 'all of them', null] as $bad) {
            try {
                $this->service->startSms($this->clinic, $bad);
                $this->fail('picked '.var_export($bad, true));
            } catch (RecordException $e) {
                $this->assertSame(422, $e->status);
            }
        }
    }

    public function test_an_account_that_is_already_full_is_refused_before_it_pays(): void
    {
        // The money comes first now, so a payment that could only be clamped
        // away must never be asked for: it would credit nothing and, the number
        // not having moved, write no line in the account's log either.
        $this->holds(SmsService::MAX_CREDITS - 10);
        $this->orders->shouldNotReceive('add');

        try {
            $this->service->startSms($this->clinic, 100);
            $this->fail('ordered into a full account');
        } catch (RecordException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('Your account already holds as many SMS as it can. Write to us and we will sort it out.', $e->errors[0]);
        }
    }

    public function test_picking_a_package_keeps_only_the_hash_of_the_token_and_credits_nothing(): void
    {
        $this->holds(0);
        $this->orders->shouldReceive('clearStale')->once()->with(7, '2026-11-02 10:00:00');
        $kept = null;
        $this->orders->shouldReceive('add')->once()
            ->with(7, 'sms', ['sms' => 500], 3800, Mockery::capture($kept), '2026-11-02 10:30:00')->andReturn(31);
        // Picking is not paying.
        $this->sms->shouldNotReceive('credit');

        $answer = $this->service->startSms($this->clinic, 500);

        $this->assertSame(['token', 'kind', 'sms', 'price_eur'], array_keys($answer));
        $this->assertSame(['sms', 500, 38.0], [$answer['kind'], $answer['sms'], $answer['price_eur']]);
        // 32 bytes as hex, and what is stored is its sha256 — never the token,
        // which exists nowhere but in the answer and the address bar.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $answer['token']);
        $this->assertSame(hash('sha256', $answer['token']), $kept);
        $this->assertNotSame($answer['token'], $kept);
    }

    public function test_the_order_stays_payable_for_the_time_it_says(): void
    {
        $this->holds(0);
        $this->orders->shouldReceive('clearStale')->once();
        $expires = null;
        $this->orders->shouldReceive('add')->once()
            ->with(7, 'sms', ['sms' => 100], 800, Mockery::any(), Mockery::capture($expires))->andReturn(31);

        $this->service->startSms($this->clinic, 100);

        $this->assertSame(now()->addMinutes(OrderService::MINUTES)->format('Y-m-d H:i:s'),
            Carbon::parse($expires)->format('Y-m-d H:i:s'));
    }

    /**
     * Space is a rate, not a thing: what is quoted is the rest of the period
     * it is taken on in (App\Services\BillingService::spaceUpFront), and what
     * the page says it adds afterwards is €4 a block a month.
     */
    public function test_space_is_quoted_for_the_rest_of_the_period_and_adds_nothing_yet(): void
    {
        $this->storage->shouldReceive('selfServeBytes')->once()->with(105, 'basic', 0)->andReturn(112742891520);
        $this->quote();
        $this->orders->shouldReceive('clearStale')->once()->with(7, '2026-11-02 10:00:00');
        $kept = null;
        $this->orders->shouldReceive('add')->once()
            ->with(7, 'space', ['gb' => 105.0, 'blocks' => 2], 213, Mockery::capture($kept), '2026-11-02 10:30:00')
            ->andReturn(31);
        // Picking is not paying: nothing is written to the account itself.
        $this->profile->shouldNotReceive('addSpace');

        $answer = $this->service->startSpace($this->clinic, 105);

        $this->assertSame(['token', 'kind', 'gb', 'extra_gb', 'blocks', 'price_eur', 'monthly_eur', 'until'],
            array_keys($answer));
        $this->assertSame(['space', 105.0, 100.0, 2, 2.13, 8, '2026-11-30'],
            [$answer['kind'], $answer['gb'], $answer['extra_gb'], $answer['blocks'], $answer['price_eur'],
                $answer['monthly_eur'], $answer['until']]);
        $this->assertSame(hash('sha256', $answer['token']), $kept);
    }

    public function test_space_that_is_no_more_than_the_clinic_has_is_refused(): void
    {
        // Two blocks already paid for, and 105 GB is those same two blocks: there
        // is nothing to sell, so there is nothing to charge for.
        $this->clinic->paid_blocks = 2;
        $this->storage->shouldReceive('selfServeBytes')->once()->andReturn(112742891520);
        $this->orders->shouldNotReceive('add');

        try {
            $this->service->startSpace($this->clinic, 105);
            $this->fail('ordered no space at all');
        } catch (RecordException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('Choose more space than you already have.', $e->errors[0]);
        }
    }

    /**
     * A plan is a rate as well, but entering one starts the period it is paid
     * for, so there is no share of anything to work out: the whole month is
     * quoted (App\Services\BillingService::planUpFront) and the same figure is
     * what every month comes to afterwards.
     *
     * What the move needs is PlanService's answer and is taken from it whole —
     * the plan, the blocks the clinic's files have to be carried in, and the
     * room that leaves — so the order holds the move and not the request.
     */
    public function test_a_plan_is_quoted_for_the_whole_period_it_starts_and_changes_nothing_yet(): void
    {
        $change = ['plan' => 'clinic', 'blocks' => 1, 'gb' => 100.0];
        $this->plans->shouldReceive('change')->once()->with($this->clinic, 'clinic')->andReturn($change);
        $this->billing->shouldReceive('planUpFront')->once()->with($this->clinic, 'clinic', 1)
            ->andReturn(['cents' => 3300, 'until' => '2026-12-01']);
        $this->orders->shouldReceive('clearStale')->once()->with(7, '2026-11-02 10:00:00');
        $kept = null;
        $this->orders->shouldReceive('add')->once()
            ->with(7, 'plan', $change, 3300, Mockery::capture($kept), '2026-11-02 10:30:00')
            ->andReturn(31);
        // Picking is not paying: the account's plan is not touched here.
        $this->profile->shouldNotReceive('changePlan');

        $answer = $this->service->startPlan($this->clinic, 'clinic');

        $this->assertSame(['token', 'kind', 'plan', 'gb', 'extra_gb', 'blocks', 'price_eur', 'monthly_eur', 'until'],
            array_keys($answer));
        $this->assertSame(['plan', 'clinic', 100.0, 50.0, 1, 33.0, 33, '2026-12-01'],
            [$answer['kind'], $answer['plan'], $answer['gb'], $answer['extra_gb'], $answer['blocks'],
                $answer['price_eur'], $answer['monthly_eur'], $answer['until']]);
        $this->assertSame(hash('sha256', $answer['token']), $kept);
    }

    public function test_a_plan_page_shows_the_price_that_was_quoted_not_a_new_one(): void
    {
        $this->orders->shouldReceive('byToken')->andReturn($this->planOrder());
        // Asked only which period the payment carries the clinic to, never the
        // amount: that is the row's own, frozen when the order was made.
        $this->billing->shouldReceive('planUpFront')->with($this->clinic, 'clinic', 1)
            ->andReturn(['cents' => 2900, 'until' => '2026-12-01']);

        $this->assertSame(['kind' => 'plan', 'plan' => 'clinic', 'gb' => 100.0, 'extra_gb' => 50.0,
            'blocks' => 1, 'price_eur' => 33.0, 'monthly_eur' => 33, 'until' => '2026-12-01'],
            $this->service->look($this->clinic, self::TOKEN));
    }

    public function test_paying_for_a_plan_claims_the_order_first_and_writes_it_as_the_clinics_own(): void
    {
        $this->orders->shouldReceive('byToken')->andReturn($this->planOrder());
        $this->storage->shouldReceive('used')->andReturn(0);
        $this->orders->shouldReceive('claim')->once()->with(31, '2026-11-02 10:00:00')->andReturn(true);
        // The clinic's own purchase, written where the account's log is written
        // from — with the blocks the order was made for, not a fresh guess.
        $this->profile->shouldReceive('changePlan')->once()->with($this->clinic, 'clinic', 1)
            ->andReturn(['plan' => 'clinic', 'storage' => ['blocks' => 1]]);
        $this->sms->shouldNotReceive('credit');
        $this->profile->shouldNotReceive('addSpace');

        $this->assertSame(['kind' => 'plan', 'plan' => 'clinic', 'storage' => ['blocks' => 1]],
            $this->service->pay($this->clinic, self::TOKEN));
    }

    public function test_a_plan_the_clinic_is_already_on_by_now_is_not_paid_for(): void
    {
        // An administrator moved it in the half hour since, or another tab paid
        // this very order: either way there is nothing left to buy.
        $this->clinic->plan = 'clinic';
        $this->orders->shouldReceive('byToken')->andReturn($this->planOrder());
        $this->orders->shouldNotReceive('claim');
        $this->profile->shouldNotReceive('changePlan');

        $this->refused(409, 'Your plan has changed since this payment was made ready. Choose it again.');
    }

    public function test_files_that_have_outgrown_the_orders_space_are_refused(): void
    {
        // The order carries Clinic with one block — 100 GB — and 120 GB have been
        // uploaded since. Paying would leave the files in a plan that can't hold
        // them, which is the one thing a move must never do.
        $this->orders->shouldReceive('byToken')->andReturn($this->planOrder());
        $this->storage->shouldReceive('used')->andReturn(120 * 1024 ** 3);
        $this->orders->shouldNotReceive('claim');
        $this->profile->shouldNotReceive('changePlan');

        $this->refused(409, 'Your files have grown since this payment was made ready. Choose the plan again.');
    }

    public function test_an_expired_plan_order_says_to_choose_the_plan_again(): void
    {
        $this->orders->shouldReceive('byToken')->andReturn($this->planOrder(['expires_at' => '2026-11-02 09:59:59']));
        $this->orders->shouldNotReceive('claim');

        $this->refused(410, 'This payment is no longer valid. Choose the plan again.');
    }

    public function test_an_unknown_token_is_a_404(): void
    {
        $this->orders->shouldReceive('byToken')->with(7, hash('sha256', self::TOKEN))->andReturn(null);

        $this->refused(404, 'There is no such payment.');
    }

    public function test_a_payment_already_made_says_so_rather_than_pretending_it_never_was(): void
    {
        $this->orders->shouldReceive('byToken')->andReturn($this->order(['paid_at' => '2026-11-02 09:00:00']));
        // Nothing is claimed and nothing is credited a second time.
        $this->orders->shouldNotReceive('claim');
        $this->sms->shouldNotReceive('credit');

        $this->refused(409, 'This payment has already been made.');
    }

    public function test_an_order_past_its_time_is_refused_in_the_words_of_its_kind(): void
    {
        $this->orders->shouldReceive('byToken')->andReturn($this->order(['expires_at' => '2026-11-02 09:59:00']));
        $this->sms->shouldNotReceive('credit');

        $this->refused(410, 'This payment is no longer valid. Choose a package again.');
    }

    public function test_an_expired_space_order_says_to_choose_the_space_again(): void
    {
        $this->orders->shouldReceive('byToken')->andReturn($this->spaceOrder(['expires_at' => '2026-11-02 09:59:00']));
        $this->profile->shouldNotReceive('addSpace');

        $this->refused(410, 'This payment is no longer valid. Choose the space again.');
    }

    public function test_paying_claims_the_order_first_and_credits_the_clinic_as_itself(): void
    {
        $this->orders->shouldReceive('byToken')->andReturn($this->order());
        $this->orders->shouldReceive('claim')->once()->with(31, '2026-11-02 10:00:00')->andReturn(true);
        // The clinic as both the account and who did it: App\Services\BillingService
        // bills an SMS line only where those two are the same, which is how it
        // tells a package the clinic bought from one we gave it.
        $this->sms->shouldReceive('credit')->once()->with($this->clinic, $this->clinic, 500)->andReturn(500);
        $this->sms->shouldReceive('settings')->once()->with($this->clinic)->andReturn(['left' => 500, 'packages' => []]);

        $this->assertSame(['kind' => 'sms', 'sms' => ['left' => 500, 'packages' => []]],
            $this->service->pay($this->clinic, self::TOKEN));
    }

    public function test_paying_for_space_claims_the_order_first_and_writes_it_as_the_clinics_own(): void
    {
        $this->orders->shouldReceive('byToken')->andReturn($this->spaceOrder());
        $this->orders->shouldReceive('claim')->once()->with(31, '2026-11-02 10:00:00')->andReturn(true);
        // The clinic's own purchase, written where the log is written from.
        $this->profile->shouldReceive('addSpace')->once()->with($this->clinic, 105.0)
            ->andReturn(['limit' => 112742891520, 'blocks' => 2]);
        $this->sms->shouldNotReceive('credit');

        $this->assertSame(['kind' => 'space', 'storage' => ['limit' => 112742891520, 'blocks' => 2]],
            $this->service->pay($this->clinic, self::TOKEN));
    }

    public function test_space_the_clinic_has_been_given_meanwhile_is_not_charged_for(): void
    {
        // An administrator raised it in the half hour since. Paying would add
        // nothing and — the number not having moved — log nothing either.
        $this->clinic->paid_blocks = 2;
        $this->orders->shouldReceive('byToken')->andReturn($this->spaceOrder());
        $this->orders->shouldNotReceive('claim');
        $this->profile->shouldNotReceive('addSpace');

        $this->refused(409, 'Your space has changed since this payment was made ready. Choose it again.');
    }

    public function test_a_claim_that_moved_no_row_credits_nothing(): void
    {
        // Two requests arriving together: the one that loses the single
        // conditional UPDATE must not credit, or the package is paid once and
        // added twice.
        $this->orders->shouldReceive('byToken')->andReturn($this->order());
        $this->orders->shouldReceive('claim')->once()->andReturn(false);
        $this->sms->shouldNotReceive('credit');

        $this->refused(409, 'This payment has already been made.');
    }

    public function test_what_the_payment_page_is_for_is_a_read(): void
    {
        $this->orders->shouldReceive('byToken')->andReturn($this->order());
        $this->orders->shouldNotReceive('claim');
        $this->sms->shouldNotReceive('credit');

        $this->assertSame(['kind' => 'sms', 'sms' => 500, 'price_eur' => 38.0],
            $this->service->look($this->clinic, self::TOKEN));
    }

    public function test_a_space_page_shows_the_price_that_was_quoted_not_a_new_one(): void
    {
        $this->orders->shouldReceive('byToken')->andReturn($this->spaceOrder());
        // The rest of the period has shrunk since; what is asked of billing is
        // only which period it runs to, never the amount.
        $this->billing->shouldReceive('spaceUpFront')->with($this->clinic, 2)
            ->andReturn(['cents' => 150, 'until' => '2026-11-30']);

        $this->assertSame(['kind' => 'space', 'gb' => 105.0, 'extra_gb' => 100.0, 'blocks' => 2,
            'price_eur' => 2.13, 'monthly_eur' => 8, 'until' => '2026-11-30'],
            $this->service->look($this->clinic, self::TOKEN));
    }

    public function test_cancelling_drops_the_order(): void
    {
        $this->orders->shouldReceive('byToken')->andReturn($this->order());
        $this->orders->shouldReceive('delete')->once()->with(7, 31)->andReturn(true);
        $this->sms->shouldNotReceive('credit');

        $this->service->cancel($this->clinic, self::TOKEN);
    }

    /** Paying is refused with that status and message, and nothing is bought. */
    private function refused(int $status, string $message): void
    {
        try {
            $this->service->pay($this->clinic, self::TOKEN);
            $this->fail('paid a '.$status);
        } catch (RecordException $e) {
            $this->assertSame($status, $e->status);
            $this->assertSame($message, $e->errors[0]);
        }
    }
}
