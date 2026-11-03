<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\OrderRepository;
use App\Repositories\SmsRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Buying something: the clinic picks it, is sent to the payment page, and it
 * is added to the account only when the payment goes through. Three things are
 * sold this way — a package of SMS, space on top of the plan, and the plan
 * itself — and they share one order, one page and one payment.
 *
 * Nothing is really charged: VetPal has no card provider yet and the page at
 * the other end says so plainly. What is real is the shape — the order, the
 * one-time address it is paid at, and "add it on payment, never on picking".
 * Connecting a provider one day is pay() and nothing else; everything around
 * it, billing included, already works.
 *
 * What the three kinds cost is not the same question:
 *
 *   SMS   a package at its own price (SmsService::priceCents), paid once;
 *         they never expire, so there is nothing to apportion.
 *   space is a rate, not a thing: it is charged by the month. So what is paid
 *         here is the rest of the charging period the space is taken on in —
 *         €4 a block for a whole month, a third of that with a third of the
 *         period left (BillingService::spaceUpFront) — and from the next
 *         period the blocks are simply part of the monthly rate, which
 *         BillingService::periods already works out from the account's log.
 *         The up-front sum is that period's own space line, paid early, so
 *         nothing is ever charged for twice.
 *   plan  is a rate as well, but entering one STARTS a charging period, so
 *         there is no share of anything to work out: the whole month is paid
 *         in advance (BillingService::planUpFront), which is the new period's
 *         own plan and space lines paid early — the same invariant as space.
 *         The period being left is charged for the days it was used, by
 *         BillingService itself. A plan is the only one of the three that can
 *         drag something else along: moving to a smaller plan while the
 *         clinic's files wouldn't fit takes on the blocks they need, in this
 *         one purchase (App\Services\PlanService).
 *
 * The three things worth knowing about the mechanism:
 *
 *   The token is minted here and kept only as its sha256, as with an owner's
 *   confirmation link and a clinic's invitation — it exists nowhere but in the
 *   address the clinic is sent to. Unlike those two it is not thrown away once
 *   spent, because here it is a reference and not a credential: every query is
 *   scoped to the signed-in clinic, so a token on its own opens nothing, and
 *   keeping it is what lets a spent address say "you have already paid this"
 *   instead of "there is no such payment".
 *
 *   Paying is one conditional UPDATE (OrderRepository::claim) and the account
 *   is changed only when that statement moved the row. So a double submit, a
 *   refresh and two tabs all buy exactly once.
 *
 *   SmsService::credit() is called with the clinic as *both* the account and
 *   who did it. That is not decoration: App\Services\BillingService bills an
 *   SMS line only where by_user_id is the account's own id — which is how it
 *   tells a package the clinic bought from one an administrator gave it — so
 *   passing anything else here would quietly make every purchase free. Space
 *   and the plan are written by ProfileService::addSpace and
 *   ProfileService::changePlan for the same reason: the clinic's own purchase,
 *   logged as its own.
 */
class OrderService
{
    /**
     * How long an order stays payable once it has been picked.
     *
     * An order freezes a price (orders.price_cents), so it must not sit there
     * payable at an old figure — and a space order's price is a share of a
     * period that is shrinking by the minute. Half an hour is far longer than
     * typing a card takes and short enough that an abandoned order is gone
     * before the clinic has forgotten making it. It also bounds how long a
     * /pay/<token> address left in a browser's history stays live.
     */
    public const MINUTES = 30;

    public function __construct(
        private OrderRepository $orders,
        private SmsRepository $counters,
        private SmsService $sms,
        private ProfileService $profile,
        private StorageService $storage,
        private BillingService $billing,
        private PlanService $plans,
    ) {}

    /**
     * Pick a package of SMS: one of the ones we sell, and one the account has
     * room for. Returns the token of the page it is paid at — the only place
     * that token will ever exist, besides the address bar.
     *
     * @return array<string, mixed> token, kind, sms, price_eur
     *
     * @throws RecordException 422 not a package we sell, or the account is full
     */
    public function startSms(User $clinic, mixed $sms): array
    {
        $size = SmsService::packageSize($sms);
        // Refused before any money is asked for, not after: SmsRepository::credit
        // stops at MAX_CREDITS, and a payment that credited nothing would also
        // write no line in the account's log — so it would leave no trace at all.
        $counts = $this->counters->counts((int) $clinic->id);
        if ((int) $counts->sms_credits + $size > SmsService::MAX_CREDITS) {
            throw new RecordException([__('Your account already holds as many SMS as it can. Write to us and we will sort it out.')]);
        }

        $token = $this->open($clinic, 'sms', ['sms' => $size], SmsService::priceCents($size));

        return ['token' => $token, 'kind' => 'sms', 'sms' => $size, 'price_eur' => self::euro(SmsService::priceCents($size))];
    }

