<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\AttachmentRepository;
use App\Support\Tenant;

/**
 * How much room a clinic's files take, and how much room it has.
 *
 * Every attachment row carries its own size, so what a clinic uses is
 * SUM(size) over its rows — there is no counter to keep in step. What it is
 * allowed is the account's storage_limit when an administrator has given it
 * one, else what its plan comes with (PLAN_GB).
 *
 * A clinic that has filled its space can still read, view and download
 * everything it has: only new uploads are refused (413). Nothing is ever
 * deleted to make room. An allowance of 0 is the same thing from the start:
 * the clinic keeps its files and can add none.
 */
class StorageService
{
    /** The space a plan comes with, in GB; an administrator can give one account more. */
    public const PLAN_GB = ['trial' => 2, 'basic' => 5, 'clinic' => 50, 'pro' => 150];

    /** Tell the clinic its space is running out from this share of its allowance on. */
    public const WARN_AT = 0.8;

    /** Extra space is added in blocks of this many GB, at this price a month (nothing is charged yet). */
    public const BLOCK_GB = 50;

    public const BLOCK_PRICE_EUR = 4;

    /** What each plan costs a month, without VAT — the prices in plans.txt, so a clinic can see its total. */
    public const PLAN_PRICE_EUR = ['trial' => 0, 'basic' => 15, 'clinic' => 29, 'pro' => 49];

    /** How many blocks a clinic may add to its plan by itself; an administrator is not held to this. */
    public const SELF_SERVE_BLOCKS = 20;

    /** Space is set in GB to this many decimals. */
    public const DECIMALS = 2;

    /** Bytes in a gigabyte, for the few places that have to read a size as room (App\Services\PlanService). */
    public const GB = 1024 * 1024 * 1024;

    public function __construct(private AttachmentRepository $attachments) {}

    /** Bytes the current clinic's files take. */
    public function used(): int
    {
        return $this->attachments->usedBytes();
    }

    /** Bytes an account may use: its own allowance, else its plan's. */
    public function limit(User $user): int
    {
        return $user->storage_limit !== null ? (int) $user->storage_limit : self::planLimit((string) $user->plan);
    }

    /** What a plan comes with, in GB (Basic's, for a plan we don't know). */
    public static function planGb(string $plan): float
    {
        return (float) (self::PLAN_GB[$plan] ?? self::PLAN_GB['basic']);
    }

    /** What a plan comes with, in bytes. */
    public static function planLimit(string $plan): int
    {
        return (int) (self::planGb($plan) * self::GB);
    }

    /** What a plan costs a month in euro, without VAT; 0 for a plan we don't price. */
    public static function planPrice(string $plan): int
    {
        return self::PLAN_PRICE_EUR[$plan] ?? 0;
    }

    /**
     * How many blocks a clinic is buying by choosing $gb of space: whole
     * blocks above what its plan comes with. Only the clinic's own choice
     * goes through here — an allowance an administrator sets is not a sale.
     */
    public static function blocksFor(string $plan, float $gb): int
    {
        $extra = max(0.0, $gb - self::planGb($plan));

        return (int) ceil($extra / self::BLOCK_GB);
    }

    /** What an account pays a month, without VAT: its plan and the blocks it has bought. */
    public static function monthlyRate(string $plan, int $paidBlocks): int
    {
        return self::planPrice($plan) + max(0, $paidBlocks) * self::BLOCK_PRICE_EUR;
    }

    /**
     * The space that rate buys, in GB: what the plan comes with, plus the
     * blocks bought. An account may be allowed more than this — an
     * administrator can raise its space without charging for it — so this is
     * what is paid for, not what it may use.
     *
     * @return array{plan: float, bought: float}
     */
    public static function paidGb(string $plan, int $paidBlocks): array
    {
        return [
            'plan' => self::planGb($plan),
            'bought' => (float) (max(0, $paidBlocks) * self::BLOCK_GB),
        ];
    }

    /**
     * The space a plan and the blocks bought on top of it pay for, in bytes:
     * what an allowance has to cover, since nobody pays for room they don't
     * have. An administrator may allow more than this (a gift) and never less
     * — App\Services\AccountService raises the allowance to it when it sells
     * blocks, and App\Services\PlanService works it out again on a plan
     * change, keeping whatever was given above it.
     */
    public static function soldLimit(string $plan, int $paidBlocks): int
    {
        return (int) round((self::planGb($plan) + max(0, $paidBlocks) * self::BLOCK_GB) * self::GB);
    }

