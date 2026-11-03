<?php

namespace App\Services;

use App\Models\User;
use App\Repositories\AccountEventRepository;
use Carbon\CarbonImmutable;

/**
 * What a clinic's charging periods come to.
 *
 * A period starts the day the clinic enters a plan and lasts a month — not a
 * calendar month. The account's first period starts the day it was opened,
 * and each one after that a month later. Entering another plan starts a
 * period of its own, there and then: the period that was running ends at that
 * moment, however many days it had left, and the next month is counted from
 * the new plan's first day. So a period is always on one plan.
 *
 * What a period is charged:
 *   the plan   whole, never by the day — a month of that plan (plans.txt) —
 *              unless the clinic left the period early by entering another
 *              plan: the one it left is charged for the share of the month it
 *              used, so changing plan never pays for the same days twice
 *   the space  by whole months: every block the clinic held when the period
 *              began costs BLOCK_PRICE_EUR, however that period went. Only
 *              the first period a block is ever held in is a share of
 *              anything — the rest of the month it was taken on in, which is
 *              the very sum the clinic paid up front for it
 *   SMS        the packages the clinic ordered inside the period, each at its
 *              own price; they are paid once and never expire
 *
 * What the account had when is read backwards from where it stands now
 * through its own log (App\Repositories\AccountEventRepository): every change
 * says what it was before, so the whole history follows from the present.
 * Before the oldest change we know of, what it was then is taken to have held
 * since the account was opened.
 *
 * Only packages the clinic ordered itself are billed — SMS an administrator
 * gives it are ours to give.
 *
 * The period that is running is charged whole, to its end, with what the
 * account has now: that is where it is heading, not what it owes so far.
 *
 * The month after it is next(): the same arithmetic one period further on,
 * so a clinic can be told what it will be charged next month. It is a
 * figure worth telling only because space is charged by whole months — by
 * the time it was held, a month nobody has lived yet could only be guessed.
 *
 * An administrator's own account is never charged: we run VetPal, we don't buy
 * it, so it has no periods at all. A clinic that has cancelled is charged to
 * the end of the period it had paid for and not a day further, and the months
 * it was gone are charged to nobody: `users.ends_at` stops the clock and the
 * account's log says where it picked up again (App\Services\SubscriptionService).
 *
 * Nothing here charges anything — no money moves in VetPal yet. It is what we
 * would invoice, so a clinic can see it coming.
 */
class BillingService
{
    /** How many periods a clinic is shown, the one that is running included. */
    public const PERIODS = 12;

    public function __construct(private AccountEventRepository $events) {}

    /**
     * The clinic's charging periods, the newest first: the one that is running
     * (`estimate`: where it is heading if nothing changes) and the ones before
     * it, at most PERIODS of them. None at all for an administrator's own
     * account — we are not a customer of ours.
     *
     * @return array<int, array{from: string, to: string, plan: string, plan_eur: float, space_eur: float, sms_eur: float, total_eur: float, space_gb: float, estimate: bool}>
     */
    public function periods(User $user, int $limit = self::PERIODS): array
    {
        if ($user->is_admin) {
            return []; // ours, not a clinic's: there is nothing to charge
        }
        // A subscription the clinic has cancelled stops the clock there: no
        // period is ever made past its end, and the last one is complete rather
        // than an estimate (App\Services\SubscriptionService). Nothing else in
        // here knows about it — a cancelled period is an ordinary period,
        // charged whole, because it was paid whole in advance.
        $now = CarbonImmutable::now();
        $opened = CarbonImmutable::parse((string) $user->created_at);
        $steps = $this->steps($user, $opened);
        $sms = $this->smsOrders($user);
        $periods = [];
        foreach ($this->spans($steps, $opened, $this->clock($user, $now), $this->gaps($user)) as $span) {
            // Still running, and so an estimate, only while the subscription is:
            // after its end the last period is complete, and `to` is that end.
            $periods[] = $this->bill($span['from'], $span['to'], $steps, $sms, $span['to'] > $now);
        }

        return array_slice(array_reverse($periods), 0, max(1, $limit));
    }