    /**
     * Take on more space: the room the clinic asked for, in GB, held to the
     * range it may set itself (StorageService::selfServeRange). What it pays
     * now is the rest of the period that is running; the blocks are in its
     * monthly rate from the next one.
     *
     * @return array<string, mixed> token, kind, gb, extra_gb, blocks, price_eur, monthly_eur, until
     *
     * @throws RecordException 422 outside what it may set, or not more than it has
     */
    public function startSpace(User $clinic, mixed $gb): array
    {
        $plan = (string) $clinic->plan;
        $held = max(0, (int) $clinic->paid_blocks);
        // The same range and the same refusal as saving the slider always had.
        $this->storage->selfServeBytes($gb, $plan, $held);
        $blocks = StorageService::blocksFor($plan, (float) $gb) - $held;
        if ($blocks <= 0) {
            // Nothing to sell, so nothing to charge for: an order here would take
            // money and add neither a block nor a line to the account's log.
            throw new RecordException([__('Choose more space than you already have.')]);
        }
        $quote = $this->billing->spaceUpFront($clinic, $blocks);
        $token = $this->open($clinic, 'space', ['gb' => (float) $gb, 'blocks' => $blocks], $quote['cents']);

        return ['token' => $token] + $this->space((float) $gb, $blocks, $quote['cents'], $quote['until']);
    }

    /**
     * Move to another plan: one we sell, and one this clinic may move to. What
     * it pays now is the whole of the charging period the change starts, and
     * that period's rate is what it pays every month afterwards.
     *
     * Everything about the move is worked out here and nothing is taken from
     * the request but the plan's name: the blocks a downgrade needs are
     * measured off the clinic's own files (App\Services\PlanService::change),
     * so a browser can neither ask for fewer nor talk its way into a plan its
     * files don't fit in.
     *
     * @return array<string, mixed> token, kind, plan, blocks, extra_gb, gb, price_eur, monthly_eur, until
     *
     * @throws RecordException 422 not a plan we sell, the one it is on, an administrator's, or more space than it may take on
     */
    public function startPlan(User $clinic, mixed $plan): array
    {
        $change = $this->plans->change($clinic, $plan);
        $quote = $this->billing->planUpFront($clinic, $change['plan'], $change['blocks']);
        $token = $this->open($clinic, 'plan', $change, $quote['cents']);

        return ['token' => $token] + $this->plan($change['plan'], $change['blocks'], $quote['cents'], $quote['until']);
    }

    /**
     * What the payment page is for. A read, so opening the page pays nothing.
     *
     * @return array<string, mixed> the order as its kind describes itself
     *
     * @throws RecordException 404 no such payment, 409 already made, 410 too old
     */
    public function look(User $clinic, string $token): array
    {
        $order = $this->live($clinic, $token);
        if ($order->kind === 'space') {
            // The amount is the one that was quoted — the row's own, frozen when
            // the order was made. Billing is asked only which period it runs to.
            return $this->space((float) $order->gb, (int) $order->blocks, (int) $order->price_cents,
                $this->billing->spaceUpFront($clinic, (int) $order->blocks)['until']);
        }
        if ($order->kind === 'plan') {
            return $this->plan((string) $order->plan, (int) $order->blocks, (int) $order->price_cents,
                $this->billing->planUpFront($clinic, (string) $order->plan, (int) $order->blocks)['until']);
        }

        return ['kind' => 'sms', 'sms' => (int) $order->sms, 'price_eur' => self::euro((int) $order->price_cents)];
    }