    /**
     * What the current clinic uses and is allowed, for the dashboard: `warn`
     * from WARN_AT on, `full` when no more can be uploaded.
     *
     * @return array{used: int, limit: int, percent: int, warn: bool, full: bool}
     */
    public function summary(User $user): array
    {
        $used = $this->used();
        $limit = $this->limit($user);

        return [
            'used' => $used,
            'limit' => $limit,
            'percent' => $limit > 0 ? min(100, (int) floor($used / $limit * 100)) : 100,
            'warn' => $used >= $limit * self::WARN_AT,
            'full' => $used >= $limit,
        ];
    }

    /**
     * Refuse a file that wouldn't fit, before anything is written. Only
     * uploads are held to the limit; reading what is already there is not.
     *
     * @throws RecordException 413 when the clinic has no room for it
     */
    public function checkRoomFor(int $bytes): void
    {
        $user = User::find(Tenant::id());
        if ($user === null) {
            return; // no account to hold to an allowance
        }
        $used = $this->used();
        $limit = $this->limit($user);
        if ($used + $bytes <= $limit) {
            return;
        }

        throw new RecordException([__('No room left for more files: this clinic uses :used of :limit. Delete files you no longer need.',
            ['used' => self::human($used), 'limit' => self::human($limit)])], 413);
    }

    /**
     * What a clinic may set its own space to: never below what it is already
     * charged for — space is not given back here, an administrator reduces it
     * — and never more than SELF_SERVE_BLOCKS blocks above its plan.
     *
     * An administrator may charge it for more blocks than it could add itself
     * (App\Services\AccountService), and then both ends are what it pays for:
     * a clinic must never be able to undercut its own rate from here.
     *
     * @return array{min: float, max: float} GB
     */
    public static function selfServeRange(string $plan, int $paidBlocks = 0): array
    {
        $planGb = self::planGb($plan);
        $blocks = max(0, $paidBlocks);

        return [
            'min' => $planGb + $blocks * self::BLOCK_GB,
            'max' => $planGb + max(self::SELF_SERVE_BLOCKS, $blocks) * self::BLOCK_GB,
        ];
    }

    /**
     * What the clinic uses, what it may use, and the room it can add itself —
     * for its own settings page. `blocks` is how many blocks it has added
     * beyond its plan, which is what it would be charged for.
     *
     * @return array{used: int, limit: int, percent: int, warn: bool, full: bool, plan_gb: float, min_gb: float, max_gb: float, block_gb: int, block_price_eur: int, plan_price_eur: int, blocks: int}
     *
     * `blocks` is what the clinic has bought, not what its allowance works out
     * at: an administrator may have given it more room for nothing.
     */
    public function settings(User $user): array
    {
        $blocks = max(0, (int) $user->paid_blocks);
        $range = self::selfServeRange((string) $user->plan, $blocks);
        $limit = $this->limit($user);

        return $this->summary($user) + [
            'plan_gb' => self::planGb((string) $user->plan),
            'min_gb' => $range['min'],
            'max_gb' => $range['max'],
            'block_gb' => self::BLOCK_GB,
            'block_price_eur' => self::BLOCK_PRICE_EUR,
            'plan_price_eur' => self::planPrice((string) $user->plan),
            'blocks' => $blocks,
        ];
    }

    /**
     * The space a clinic asked itself for, in GB, as whole bytes.
     *
     * @throws RecordException 422 below what it already has, above what it may add itself, or too many decimals
     */
    public function selfServeBytes(mixed $gb, string $plan, int $paidBlocks = 0): int
    {
        $range = self::selfServeRange($plan, $paidBlocks);
        $value = is_numeric($gb) ? (float) $gb : -1.0;
        if ($value < $range['min'] || $value > $range['max'] || round($value, self::DECIMALS) !== $value) {
            throw new RecordException([__(':field: GB between :min and :max, with at most :decimals decimals',
                ['field' => __('Space'), 'min' => $range['min'], 'max' => $range['max'], 'decimals' => self::DECIMALS])]);
        }

        return (int) round($value * 1024 * 1024 * 1024);
    }

    /** Bytes as a short size for a message or a table ("1.4 GB"). */
    public static function human(int $bytes): string
    {
        foreach ([self::GB => 'GB', 1024 * 1024 => 'MB', 1024 => 'KB'] as $unit => $name) {
            if ($bytes >= $unit) {
                return rtrim(rtrim(number_format($bytes / $unit, 1, '.', ''), '0'), '.').' '.$name;
            }
        }

        return $bytes.' B';
    }
}