    /**
     * What the month after the one that is running will come to, if nothing
     * changes: the plan whole and a whole month of the space the clinic holds
     * now (space()). It is priced by bill() like every other period, so the
     * figure the clinic is shown cannot drift from the bill that follows it —
     * and it is a figure worth showing only because space is charged by whole
     * months: a next month priced "by the time it is held" would have been a
     * guess about a month nobody has lived yet.
     *
     * The SMS line is empty by definition: a package is billed in the period
     * it is ordered in, and none can have been ordered in a month that has
     * not begun.
     *
     * NULL where there is no next month to charge: an account of ours, which
     * is never charged at all, and a subscription that ends with the period
     * running — a cancellation or a trial, both of which end on a period's own
     * last day (App\Services\SubscriptionService), so the month after it is
     * one the clinic is not subscribed for.
     *
     * @return array{from: string, to: string, plan: string, plan_eur: float, space_eur: float, sms_eur: float, total_eur: float, space_gb: float, estimate: bool}|null
     */
    public function next(User $user): ?array
    {
        $now = CarbonImmutable::now();
        $running = $this->runningSpan($user, $now);
        if ($running === null) {
            return null;
        }
        $ends = $user->ends_at === null ? null : CarbonImmutable::parse((string) $user->ends_at);
        if ($ends !== null && $ends <= $running['to']) {
            return null;
        }
        $opened = CarbonImmutable::parse((string) $user->created_at);

        // An estimate, as the running period is: where the next month is heading.
        return $this->bill($running['to'], $running['to']->addMonthNoOverflow(),
            $this->steps($user, $opened), [], true);
    }

    /**
     * The instant the charging period that is running comes to an end — the
     * moment after its last day. NULL for an account that has no periods at
     * all, which is ours.
     *
     * It is what a clinic's subscription ends at when it cancels: a plan is
     * paid whole in advance, so leaving never takes days away
     * (App\Services\SubscriptionService::cancel).
     */
    public function endOfRunningPeriod(User $user): ?CarbonImmutable
    {
        $running = $this->runningSpan($user, CarbonImmutable::now());

        return $running === null ? null : $running['to'];
    }

    /**
     * The stretches the clinic was not subscribed for, oldest first: from the
     * moment a cancellation it had let run out took effect, to the day it came
     * back. Both ends are in the account's own log — leaving writes a line
     * (App\Services\SubscriptionService::cancel) and so does every clearing of
     * it, whether the clinic took it back in time, bought a plan or an
     * administrator did it for them — so this is reconstructed like every other
     * rate here and nothing new is stored.
     *
     * An ending that was taken back BEFORE its day is no stretch at all: the
     * subscription was never interrupted, which is the whole point of being
     * able to take it back.
     *
     * @return array<int, array{from: CarbonImmutable, to: CarbonImmutable}>
     */
    private function gaps(User $user): array
    {
        $gaps = [];
        $end = null;
        foreach (array_reverse($this->events->forUser($user->id)) as $e) { // oldest first
            if ($e->kind !== 'end') {
                continue;
            }
            if ($e->to !== null) {
                // An end was set: `to` is the last day it covers, so the
                // subscription is over the moment after it (as a period's is).
                $end = CarbonImmutable::parse((string) $e->to)->addDay()->startOfDay();

                continue;
            }
            $at = CarbonImmutable::parse((string) $e->created_at);
            if ($end !== null && $end <= $at) {
                $gaps[] = ['from' => $end, 'to' => $at->startOfDay()];
            }
            $end = null;
        }

        return $gaps;
    }

    /**
     * The period that is running, as the chain reads it — or null for an
     * account that has none, which is ours.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable}|null
     */
    private function runningSpan(User $user, CarbonImmutable $now): ?array
    {
        $opened = CarbonImmutable::parse((string) $user->created_at);
        $spans = $user->is_admin ? [] : $this->spans($this->steps($user, $opened), $opened, $now, $this->gaps($user));
        $running = end($spans);

        return $running === false ? null : $running;
    }

    /**
     * The clock the account's history is read on: now, or the end of a
     * subscription that is over. Before that end nothing changes — a
     * cancellation that is still pending is a date in the future and bills as
     * if it weren't there.
     *
     * A second back from the end, because spans() takes its limit inclusively:
     * on the very instant the subscription ended it would otherwise open one
     * more period, beginning at that moment, which is the one thing the end
     * means it must not do.
     */
    private function clock(User $user, CarbonImmutable $now): CarbonImmutable
    {
        $ends = $user->ends_at === null ? null : CarbonImmutable::parse((string) $user->ends_at);

        return $ends !== null && $ends <= $now ? $ends->subSecond() : $now;
    }

