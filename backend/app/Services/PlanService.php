<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\User;

/**
 * What a clinic may move its own plan to, and what the move takes with it.
 *
 * The plan used to be an administrator's alone (App\Services\AccountService).
 * A clinic now buys it like a package of SMS or space on top of it: picking
 * one makes an order, the payment is what changes anything
 * (App\Services\OrderService), and the change starts a charging period of its
 * own there and then — which needs nothing new, because
 * App\Services\BillingService already starts a period on the day a plan is
 * entered and reads that day out of the account's log.
 *
 * Three things live here, and nothing else does:
 *
 *   WHICH PLANS ARE SOLD. The trial is not one of them: it belongs to the
 *   start of a subscription, it is ours to give, and an account that has
 *   changed plan can never go back on it (AccountService::TRIAL,
 *   App\Repositories\AccountEventRepository::hasChangedPlan). An
 *   administrator's own account buys nothing at all — we run VetPal, we don't
 *   subscribe to it.
 *
 *   WHETHER THE FILES FIT. A plan comes with room (StorageService::PLAN_GB),
 *   and a clinic moving to a smaller one may already be using more than that.
 *   It is not refused outright and nothing is ever deleted to make room: the
 *   move takes on the blocks the files need, at BLOCK_PRICE_EUR a month each,
 *   in the same purchase. What counts is the space the files actually TAKE —
 *   never the allowance, which an administrator may have raised for nothing,
 *   and never the blocks already bought, which are a rate and not a measure.
 *
 *   WHAT THE ALLOWANCE BECOMES. users.storage_limit is what an account may
 *   use, and it is two things added together: the space its plan and its
 *   blocks pay for, and whatever room an administrator gave it on top for
 *   nothing. A plan change recomputes the first and keeps the second, so a
 *   gift survives a change of plan while a downgrade can't quietly keep room
 *   the clinic has stopped paying for. It is the one place in VetPal where an
 *   allowance may go DOWN by itself, which is why the gift is worked out
 *   before anything is written.
 *
 * Blocks are never given up here, exactly as the space slider's floor refuses
 * to go below what is already charged for: a clinic must not be able to
 * undercut its own rate from its own settings. So a move keeps the blocks it
 * has, and takes on more only where the files need them.
 *
 * A clinic whose subscription has ENDED is the one account that may buy the
 * plan it is already on: it is still nominally on the plan it left, and coming
 * back is a purchase like any other (App\Services\SubscriptionService).
 */
class PlanService
{
    /**
     * The plans a clinic may buy itself, in the order they are offered.
     *
     * Not AccountService::PLANS: that list has the trial in it, and the trial
     * is not for sale. Everything else about a plan — what it costs and the
     * room it comes with — is StorageService's, so there is one figure for the
     * card, the rate and the bill.
     */
    public const SELLABLE = ['basic', 'clinic', 'pro'];

    public function __construct(private StorageService $storage) {}

    /**
     * The plan a clinic picked to BUY, as one we actually sell — and nothing
     * else. Beside SELLABLE so the rule and its wording can't drift from the
     * list they are about, as SmsService::packageSize is beside PACKAGES.
     *
     * @throws RecordException 422 for anything that is not one of them (the trial included)
     */
    public static function sellable(mixed $plan): string
    {
        $value = is_string($plan) ? $plan : '';
        if (! in_array($value, self::SELLABLE, true)) {
            throw new RecordException([__(':field: one of the plans we sell (:plans)',
                ['field' => __('Plan'), 'plans' => implode(', ', self::SELLABLE)])]);
        }

        return $value;
    }

    /**
     * The blocks a move to $plan leaves the clinic charged for: what its files
     * need there, and never fewer than it is already charged for — a clinic
     * must not be able to undercut its own rate from its own settings.
     *
     * The one place both catalogue() and change() work it out, so the figure on
     * the card is the rate the move would set.
     */
    public static function blocksWith(int $usedBytes, string $plan, int $held): int
    {
        return max($held, self::blocksNeeded($usedBytes, $plan));
    }

    /**
     * How many blocks of space the clinic's files need on top of a plan's own
     * room: whole blocks, the same rule a slider's choice goes through
     * (StorageService::blocksFor), counted from the bytes the files TAKE.
     *
     * 0 while they fit — which is every upgrade, and most downgrades.
     */
    public static function blocksNeeded(int $usedBytes, string $plan): int
    {
        return StorageService::blocksFor($plan, $usedBytes / StorageService::GB);
    }

    /**
     * The plans on offer, as the clinic's settings page reads them: what each
     * costs, the room it comes with, whether it is the one in use, and what
     * moving to it would come to — the blocks the files would need included,
     * so the figure on the card is the rate the move would set.
     *
     * `too_small` is a plan the clinic cannot move to from here at all: its
     * files would need more blocks than it may take on itself. It is said on
     * the card rather than discovered by pressing the button.
     *
     * @return array<int, array{plan: string, price_eur: int, gb: float, current: bool, blocks: int, extra_gb: float, monthly_eur: int, too_small: bool}>
     */
    public function catalogue(User $clinic): array
    {
        $used = $this->storage->used();
        $held = max(0, (int) $clinic->paid_blocks);

        return array_map(fn (string $plan) => $this->offer($clinic, $plan, $used, $held), self::SELLABLE);
    }

