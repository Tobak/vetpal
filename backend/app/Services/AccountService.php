<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\AccountEventRepository;
use App\Repositories\AccountRepository;
use App\Repositories\UserRepository;
use Carbon\CarbonImmutable;

/**
 * The administrators' view of the accounts: each one's plan, whether it may
 * sign in, how big its clinic is and how much of its file space is used. A
 * deactivated account is signed out at once and can't sign in again until it
 * is activated.
 *
 * An account's file space is its plan's (App\Services\StorageService::PLAN_GB)
 * until an administrator gives that one account its own allowance, which then
 * stays with it through a change of plan — so extra space can be sold without
 * moving the clinic to another plan.
 *
 * Two things about the plans are fixed here. An administrator is permanently
 * on the trial plan — we run VetPal rather than subscribe to it, and the trial
 * carries what Clinic does (plans.txt) — so an administrator's plan is never
 * changed. And a clinic may be put on the trial only at the start of its
 * subscription: once it has changed plan at all, the trial is over for good.
 *
 * SMS to the animals' owners are not part of the plan at all (plans.txt):
 * they are ordered in packages and counted in the account's own row. An
 * administrator gives an account more of them (add_sms) or takes some back,
 * and sees how many it has sent in all — which the clinic itself never does
 * (App\Services\SmsService).
 *
 * A clinic that has cancelled its subscription shows the day it ends, and an
 * administrator can take that ending back for one that asks us to — never set
 * one, which is the clinic's own and is worked out from the period it has paid
 * for (App\Services\SubscriptionService).
 *
 * Two things are set here, apart: the space the account may use (its
 * allowance, charged for nothing) and the space it is charged for (whole
 * blocks above its plan, which make up its monthly rate). Charging for more
 * space raises the allowance to cover it — nobody pays for room they don't
 * have — while charging for less leaves the allowance alone: room is taken
 * back by lowering the allowance itself.
 */
class AccountService
{
    public const PLANS = ['trial', 'basic', 'clinic', 'pro'];

    /** The plan a subscription may start on, once, and the one administrators stay on. */
    public const TRIAL = 'trial';

    /** How long a note an administrator may keep about one account. */
    public const MAX_NOTES = 2000;

    /** The most space one account can be given, in GB: a guard against a typo, not a policy. 0 is allowed and means no room at all. */
    public const MAX_STORAGE_GB = 10000;

    /** Space is set in GB to this many decimals, so half a gigabyte or a quarter of one can be given. */
    public const STORAGE_DECIMALS = 2;

    public function __construct(private AccountRepository $accounts, private AccountEventRepository $events,
        private SmsService $sms, private BillingService $billing, private UserRepository $users) {}

    /**
     * The most blocks of space one account can be charged for: as many as fit
     * under MAX_STORAGE_GB above the largest plan, so the allowance that
     * follows a sale stays inside that guard too.
     */
    public static function maxPaidBlocks(): int
    {
        return (int) floor((self::MAX_STORAGE_GB - max(StorageService::PLAN_GB)) / StorageService::BLOCK_GB);
    }

    /**
     * One page of accounts, and how many there are in all: the panel's list,
     * narrowed by what was typed into its search box and its filters
     * (App\Repositories\AccountRepository::page).
     *
     * @param  array<string, mixed>  $filters
     * @return array{data: array<int, array<string, mixed>>, total: int}
     */
    public function page(array $filters): array
    {
        $page = $this->accounts->page($filters);
        // One row per clinic; the colleagues invited into each are named on it,
        // read for this page's clinics alone.
        $people = $this->accounts->peopleByClinic(array_map(fn (object $a) => (int) $a->id, $page['data']));

        return [
            'data' => array_map(fn (object $a) => $this->row($a, $people), $page['data']),
            'total' => $page['total'],
        ];
    }