    /**
     * What taking $blocks of space on right now costs up front: the part of
     * the month that period began which is still to come. Priced exactly as
     * the period itself prices space — BLOCK_PRICE_EUR buys a block for a
     * whole month, so a block taken on with a third of that month left costs
     * a third of it. That is the only share of a month space is ever charged:
     * every period after this one charges the block whole (space()). `until`
     * is the last day the period covers.
     *
     * It is the same money as the running period's own space line, paid
     * early, and not a charge beside it: from the next period the blocks are
     * simply part of the monthly rate, which periods() works out from the
     * account's log as it always did. So nothing is stored here and no rate
     * is frozen anywhere; what an order keeps is only what it was quoted
     * (App\Services\OrderService).
     *
     * Nothing to pay for an account that has no periods at all — ours — which
     * is also the only way `until` comes back empty.
     *
     * @return array{cents: int, until: string}
     */
    public function spaceUpFront(User $user, int $blocks): array
    {
        $now = CarbonImmutable::now();
        $running = $this->runningSpan($user, $now);
        if ($running === null) {
            return ['cents' => 0, 'until' => ''];
        }
        // A month from the period's first day is what a block's price buys, as in
        // space(), and the end of that month is what the share runs to — not the
        // period's own end, which another plan may cut short after the money for
        // those days has been taken.
        $monthEnd = $running['from']->addMonthNoOverflow();
        $month = $monthEnd->getTimestamp() - $running['from']->getTimestamp();
        $left = max(0, $monthEnd->getTimestamp() - $now->getTimestamp());

        return [
            'cents' => (int) round(max(0, $blocks) * StorageService::BLOCK_PRICE_EUR * 100 * ($left / $month)),
            // The last day the period covers, so it reads as the clinic lives it.
            'until' => $running['to']->subSecond()->format('Y-m-d'),
        ];
    }

    /**
     * What entering $plan right now costs up front: the whole of the charging
     * period the change starts — a month of that plan, and the space held
     * through it — with `until` its last day.
     *
     * A plan is paid in advance, which is what "a period is charged its plan
     * whole" already means in bill(): the period begins today, so there is no
     * share of it to work out.
     *
     * The space beside it is the same money as that period's own space line,
     * exactly as spaceUpFront() is for the period that is running: the blocks
     * the clinic already holds are held from the period's first instant, so they
     * cost a whole month, and any the move takes on are held from now and cost
     * the rest of it — which is what the account_events line written then makes
     * space() compute. So nothing is charged twice and no rate is stored, here
     * or anywhere else.
     *
     * The period being left is charged for the days it was used, by bill()
     * itself, and needs nothing from here.
     *
     * Asked only of a clinic: an administrator's account buys no plan
     * (App\Services\PlanService::change) and has no periods at all.
     *
     * @return array{cents: int, until: string}
     */
    public function planUpFront(User $user, string $plan, int $blocks): array
    {
        $now = CarbonImmutable::now();
        // The period a plan change starts: the day it is entered, as spans() reads
        // it out of the log afterwards, and a month from there without overflow.
        $from = $now->startOfDay();
        $to = $from->addMonthNoOverflow();
        $month = $to->getTimestamp() - $from->getTimestamp();
        $left = max(0, $to->getTimestamp() - $now->getTimestamp());
        $held = max(0, (int) $user->paid_blocks);
        // The space the period will actually hold, priced as space() prices it: the
        // blocks already held cost a whole month, the ones this payment takes on the
        // rest of the month from now. A move never gives blocks up
        // (App\Services\PlanService), so the second term is what it adds.
        $cents = StorageService::planPrice($plan) * 100
            + $held * StorageService::BLOCK_PRICE_EUR * 100
            + max(0, $blocks - $held) * StorageService::BLOCK_PRICE_EUR * 100 * ($left / $month);

        return [
            'cents' => (int) round($cents),
            // The last day the period covers, so it reads as the clinic lives it.
            'until' => $to->subSecond()->format('Y-m-d'),
        ];
    }

