<?php

namespace App\Repositories;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The phone-as-scanner pairings and the codes waiting in them [455]
 * (App\Services\ScanRelayService). Tables about a signed-in **session**, not a
 * clinic's records, so nothing here goes through App\Support\Tenant: the
 * desktop's reads are narrowed by the person **and** the session, the phone's
 * by the hash of its token alone — it is signed in to nothing.
 */
class ScanRelayRepository
{
    /** A new pairing for this session; the session's earlier ones and every run-out one go first. */
    public function open(int $userId, string $sessionId, string $tokenHash, string $expiresAt, string $at): int
    {
        DB::table('scan_pairings')->where('expires_at', '<=', $at)->delete();
        DB::table('scan_pairings')->where('user_id', $userId)->where('session_id', $sessionId)->delete();

        return (int) DB::table('scan_pairings')->insertGetId([
            'user_id' => $userId,
            'session_id' => $sessionId,
            'token' => $tokenHash,
            'expires_at' => $expiresAt,
            'created_at' => $at,
        ]);
    }

    /** This session's own pairing of that id, still running, or null. */
    public function mine(int $id, int $userId, string $sessionId, string $at): ?object
    {
        return DB::table('scan_pairings')->where('id', $id)->where('user_id', $userId)
            ->where('session_id', $sessionId)->where('expires_at', '>', $at)
            ->select('id', 'device', 'expires_at')->first();
    }

    /** The pairing a phone's token names, still running, with the session it serves. */
    public function byToken(string $tokenHash, string $at): ?object
    {
        return DB::table('scan_pairings')->where('token', $tokenHash)->where('expires_at', '>', $at)
            ->select('id', 'user_id', 'session_id', 'device', 'expires_at')->first();
    }

    /** The person a pairing was opened by, to ask whether their session could still be listening. */
    public function person(int $userId): ?User
    {
        return User::find($userId);
    }

    /**
     * Hand the pairing to the first phone that asks — one conditional statement,
     * so of two phones opening the code together exactly one is it.
     */
    public function claim(int $id, string $deviceHash): bool
    {
        return DB::table('scan_pairings')->where('id', $id)->whereNull('device')
            ->update(['device' => $deviceHash]) === 1;
    }

    public function waiting(int $pairingId): int
    {
        return DB::table('scan_codes')->where('pairing_id', $pairingId)->count();
    }

    public function push(int $pairingId, string $code, string $at): void
    {
        DB::table('scan_codes')->insert(['pairing_id' => $pairingId, 'code' => $code, 'created_at' => $at]);
    }

    /**
     * The codes waiting, oldest first, taken: what is read is deleted up to the
     * last id read, so a code scanned between the two statements waits for the
     * next poll instead of being lost.
     *
     * @return list<string>
     */
    public function take(int $pairingId): array
    {
        $rows = DB::table('scan_codes')->where('pairing_id', $pairingId)->orderBy('id')
            ->select('id', 'code')->get();
        if ($rows->isEmpty()) {
            return [];
        }
        DB::table('scan_codes')->where('pairing_id', $pairingId)->where('id', '<=', $rows->last()->id)->delete();

        return array_values($rows->pluck('code')->map(fn ($c) => (string) $c)->all());
    }

    public function close(int $id, int $userId, string $sessionId): void
    {
        DB::table('scan_pairings')->where('id', $id)->where('user_id', $userId)
            ->where('session_id', $sessionId)->delete();
    }

    /** Signing out ends what that session had lent out. */
    public function closeSession(int $userId, string $sessionId): void
    {
        DB::table('scan_pairings')->where('user_id', $userId)->where('session_id', $sessionId)->delete();
    }
}
