<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\AccountEventRepository;
use App\Repositories\UserRepository;
use Carbon\CarbonImmutable;

/**
 * Leaving: a clinic ending its own subscription.
 *
 * A plan is paid whole in advance (App\Services\BillingService), so cancelling
 * never takes away days the clinic has paid for. It ends at the end of the
 * charging period that is running: until that day nothing changes at all — the
 * clinic works, its bill for the period stands — and after it its own API is
 * closed to it (App\Http\Middleware\EnsureClinicOpen). Nothing more is ever
 * charged, because no period is made past the end.
 *
 * Three things are worth knowing about the shape:
 *
 *   IT IS A DATE, NOT A STATE. `users.ends_at` is the moment it ends, and
 *   every reader works it out from there — the lock, the bills, the card, the
 *   command that deletes the records. Nothing in VetPal runs on a schedule, so
 *   a state would need something to come along and set it; a date needs
 *   nobody, exactly as a clinic's whole billing history is reconstructed
 *   rather than stored.
 *
 *   IT CAN BE TAKEN BACK until it happens, which is the other half of being a
 *   date: keep() clears the column and the subscription was never interrupted.
 *   Once the end has passed there is nothing to take back — the way in is
 *   buying a plan, which clears it too (App\Services\ProfileService::changePlan)
 *   and starts a charging period that day.
 *
 *   THE RECORDS ARE KEPT FOR GRACE_DAYS AND THEN DELETED, which is a promise
 *   with a date in it and so has to be kept both ways: nothing deletes them
 *   before (an ended clinic can buy a plan and open them again) and
 *   `php artisan vetpal:purge-ended` is what deletes them after. The clinic is
 *   told the day in the dialog, on the card and on the page it is held at.
 *
 * What it is NOT: a refund. Nothing in VetPal is refunded — the period that is
 * running was paid, the SMS left are kept with the account, and space already
 * cannot be given back here.
 *
 * THE TRIAL ends the same way, which is why it lives here too: starting one
 * (startTrial) is a month of Clinic's features for nothing, with the day it
 * runs out written in the very same column. Everything after that day — the
 * lock, the grace period, the way back — is what a cancelled subscription
 * already does, and a clinic may take one ONCE (mayTrial).
 */
class SubscriptionService
{
    /**
     * How long an ended clinic's records and files are kept before they are
     * deleted. The one place the length lives: the page, the dialog, the card
     * and the command all read it from here, because a promise with a date in
     * it must not be able to drift from the thing that keeps it.
     *
     * 60 days is what plans.txt says of an abandoned trial, so there is one
     * figure for both.
     */
    public const GRACE_DAYS = 60;

    public function __construct(
        private UserRepository $users,
        private AccountEventRepository $events,
        private BillingService $billing,
        private PlanService $plans,
    ) {}

    /**
     * Whether this clinic may still start a trial. ONCE is the whole of the
     * rule, and it needs nothing stored: taking it writes a plan line in the
     * account's log, and a clinic that has ever changed plan — by taking the
     * trial or by buying anything — can never take one
     * (App\Repositories\AccountEventRepository::hasChangedPlan).
     *
     * Never an administrator's account (ours is not one that subscribes), and
     * never one that is already ending: a clinic on its way out is not at the
     * start of a subscription.
     */
    public function mayTrial(User $clinic): bool
    {
        return ! $clinic->is_admin && $clinic->ends_at === null && ! $this->events->hasChangedPlan((int) $clinic->id);
    }

    /**
     * Start it: a month of the trial, free, with Clinic's own features
     * (plans.txt), and the day it ends written down with it.
     *
     * The end is the charging period's own end, read back after the plan is
     * written — entering a plan starts a period, so the two can never say
     * different days. From there it is the ordinary ending: the clinic works
     * until that day, the lock closes afterwards
     * (App\Http\Middleware\EnsureClinicOpen), its records are kept GRACE_DAYS
     * and then deleted, and buying a plan clears the date and starts a
     * subscription (App\Repositories\UserRepository::setPlan).
     *
     * @return array{plan: string, ends_at: ?string, ended: bool, keeps_until: ?string}
     *
     * @throws RecordException 422 an administrator's, one that has changed plan, one already ending, or files too big
     */
    public function startTrial(User $clinic): array
    {
        if ($clinic->is_admin) {
            throw new RecordException([__('An administrator stays on the trial plan.')]);
        }
        if ($clinic->ends_at !== null) {
            throw new RecordException([__('Your subscription is already ending on :date.',
                ['date' => $this->lastDay($clinic->ends_at)])]);
        }
        if ($this->events->hasChangedPlan((int) $clinic->id)) {
            throw new RecordException([__('A trial is only for the start of a subscription, and this account has already changed plan.')]);
        }
        $move = $this->plans->trialMove($clinic);
        $was = ['plan' => (string) $clinic->plan, 'blocks' => max(0, (int) $clinic->paid_blocks)];
        // Worked out while the row still reads as it does: an administrator's
        // gift is the room above what the old plan and blocks paid for.
        $allowance = PlanService::allowance($clinic, $move['plan'], $move['blocks']);
        $this->users->setPlan($clinic, $move['plan'], $allowance, $move['blocks']);

        $rate = StorageService::monthlyRate($move['plan'], $move['blocks']);
        // Space first, plan second, as for every move (App\Services\ProfileService::changePlan).
        if ($move['blocks'] !== $was['blocks']) {
            $this->events->add($clinic->id, $clinic, 'space', (string) $was['blocks'], (string) $move['blocks'], $rate);
        }
        $this->events->add($clinic->id, $clinic, 'plan', $was['plan'], $move['plan'], $rate);

        // The month it has just entered, read back from the log that entered it.
        $ends = $this->billing->endOfRunningPeriod($clinic);
        $this->users->setEndsAt($clinic, $ends === null ? null : $ends->format('Y-m-d H:i:s'));
        if ($ends !== null) {
            $this->events->add($clinic->id, $clinic, 'end', null, $ends->subSecond()->format('Y-m-d'), $rate);
        }

        return ['plan' => $move['plan']] + $this->state($clinic);
    }