    /**
     * The periods themselves, oldest first: a month from the day a plan was
     * entered, cut short where another plan was entered inside it. The last
     * one is the one that is running, and it reaches past now.
     *
     * A clinic that cancelled, ran out and came back later was not subscribed
     * in between, so the chain jumps those stretches: no period is made inside
     * one and the months start again on the day it came back (gaps()). Without
     * that, a clinic away for half a year would be billed for every month it
     * was locked out of.
     *
     * @param  array<int, array{at: CarbonImmutable, plan: string, blocks: int}>  $steps
     * @param  array<int, array{from: CarbonImmutable, to: CarbonImmutable}>  $gaps
     * @return array<int, array{from: CarbonImmutable, to: CarbonImmutable}>
     */
    private function spans(array $steps, CarbonImmutable $opened, CarbonImmutable $now, array $gaps = []): array
    {
        // The days a plan was entered on: the account's first one, and every change
        // of it. The day, not the hour — a period starts the day a plan is entered,
        // so periods meet at midnight and no day is in two of them.
        $entered = [];
        $plan = null;
        foreach ($steps as $step) {
            if ($step['plan'] !== $plan) {
                $entered[] = $step['at']->startOfDay();
                $plan = $step['plan'];
            }
        }
        $spans = [];
        $from = $opened->startOfDay();
        $next = 1; // the next plan we haven't started a period for
        while ($from <= $now && count($spans) < 1000) {
            // A stretch the clinic was not subscribed for: the chain picks up on
            // the day it came back, which is where its own plan line is.
            foreach ($gaps as $gap) {
                if ($from >= $gap['from'] && $from < $gap['to']) {
                    $from = $gap['to'];
                }
            }
            if ($from > $now) {
                break; // the gap reaches past the clock: there is nothing after it
            }
            // No overflow, as everywhere a month is added here (reminders do the same):
            // plain addMonth() turns the 31st into the 3rd of the month after, and the
            // chain would then drift away from the day the plan was entered on.
            $to = $from->addMonthNoOverflow();
            while (isset($entered[$next]) && $entered[$next] <= $from) {
                $next++; // a plan entered at this very moment is this period's own
            }
            if (isset($entered[$next]) && $entered[$next] < $to) {
                $to = $entered[$next]; // another plan ends this period there and then
                $next++;
            }
            $spans[] = ['from' => $from, 'to' => $to];
            $from = $to;
        }

        return $spans;
    }

    /**
     * One period: its plan whole, its space by the month, and the SMS ordered
     * inside it.
     *
     * @param  array<int, array{at: CarbonImmutable, plan: string, blocks: int}>  $steps
     * @param  array<int, array{at: CarbonImmutable, cents: int}>  $sms
     * @return array{from: string, to: string, plan: string, plan_eur: float, space_eur: float, sms_eur: float, total_eur: float, space_gb: float, estimate: bool}
     */
    private function bill(CarbonImmutable $from, CarbonImmutable $to, array $steps, array $sms, bool $running): array
    {
        // Space is priced by the month, so a month from this period's first day is
        // what a block's price buys — not the period, which may have been cut short.
        $monthEnd = $from->addMonthNoOverflow();
        $month = $monthEnd->getTimestamp() - $from->getTimestamp();
        $length = max(1, $to->getTimestamp() - $from->getTimestamp());
        $spaceCents = $this->space($steps, $from, $to, $monthEnd);
        $blocks = 0.0;
        $plan = '';
        foreach ($steps as $i => $step) {
            $since = max($step['at']->getTimestamp(), $from->getTimestamp());
            $until = isset($steps[$i + 1]) ? $steps[$i + 1]['at']->getTimestamp() : $to->getTimestamp();
            $seconds = min($until, $to->getTimestamp()) - $since;
            if ($seconds <= 0) {
                continue; // outside this period, or a change on the heels of another
            }
            // What it held on average while the period lasted, for the clinic to check against.
            $blocks += $step['blocks'] * ($seconds / $length);
            $plan = $step['plan']; // a period is on one plan: entering another starts its own
        }
        // A plan is a month of that plan, not a tally of days — but a period the
        // clinic left early, by entering another plan, is charged only for the
        // share of the month it used. A period that ran its course, and the one
        // running now (charged to its end), are whole.
        $planCents = StorageService::planPrice($plan) * 100 * min(1.0, $length / $month);

        $smsCents = 0;
        foreach ($sms as $order) {
            if ($order['at'] >= $from && $order['at'] < $to) {
                $smsCents += $order['cents'];
            }
        }

        return [
            'from' => $from->format('Y-m-d'),
            // The last day the period covers, so it reads as the clinic lived it.
            'to' => $to->subSecond()->format('Y-m-d'),
            'plan' => $plan,
            'plan_eur' => round($planCents / 100, 2),
            'space_eur' => round($spaceCents / 100, 2),
            'sms_eur' => round($smsCents / 100, 2),
            'total_eur' => round(($planCents + $spaceCents + $smsCents) / 100, 2),
            'space_gb' => round($blocks * StorageService::BLOCK_GB, 1),
            'estimate' => $running,
        ];
    }

