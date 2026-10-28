<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\AccountEventRepository;
use App\Repositories\AccountRepository;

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

    /** How long a note an administrator may keep about one account. */
    public const MAX_NOTES = 2000;

    /** The most space one account can be given, in GB: a guard against a typo, not a policy. 0 is allowed and means no room at all. */
    public const MAX_STORAGE_GB = 10000;

    /** Space is set in GB to this many decimals, so half a gigabyte or a quarter of one can be given. */
    public const STORAGE_DECIMALS = 2;

    public function __construct(private AccountRepository $accounts, private AccountEventRepository $events) {}

    /**
     * The most blocks of space one account can be charged for: as many as fit
     * under MAX_STORAGE_GB above the largest plan, so the allowance that
     * follows a sale stays inside that guard too.
     */
    public static function maxPaidBlocks(): int
    {
        return (int) floor((self::MAX_STORAGE_GB - max(StorageService::PLAN_GB)) / StorageService::BLOCK_GB);
    }

    public function all(): array
    {
        return array_map(function (object $a) {
            $plan = (string) $a->plan;
            // What it may use: its own allowance when it has one, else its plan's.
            $limit = $a->storage_limit !== null ? (int) $a->storage_limit : StorageService::planLimit($plan);
            // What it is charged for is the space sold to it, never the allowance it was given.
            $blocks = max(0, (int) $a->paid_blocks);
            $paid = StorageService::paidGb($plan, $blocks);

            return [
                'id' => (int) $a->id, 'name' => $a->name, 'email' => $a->email, 'plan' => $a->plan,
                'active' => (bool) $a->active, 'is_admin' => (bool) $a->is_admin, 'created_at' => $a->created_at,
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
                // Only administrators ever see this.
                'notes' => $a->notes,
                'last_active' => $a->last_active ? date('Y-m-d H:i', (int) $a->last_active) : null,
            ];
        }, $this->accounts->all());
    }

    /**
     * Change an account's plan, its file space, the space it is charged for,
     * the note kept about it and / or whether it may sign in; never one's own
     * access. A storage_limit of null (or '') gives the account its plan's
     * space back; 0 leaves it no room for new files, while everything it
     * already has stays readable. paid_blocks is what it pays for: raising it
     * raises the allowance to the space sold, unless it is already higher.
     */
    public function update(User $admin, int $id, array $input): array
    {
        $user = $this->accounts->find($id) ?? throw RecordException::notFound();
        // How it reads now, to log what this change makes of it.
        $before = ['plan' => (string) $user->plan, 'paid_blocks' => (int) $user->paid_blocks, 'storage_limit' => $user->storage_limit];
        $values = [];
        if (array_key_exists('plan', $input)) {
            if (! in_array($input['plan'], self::PLANS, true)) {
                throw new RecordException([__(':field: invalid value', ['field' => __('Plan')])]);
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
            $sold = (int) round((StorageService::planGb($plan) + $blocks * StorageService::BLOCK_GB) * 1024 * 1024 * 1024);
            $allowed = array_key_exists('storage_limit', $values) ? $values['storage_limit'] : $user->storage_limit;
            $values['storage_limit'] = max($allowed ?? StorageService::planLimit($plan), $sold);
        }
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
            $this->accounts->endSessions($user->id);
        }
        $this->record($admin, $user->refresh(), $input, $before);

        return collect($this->all())->firstWhere('id', $user->id);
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