    /**
     * One account, as its row in that list reads: what the account's own page
     * is drawn from, and what every change to it answers with.
     *
     * @return array<string, mixed>
     */
    public function one(int $id): array
    {
        $row = $this->accounts->one($id) ?? throw RecordException::notFound();

        return $this->row($row, $this->accounts->peopleByClinic([$id]));
    }

    /**
     * What a row says about an account. The one place it is worked out, so the
     * list, the account's own page and the answer to a change can't disagree.
     *
     * @param  array<int, array<int, object>>  $people
     * @return array<string, mixed>
     */
    private function row(object $a, array $people): array
    {
        $plan = (string) $a->plan;
        // What it may use: its own allowance when it has one, else its plan's.
        $limit = $a->storage_limit !== null ? (int) $a->storage_limit : StorageService::planLimit($plan);
        // What it is charged for is the space sold to it, never the allowance it was given.
        $blocks = max(0, (int) $a->paid_blocks);
        $paid = StorageService::paidGb($plan, $blocks);

        return [
            'id' => (int) $a->id, 'name' => $a->name, 'email' => $a->email, 'plan' => $a->plan,
            'active' => (bool) $a->active, 'is_admin' => (bool) $a->is_admin, 'created_at' => $a->created_at,
            // The day its subscription ends, if the clinic has cancelled
            // (App\Services\SubscriptionService): null for one that has not,
            // and `ended` once that day has passed.
            'ends_at' => $a->ends_at === null ? null : substr((string) $a->ends_at, 0, 10),
            'ended' => $a->ends_at !== null && (string) $a->ends_at <= (string) now(),
            'period_until' => $this->periodUntil($a),
            // Whether it may still be put on a trial: only at the start of a
            // subscription, and an administrator is on one for good anyway.
            'can_trial' => ! (bool) $a->is_admin && (int) $a->plan_changes === 0,
            'owners' => (int) $a->owners, 'patients' => (int) $a->patients, 'appointments' => (int) $a->appointments,
            'storage_bytes' => (int) $a->storage_bytes, 'unread_messages' => (int) $a->unread_messages,
            'storage_limit' => $limit,
            'storage_limit_own' => $a->storage_limit !== null,
            // The space its rate buys: the plan's own, plus the blocks it bought.
            // Raising the allowance below does not change these.
            'paid_blocks' => $blocks,
            'plan_gb' => $paid['plan'],
            'bought_gb' => $paid['bought'],
            // What it comes to a month, without VAT: its plan plus the space above it (plans.txt).
            'plan_price_eur' => StorageService::planPrice($plan),
            'space_price_eur' => $blocks * StorageService::BLOCK_PRICE_EUR,
            'monthly_rate_eur' => StorageService::monthlyRate($plan, $blocks),
            // SMS to the owners, outside the plan (plans.txt): what the account
            // was given, what it has sent, and what that leaves it. The clinic is
            // only ever told the last of the three.
            'sms_credits' => (int) $a->sms_credits,
            'sms_used' => (int) $a->sms_used,
            'sms_left' => SmsService::left((int) $a->sms_credits, (int) $a->sms_used),
            // Only administrators ever see this.
            'notes' => $a->notes,
            'last_active' => $a->last_active ? date('Y-m-d H:i', (int) $a->last_active) : null,
            // The colleagues working in this clinic: logins of it, with no plan,
            // space or records of their own, so they get no row in this table.
            'people' => array_map(fn (object $p) => [
                'id' => (int) $p->id, 'name' => $p->name, 'email' => $p->email, 'joined_at' => $p->created_at,
            ], $people[(int) $a->id] ?? []),
        ];
    }

