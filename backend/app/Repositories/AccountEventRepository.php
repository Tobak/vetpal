<?php

namespace App\Repositories;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The log of what was done to an account: its plan, the space it is charged
 * for, the room it is allowed. Append-only — nothing here is ever updated or
 * deleted — and read by the administration pages alone
 * (App\Http\Middleware\EnsureAdmin), so it reads across accounts on purpose.
 */
class AccountEventRepository
{
    /** One thing that changed, as it read before and after, and the rate it left behind. */
    public function add(int $userId, ?User $by, string $kind, ?string $from, ?string $to, int $rate): void
    {
        DB::table('account_events')->insert([
            'user_id' => $userId,
            'by_user_id' => $by?->id,
            'by_name' => mb_substr((string) ($by->name ?? ''), 0, 100),
            'kind' => $kind,
            'from' => $from,
            'to' => $to,
            'monthly_rate_eur' => $rate,
            'created_at' => now(),
        ]);
    }

    /**
     * Whether this account has ever changed plan. A trial is only for the
     * start of a subscription, so this is what says the start is over
     * (App\Services\AccountService).
     */
    public function hasChangedPlan(int $userId): bool
    {
        return DB::table('account_events')->where('user_id', $userId)->where('kind', 'plan')->exists();
    }

    /**
     * One account's log, newest first.
     *
     * @return array<int, object>
     */
    public function forUser(int $userId): array
    {
        return DB::table('account_events')
            ->select('id', 'by_user_id', 'by_name', 'kind', 'from', 'to', 'monthly_rate_eur', 'created_at')
            ->where('user_id', $userId)
            ->orderByDesc('id')
            ->get()->all();
    }
}