    /**
     * What a period's space comes to: a whole month of BLOCK_PRICE_EUR for
     * every block the clinic held when the period began, and the rest of the
     * month for blocks taken on inside it.
     *
     * Space is sold by the month, so the month is what it costs. Only the
     * first period a block is ever held in is a share of anything, and that
     * share is exactly what the clinic paid up front when it took the block
     * on (spaceUpFront(), planUpFront()) — so the two can never disagree.
     * Two things follow from the same rule:
     *
     *   A period another plan cut short is charged its space whole, unlike its
     *   plan. The plan is dropped for the one being entered; the space is not —
     *   it is carried into the new period, which charges it a whole month of
     *   its own, and a month of space sold is a month of space charged.
     *
     *   A block taken on inside a period is charged to the end of the MONTH
     *   that period began, never to the period's own end, which another plan
     *   may cut short after the money for those days has been taken.
     *
     * Giving a block up inside a period doesn't take its month back either:
     * the month was taken on, and the lower number is the rate from the next
     * period on. But no block is ever charged twice in one month: an increase
     * pays only for what it takes the clinic ABOVE the most it has already
     * been charged for inside the period, so blocks dropped and taken on again
     * can never come to more than a month of the blocks it actually held.
     *
     * @param  array<int, array{at: CarbonImmutable, plan: string, blocks: int}>  $steps
     */
    private function space(array $steps, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $monthEnd): float
    {
        $month = $monthEnd->getTimestamp() - $from->getTimestamp();
        $cents = 0.0;
        $held = 0; // what the clinic held when the period began
        $peak = 0; // and the most it has been charged for since
        foreach ($steps as $i => $step) {
            // The oldest step is what the account was opened with: it held from the
            // first period's own first instant, not from the hour of the day the
            // account was opened at (steps()).
            $at = $i === 0 ? min($step['at']->getTimestamp(), $from->getTimestamp()) : $step['at']->getTimestamp();
            if ($at <= $from->getTimestamp()) {
                $held = $peak = $step['blocks']; // the period starts with this much paid for
            } elseif ($at < $to->getTimestamp() && $step['blocks'] > $peak) {
                $cents += ($step['blocks'] - $peak) * StorageService::BLOCK_PRICE_EUR * 100
                    * (($monthEnd->getTimestamp() - $at) / $month);
                $peak = $step['blocks'];
            }
        }

        return $cents + $held * StorageService::BLOCK_PRICE_EUR * 100;
    }

    /**
     * What the account's plan and charged space were, over time: each step
     * holds from its own moment until the next one, and the first is what the
     * account was opened with. Read backwards from where it stands now
     * through its log — each change says what it was before it.
     *
     * @return array<int, array{at: CarbonImmutable, plan: string, blocks: int}>
     */
    private function steps(User $user, CarbonImmutable $opened): array
    {
        $plan = (string) $user->plan;
        $blocks = max(0, (int) $user->paid_blocks);
        $steps = [];
        foreach ($this->events->forUser($user->id) as $e) { // newest first
            if ($e->kind !== 'plan' && $e->kind !== 'space') {
                continue; // room given for nothing, or SMS: neither is the rate
            }
            // These values held from this change on; before it, what it says it was.
            $steps[] = ['at' => CarbonImmutable::parse((string) $e->created_at), 'plan' => $plan, 'blocks' => $blocks];
            if ($e->kind === 'plan') {
                $plan = (string) $e->from;
            } else {
                $blocks = max(0, (int) $e->from);
            }
        }
        $steps[] = ['at' => $opened, 'plan' => $plan, 'blocks' => $blocks];

        return array_reverse($steps);
    }

    /**
     * Every package the clinic ordered for itself, with when and what it cost
     * in cents. SMS an administrator credited it with are a gift or a
     * correction, not a sale, and are not in here.
     *
     * @return array<int, array{at: CarbonImmutable, cents: int}>
     */
    private function smsOrders(User $user): array
    {
        $orders = [];
        foreach ($this->events->forUser($user->id) as $e) {
            $ordered = (int) $e->to - (int) $e->from;
            if ($e->kind !== 'sms' || (int) $e->by_user_id !== $user->id || $ordered <= 0) {
                continue;
            }
            $orders[] = ['at' => CarbonImmutable::parse((string) $e->created_at), 'cents' => SmsService::priceCents($ordered)];
        }

        return $orders;
    }
}