    /**
     * The last day of the charging period running now, as the clinic's own
     * bill reads it (App\Services\BillingService::endOfRunningPeriod): when it
     * is next charged, or — for one that is ending — the day it stops.
     *
     * Null for an administrator's account, which has no periods, and for one
     * that has ended: nothing is running, and the badge already says so. The
     * period is worked out from the account's log as the bill is, never
     * stored, so a page of the list reads that log once per account.
     */
    private function periodUntil(object $a): ?string
    {
        if ((bool) $a->is_admin || ($a->ends_at !== null && (string) $a->ends_at <= (string) now())) {
            return null;
        }
        $user = (new User)->forceFill([
            'id' => (int) $a->id, 'plan' => $a->plan, 'paid_blocks' => $a->paid_blocks,
            'ends_at' => $a->ends_at, 'is_admin' => (bool) $a->is_admin, 'created_at' => $a->created_at,
        ]);
        $end = $this->billing->endOfRunningPeriod($user);

        // `to` is the moment after the last day, as a period's always is.
        return $end?->subSecond()->format('Y-m-d');
    }

    /**
     * Change an account's plan, its file space, the space it is charged for,
     * the note kept about it and / or whether it may sign in; never one's own
     * access. A storage_limit of null (or '') gives the account its plan's
     * space back; 0 leaves it no room for new files, while everything it
     * already has stays readable. paid_blocks is what it pays for: raising it
     * raises the allowance to the space sold, unless it is already higher.
     * add_sms gives it that many more SMS to send (a negative number takes
     * some back); it is not a total, and never touches what it has sent.
     */
    public function update(User $admin, int $id, array $input): array
    {
        $user = $this->accounts->find($id) ?? throw RecordException::notFound();
        // Accounts are clinics. A colleague invited into one (users.clinic_id) is a
        // login of it, with no plan, space or SMS of its own to change — and all()
        // doesn't list it, so a change here would be written and then answered with
        // nothing for the panel to put back in the row.
        if (! $user->isOwner()) {
            throw RecordException::notFound();
        }
        // How it reads now, to log what this change makes of it.
        $before = ['plan' => (string) $user->plan, 'paid_blocks' => (int) $user->paid_blocks,
            'storage_limit' => $user->storage_limit, 'ends_at' => $user->ends_at];
        $values = [];
        if (array_key_exists('plan', $input)) {
            if (! in_array($input['plan'], self::PLANS, true)) {
                throw new RecordException([__(':field: invalid value', ['field' => __('Plan')])]);
            }
            // An administrator stays on the trial: ours is not an account that subscribes.
            if ($user->is_admin && $input['plan'] !== self::TRIAL) {
                throw new RecordException([__('An administrator stays on the trial plan.')]);
            }
            // A trial belongs to the start of a subscription: an account that has
            // moved plan once has had it, and can't be put back on one.
            if ($input['plan'] === self::TRIAL && ! $user->is_admin && $this->events->hasChangedPlan($user->id)) {
                throw new RecordException([__('A trial is only for the start of a subscription, and this account has already changed plan.')]);
            }
            $values['plan'] = $input['plan'];
        }
        if (array_key_exists('storage_limit', $input)) {
            $values['storage_limit'] = $this->storageLimit($input['storage_limit']);
        }
        if (array_key_exists('paid_blocks', $input)) {
            $plan = (string) ($values['plan'] ?? $user->plan);
            $values['paid_blocks'] = $blocks = $this->paidBlocks($input['paid_blocks']);
            // What it pays for, it must have: the allowance is raised to the space
            // sold. Charging for less takes nothing away — room is given back by
            // lowering the allowance, so space given for nothing is never a sale.
            $sold = StorageService::soldLimit($plan, $blocks);
            $allowed = array_key_exists('storage_limit', $values) ? $values['storage_limit'] : $user->storage_limit;
            $values['storage_limit'] = max($allowed ?? StorageService::planLimit($plan), $sold);
        }
        // Checked here with everything else, applied once the rest is saved: SMS
        // are counted in the row itself, so they are not part of $values.
        $addSms = array_key_exists('add_sms', $input) ? $this->addSms($input['add_sms']) : null;
        if (array_key_exists('notes', $input)) {
            if (! is_string($input['notes']) && $input['notes'] !== null) {
                throw new RecordException([__(':field: invalid value', ['field' => __('Notes')])]);
            }
            $note = trim((string) $input['notes']);
            if (mb_strlen($note) > self::MAX_NOTES) {
                throw new RecordException([__(':field: too long (max :max characters)', ['field' => __('Notes'), 'max' => self::MAX_NOTES])]);
            }
            $values['notes'] = $note === '' ? null : $note;
        }
        // Taking an ending back for a clinic that asks us to: only ever to NULL,
        // because an end is the clinic's own to set and is worked out from the
        // period it has paid for (App\Services\SubscriptionService::cancel).
        if (array_key_exists('ends_at', $input)) {
            if ($input['ends_at'] !== null && $input['ends_at'] !== '') {
                throw new RecordException([__(':field: invalid value', ['field' => __('Subscription')])]);
            }
            $values['ends_at'] = null;
        }
        if (array_key_exists('active', $input)) {
            if (! is_bool($input['active'])) {
                throw new RecordException([__(':field: invalid value', ['field' => __('Active')])]);
            }
            if (! $input['active'] && $user->id === $admin->id) {
                throw new RecordException([__('You can\'t deactivate your own account.')]);
            }
            $values['active'] = $input['active'];
        }
        $this->accounts->update($user, $values);
        if (($values['active'] ?? true) === false) {
            // Closing a clinic signs out everyone working in it, not just the holder.
            $this->users->endClinicSessions((int) $user->id);
        }
        $this->record($admin, $user->refresh(), $input, $before);
        // A trial lasts a month, whoever put the account on it: an administrator
        // setting one here gives it the same end the clinic's own would get
        // (App\Services\SubscriptionService::startTrial). After record(), since
        // the end is read out of the very log line it has just written — that
        // line is what starts the period the trial runs to.
        if (($values['plan'] ?? null) === self::TRIAL && ! $user->is_admin && $before['plan'] !== self::TRIAL) {
            $ends = $this->billing->endOfRunningPeriod($user->refresh());
            $this->users->setEndsAt($user, $ends === null ? null : $ends->format('Y-m-d H:i:s'));
        }
        // Giving it more SMS writes its own line in the log, with who did it.
        if ($addSms !== null) {
            $this->sms->credit($user, $admin, $addSms);
        }

        return $this->one((int) $user->id);
    }

