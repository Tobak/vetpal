<?php

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

/**
 * The impersonations table: the one-time tokens an admin uses to open an
 * account, and the record of each session (App\Services\ImpersonationService).
 */
class ImpersonationRepository
{
    /** Start a token for $adminId to open $targetId; returns its row id. Old spent/expired tokens of this admin are cleared. */
    public function mint(int $adminId, int $targetId, string $tokenHash, int $ttlSeconds): int
    {
        DB::table('impersonations')->where('admin_id', $adminId)->whereNull('started_at')->where('expires_at', '<', now())->delete();

        return (int) DB::table('impersonations')->insertGetId([
            'admin_id' => $adminId, 'target_id' => $targetId, 'token_hash' => $tokenHash,
            'expires_at' => now()->addSeconds($ttlSeconds), 'created_at' => now(),
        ]);
    }

    /** A token that is still good (exists, not spent, not expired); null otherwise. */
    public function findLiveToken(string $tokenHash): ?object
    {
        return DB::table('impersonations')->where('token_hash', $tokenHash)
            ->whereNull('started_at')->where('expires_at', '>=', now())->first();
    }

    /** Spend the token: the session begins. The hash is cleared so it can never be used again. */
    public function markStarted(int $id, ?string $ip): void
    {
        DB::table('impersonations')->where('id', $id)
            ->update(['token_hash' => null, 'started_at' => now(), 'ip' => $ip]);
    }

    /** The admin has returned to their own account. */
    public function markEnded(int $id): void
    {
        DB::table('impersonations')->where('id', $id)->whereNull('ended_at')->update(['ended_at' => now()]);
    }
}