    /**
     * End the subscription at the end of the period the clinic has paid for.
     *
     * @return array{ends_at: ?string, ended: bool, keeps_until: ?string}
     *
     * @throws RecordException 422 an administrator's account, or one already ending
     */
    public function cancel(User $clinic): array
    {
        // We run VetPal rather than subscribe to it: an administrator's account
        // has no charging periods at all, so there is no end to put on it.
        if ($clinic->is_admin) {
            throw new RecordException([__('An administrator stays on the trial plan.')]);
        }
        if ($clinic->ends_at !== null) {
            throw new RecordException([__('Your subscription is already ending on :date.',
                ['date' => $this->lastDay($clinic->ends_at)])]);
        }
        $ends = $this->billing->endOfRunningPeriod($clinic)
            ?? throw new RecordException([__('There is nothing to cancel.')]);

        $this->users->setEndsAt($clinic, $ends->format('Y-m-d H:i:s'));
        // The log is the only record of what an account used to be, so leaving
        // is a line in it like every change of plan or space. Its kind is its
        // own: App\Services\BillingService reads `plan` and `space` to rebuild
        // the rates and passes over everything else, so this changes no money.
        $this->events->add($clinic->id, $clinic, 'end', null, $ends->subSecond()->format('Y-m-d'),
            StorageService::monthlyRate((string) $clinic->plan, (int) $clinic->paid_blocks));

        // No refresh: setEndsAt() wrote through this very row.
        return $this->state($clinic);
    }

    /**
     * Take it back, while there is still something to take back: the column is
     * cleared and the subscription goes on as if it had never been ended.
     *
     * @return array{ends_at: ?string, ended: bool, keeps_until: ?string}
     *
     * @throws RecordException 422 nothing is ending, or it has already ended
     */
    public function keep(User $clinic): array
    {
        if ($clinic->ends_at === null) {
            throw new RecordException([__('Your subscription is not ending.')]);
        }
        if ((string) $clinic->plan === AccountService::TRIAL) {
            // A trial's end is not a cancellation to take back: it is how long
            // the trial is. What is left is to choose a plan.
            throw new RecordException([__('Your trial ends on :date. Choose a plan to go on.',
                ['date' => $this->lastDay($clinic->ends_at)])]);
        }
        if (self::ended($clinic)) {
            // Over is over: what is left is to come back on a plan, which is a
            // purchase and starts a charging period of its own.
            throw new RecordException([__('Your subscription has already ended. Choose a plan to come back.')]);
        }
        $was = $this->lastDay($clinic->ends_at);
        $this->users->setEndsAt($clinic, null);
        $this->events->add($clinic->id, $clinic, 'end', $was, null,
            StorageService::monthlyRate((string) $clinic->plan, (int) $clinic->paid_blocks));

        return $this->state($clinic);
    }

    /**
     * Where the clinic stands: the last day it works, whether that day has
     * passed, and the day its records are kept until. All three null for a
     * clinic that has not cancelled, which is what the card reads as "nothing
     * to say".
     *
     * @return array{ends_at: ?string, ended: bool, keeps_until: ?string}
     */
    public function state(User $clinic): array
    {
        if ($clinic->ends_at === null) {
            return ['ends_at' => null, 'ended' => false, 'keeps_until' => null];
        }

        return [
            'ends_at' => $this->lastDay($clinic->ends_at),
            'ended' => self::ended($clinic),
            // The last day the records are there: they go on the day after it.
            'keeps_until' => CarbonImmutable::parse((string) $clinic->ends_at)
                ->addDays(self::GRACE_DAYS)->subSecond()->format('Y-m-d'),
        ];
    }

    /**
     * Whether the subscription is over — the question the lock asks of every
     * request, and the one that makes coming back on the plan the clinic left
     * a purchase rather than a no-op (App\Services\PlanService::change).
     *
     * Static because it only reads the row, like PlanService::blocksWith and
     * StorageService::planGb: everything that has the row can ask it.
     */
    public static function ended(User $clinic): bool
    {
        return $clinic->ends_at !== null
            && CarbonImmutable::parse((string) $clinic->ends_at) <= CarbonImmutable::now();
    }

    /**
     * The clinics whose records may now be deleted: ended, and the grace
     * period over. Read by `php artisan vetpal:purge-ended` and by nothing
     * else — it is the only thing that acts on this answer.
     *
     * @return array<int, User>
     */
    public function purgeable(?int $id = null): array
    {
        return $this->users->endedBefore(CarbonImmutable::now()->subDays(self::GRACE_DAYS)->format('Y-m-d H:i:s'), $id);
    }

    /**
     * The last day a subscription covers, as the clinic lives it: `ends_at` is
     * the moment after it, exactly as a charging period's `to` is
     * (App\Services\BillingService::bill).
     */
    private function lastDay(mixed $endsAt): string
    {
        return CarbonImmutable::parse((string) $endsAt)->subSecond()->format('Y-m-d');
    }
}