    /**
     * What one account's charging periods come to, newest first: the same
     * figures the clinic sees in its own settings (App\Services\BillingService).
     */
    public function bills(int $id): array
    {
        return $this->billing->periods($this->accounts->find($id) ?? throw RecordException::notFound());
    }

    /**
     * And what its next month comes to, if nothing changes: the same figure
     * the clinic is shown in its own settings (App\Services\BillingService::next).
     *
     * @return array<string, mixed>|null
     */
    public function nextBill(int $id): ?array
    {
        return $this->billing->next($this->accounts->find($id) ?? throw RecordException::notFound());
    }

    /** One account's log, newest first: what was done to its plan and its space. */
    public function log(int $id): array
    {
        $user = $this->accounts->find($id) ?? throw RecordException::notFound();

        return array_map(fn (object $e) => [
            'id' => (int) $e->id,
            'kind' => $e->kind,
            'from' => $e->from,
            'to' => $e->to,
            'monthly_rate_eur' => (int) $e->monthly_rate_eur,
            'by' => $e->by_name !== '' ? $e->by_name : null,
            'by_self' => (int) $e->by_user_id === $user->id,
            'at' => substr((string) $e->created_at, 0, 16),
        ], $this->events->forUser($user->id));
    }

    /**
     * What this change makes of the account, for its log: a line for each thing
     * the administrator set — its plan, the blocks it is charged for, the room it
     * is allowed — with the rate left behind. An allowance that only followed a
     * sale is part of that sale, not a line of its own.
     */
    private function record(User $admin, User $user, array $input, array $before): void
    {
        $rate = StorageService::monthlyRate((string) $user->plan, (int) $user->paid_blocks);
        $gb = fn (?int $bytes) => $bytes === null ? null : rtrim(rtrim(number_format($bytes / (1024 ** 3), self::STORAGE_DECIMALS, '.', ''), '0'), '.');
        if (array_key_exists('plan', $input) && $before['plan'] !== (string) $user->plan) {
            $this->events->add($user->id, $admin, 'plan', $before['plan'], (string) $user->plan, $rate);
        }
        if (array_key_exists('paid_blocks', $input) && $before['paid_blocks'] !== (int) $user->paid_blocks) {
            $this->events->add($user->id, $admin, 'space', (string) $before['paid_blocks'], (string) $user->paid_blocks, $rate);
        }
        if (array_key_exists('storage_limit', $input) && $before['storage_limit'] !== $user->storage_limit) {
            $this->events->add($user->id, $admin, 'allowance', $gb($before['storage_limit']), $gb($user->storage_limit), $rate);
        }
        // An ending taken back for the clinic: the far end of a stretch it was
        // not subscribed for, which App\Services\BillingService reads from here.
        if ($before['ends_at'] !== null && $user->ends_at === null) {
            // The day the clinic was told, which is the last the subscription
            // covered: `ends_at` is the moment after it, as a period's `to` is.
            $this->events->add($user->id, $admin, 'end',
                CarbonImmutable::parse((string) $before['ends_at'])->subSecond()->format('Y-m-d'), null, $rate);
        }
    }