    /**
     * The trial as the same card reads it: free, Clinic's own features
     * (shared/plans.ts) and the room plans.txt gives it, with `blocks` the
     * space the clinic's files would need on top — nothing at all for the new
     * account this is really for.
     *
     * Beside catalogue() and not in it: the trial is not one of the three on
     * offer, it is ours to give rather than sold, and it can be taken once
     * (App\Services\SubscriptionService::mayTrial).
     *
     * @return array{plan: string, price_eur: int, gb: float, current: bool, blocks: int, extra_gb: float, monthly_eur: int, too_small: bool}
     */
    public function trialOffer(User $clinic): array
    {
        return $this->offer($clinic, AccountService::TRIAL, $this->storage->used(), max(0, (int) $clinic->paid_blocks));
    }

    /**
     * The move onto the trial: the plan, the blocks its files need and the room
     * that leaves. change()'s own answer, which the trial cannot go through
     * because that one sells only the three plans
     * (App\Services\SubscriptionService::startTrial writes it).
     *
     * @return array{plan: string, blocks: int, gb: float}
     *
     * @throws RecordException 422 files too big for what a clinic may take on itself
     */
    public function trialMove(User $clinic): array
    {
        $blocks = self::blocksWith($this->storage->used(), AccountService::TRIAL, max(0, (int) $clinic->paid_blocks));
        if ($blocks > StorageService::SELF_SERVE_BLOCKS) {
            throw new RecordException([__('Your files need more room than you can take on here. Write to us and we will sort it out.')]);
        }

        return [
            'plan' => AccountService::TRIAL,
            'blocks' => $blocks,
            'gb' => StorageService::planGb(AccountService::TRIAL) + $blocks * StorageService::BLOCK_GB,
        ];
    }

    /**
     * One plan as a card: what it costs, the room it comes with, the blocks
     * moving to it would hold the clinic to and what that comes to a month.
     *
     * @return array{plan: string, price_eur: int, gb: float, current: bool, blocks: int, extra_gb: float, monthly_eur: int, too_small: bool}
     */
    private function offer(User $clinic, string $plan, int $used, int $held): array
    {
        $blocks = self::blocksWith($used, $plan, $held);

        return [
            'plan' => $plan,
            'price_eur' => StorageService::planPrice($plan),
            'gb' => StorageService::planGb($plan),
            'current' => $plan === (string) $clinic->plan,
            'blocks' => $blocks,
            'extra_gb' => (float) ($blocks * StorageService::BLOCK_GB),
            'monthly_eur' => StorageService::monthlyRate($plan, $blocks),
            'too_small' => $blocks > StorageService::SELF_SERVE_BLOCKS,
        ];
    }

    /**
     * The move itself: the plan, the blocks it is held to, and the room that
     * leaves. What the payment will write, worked out from the clinic's own
     * figures and never from anything the browser sent — the files are
     * measured here (App\Repositories\AttachmentRepository::usedBytes).
     *
     * @return array{plan: string, blocks: int, gb: float}
     *
     * @throws RecordException 422 not a plan we sell, the one it is on, an administrator's, or more space than it may take on
     */
    public function change(User $clinic, mixed $plan): array
    {
        $want = self::sellable($plan);
        // An administrator stays on the trial: ours is not an account that
        // subscribes, and BillingService never charges it a period (the same
        // refusal AccountService makes of us).
        if ($clinic->is_admin) {
            throw new RecordException([__('An administrator stays on the trial plan.')]);
        }
        // A clinic whose subscription has ended is still ON the plan it left, and
        // coming back on that very plan is what most of them will do: it starts a
        // charging period and clears the ending, so there is something to sell
        // after all (App\Services\SubscriptionService). For everyone else the
        // plan it is on is nothing to sell: an order would take money and leave
        // neither a plan nor a line in the account's log.
        if ($want === (string) $clinic->plan && ! SubscriptionService::ended($clinic)) {
            throw new RecordException([__('You are already on this plan.')]);
        }
        $blocks = self::blocksWith($this->storage->used(), $want, max(0, (int) $clinic->paid_blocks));
        if ($blocks > StorageService::SELF_SERVE_BLOCKS) {
            throw new RecordException([__('Your files need more room than you can take on here. Write to us and we will sort it out.')]);
        }

        return [
            'plan' => $want,
            'blocks' => $blocks,
            'gb' => StorageService::planGb($want) + $blocks * StorageService::BLOCK_GB,
        ];
    }

    /**
     * What the account may use once it is on $plan with $blocks: the space
     * that pays for, plus the room an administrator gave it for nothing.
     *
     * NULL where there is neither — an account that has never been given or
     * bought anything keeps the plain "whatever the plan comes with" its
     * column means, instead of being pinned to a number that would then have
     * to be moved by hand the next time a plan's room changes.
     */
    public static function allowance(User $clinic, string $plan, int $blocks): ?int
    {
        $held = StorageService::soldLimit((string) $clinic->plan, (int) $clinic->paid_blocks);
        // Room above what it was paying for was given, not sold: it is kept as it
        // is, so a plan change neither takes back a gift nor turns one into a sale.
        $gift = $clinic->storage_limit === null ? 0 : max(0, (int) $clinic->storage_limit - $held);
        if ($gift === 0 && $blocks === 0) {
            return null;
        }

        return StorageService::soldLimit($plan, $blocks) + $gift;
    }
}