    /**
     * Pay, which is what adds the SMS or the space to the account.
     *
     * The claim comes first and what was bought is added only on a claim that
     * moved the row, both inside one transaction: of two requests arriving
     * together exactly one pays, and nothing is ever added twice.
     *
     * @return array<string, mixed> kind, and what the clinic now has of it
     *
     * @throws RecordException 404 no such payment, 409 already made or overtaken, 410 too old
     */
    public function pay(User $clinic, string $token): array
    {
        $order = $this->live($clinic, $token);
        if ($order->kind === 'space'
            && StorageService::blocksFor((string) $clinic->plan, (float) $order->gb) <= max(0, (int) $clinic->paid_blocks)) {
            // An administrator may have given the clinic that space in the half
            // hour since it picked it. Paying now would add nothing and — the
            // number not having moved — log nothing either: money for no trace.
            throw new RecordException([__('Your space has changed since this payment was made ready. Choose it again.')], 409);
        }
        if ($order->kind === 'plan') {
            if ((string) $clinic->plan === (string) $order->plan && ! SubscriptionService::ended($clinic)) {
                // An administrator moved it meanwhile, or another tab paid this one:
                // either way there is nothing left to buy, as with space above. Not
                // for a clinic whose subscription has ended, which comes back on the
                // plan it is still nominally on and buys a subscription by it.
                throw new RecordException([__('Your plan has changed since this payment was made ready. Choose it again.')], 409);
            }
            if (PlanService::blocksNeeded($this->storage->used(), (string) $order->plan) > (int) $order->blocks) {
                // Files uploaded in the half hour since: the order's blocks would no
                // longer hold them, and a plan the files don't fit in is exactly what
                // the move is not allowed to leave behind.
                throw new RecordException([__('Your files have grown since this payment was made ready. Choose the plan again.')], 409);
            }
        }

        return DB::transaction(function () use ($clinic, $order) {
            if (! $this->orders->claim((int) $order->id, (string) now())) {
                // Another request got here first, between live() and this line.
                throw new RecordException([__('This payment has already been made.')], 409);
            }
            if ($order->kind === 'space') {
                // addSpace answers with the account as it now stands, which is
                // what the settings page reads when the clinic lands back on it.
                return ['kind' => 'space', 'storage' => $this->profile->addSpace($clinic, (float) $order->gb)];
            }
            if ($order->kind === 'plan') {
                // The plan, and the space a downgrade had to take on with it. The
                // log line it writes is what starts the new charging period.
                return ['kind' => 'plan'] + $this->profile->changePlan($clinic, (string) $order->plan, (int) $order->blocks);
            }
            // The clinic is both the account and who did it: see the class comment.
            $this->sms->credit($clinic, $clinic, (int) $order->sms);

            return ['kind' => 'sms', 'sms' => $this->sms->settings($clinic)];
        });
    }

    /**
     * Walk away from something that hasn't been paid for.
     *
     * @throws RecordException 404 no such payment, 409 already made, 410 too old
     */
    public function cancel(User $clinic, string $token): void
    {
        $order = $this->live($clinic, $token);
        $this->orders->delete((int) $clinic->id, (int) $order->id);
    }

    /** Write the order down and hand back the token of the page it is paid at. */
    private function open(User $clinic, string $kind, array $what, int $cents): string
    {
        $this->orders->clearStale((int) $clinic->id, (string) now());
        $token = bin2hex(random_bytes(32));
        $this->orders->add((int) $clinic->id, $kind, $what, $cents, self::hash($token),
            (string) now()->addMinutes(self::MINUTES));

        return $token;
    }

    /**
     * A plan order as the page reads it: the plan, the space it leaves the
     * clinic with (its own, plus any blocks the move had to take on), what is
     * paid now and to when, and what every month comes to afterwards — which
     * for a plan is the whole of what is being paid now.
     *
     * @return array<string, mixed>
     */
    private function plan(string $plan, int $blocks, int $cents, string $until): array
    {
        return [
            'kind' => 'plan',
            'plan' => $plan,
            'gb' => StorageService::planGb($plan) + $blocks * StorageService::BLOCK_GB,
            'extra_gb' => (float) ($blocks * StorageService::BLOCK_GB),
            'blocks' => $blocks,
            'price_eur' => self::euro($cents),
            'monthly_eur' => StorageService::monthlyRate($plan, $blocks),
            'until' => $until,
        ];
    }

    /**
     * A space order as the page reads it: the room it buys, what is paid now
     * and to when, and what it adds to the month after that.
     *
     * @return array<string, mixed>
     */
    private function space(float $gb, int $blocks, int $cents, string $until): array
    {
        return [
            'kind' => 'space',
            'gb' => $gb,
            'extra_gb' => (float) ($blocks * StorageService::BLOCK_GB),
            'blocks' => $blocks,
            'price_eur' => self::euro($cents),
            'monthly_eur' => $blocks * StorageService::BLOCK_PRICE_EUR,
            'until' => $until,
        ];
    }

    /**
     * The order behind that address, if there is still something to do with
     * it. The three refusals are told apart on purpose: "already paid" is the
     * answer a Back button deserves, and it is not an error the clinic has to
     * do anything about.
     *
     * @throws RecordException 404 no such payment, 409 already made, 410 too old
     */
    private function live(User $clinic, string $token): object
    {
        $order = $this->orders->byToken((int) $clinic->id, self::hash($token));
        if ($order === null) {
            throw new RecordException([__('There is no such payment.')], 404);
        }
        if ($order->paid_at !== null) {
            throw new RecordException([__('This payment has already been made.')], 409);
        }
        if (CarbonImmutable::parse((string) $order->expires_at)->isPast()) {
            throw new RecordException([match ($order->kind) {
                'plan' => __('This payment is no longer valid. Choose the plan again.'),
                'space' => __('This payment is no longer valid. Choose the space again.'),
                default => __('This payment is no longer valid. Choose a package again.'),
            }], 410);
        }

        return $order;
    }

    /** Cents as euro, which is what every amount is shown in. */
    private static function euro(int $cents): float
    {
        return round($cents / 100, 2);
    }

    /** What is kept of a token: never the token itself. */
    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