    /**
     * GB from an administrator as bytes, to STORAGE_DECIMALS decimals (0.5 GB
     * is 536870912); null for "whatever the plan comes with", 0 for no room
     * at all (nothing more can be uploaded).
     */
    private function storageLimit(mixed $gb): ?int
    {
        if ($gb === null || $gb === '') {
            return null;
        }
        $value = is_numeric($gb) ? (float) $gb : -1.0;
        if ($value < 0 || $value > self::MAX_STORAGE_GB || round($value, self::STORAGE_DECIMALS) !== $value) {
            throw new RecordException([__(':field: GB between 0 and :max, with at most :decimals decimals, or empty for what the plan comes with',
                ['field' => __('Space'), 'max' => self::MAX_STORAGE_GB, 'decimals' => self::STORAGE_DECIMALS])]);
        }

        return (int) round($value * 1024 * 1024 * 1024);
    }

    /**
     * SMS from an administrator as a whole number: how many more the account
     * may send, or a negative number to take some back. Never a total — the
     * counters are only ever counted forward, in the row itself
     * (App\Repositories\SmsRepository) — so 0 is nothing to do and refused
     * along with anything that isn't a whole number.
     */
    private function addSms(mixed $sms): int
    {
        $value = is_numeric($sms) && (float) $sms === floor((float) $sms) ? (int) $sms : 0;
        if ($value === 0 || abs($value) > SmsService::MAX_CREDITS) {
            throw new RecordException([__(':field: a whole number of SMS between :min and :max',
                ['field' => __('SMS'), 'min' => -SmsService::MAX_CREDITS, 'max' => SmsService::MAX_CREDITS])]);
        }

        return $value;
    }

    /**
     * Blocks of space from an administrator as a whole number: what the
     * account is charged for above its plan, 0 for its plan's space alone.
     */
    private function paidBlocks(mixed $blocks): int
    {
        $value = is_numeric($blocks) && (float) $blocks === floor((float) $blocks) ? (int) $blocks : -1;
        if ($value < 0 || $value > self::maxPaidBlocks()) {
            throw new RecordException([__(':field: a whole number of blocks between 0 and :max',
                ['field' => __('Charged space'), 'max' => self::maxPaidBlocks()])]);
        }

        return $value;
    }
}
