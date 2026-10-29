<?php

namespace App\Repositories;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Every account with what an administrator needs to look after it: its plan,
 * whether it may sign in, the size of its clinic, the space its files take
 * (against the space it is allowed) and when it was last used. Reads across
 * all accounts on purpose: only the administration pages use it
 * (App\Http\Middleware\EnsureAdmin).
 */
class AccountRepository
{
    /** @return array<int, object> */
    public function all(): array
    {
        $count = fn (string $table) => fn ($q) => $q->from($table)->selectRaw('COUNT(*)')->whereColumn("$table.user_id", 'u.id');

        return DB::table('users as u')
            ->select('u.id', 'u.name', 'u.email', 'u.plan', 'u.storage_limit', 'u.paid_blocks', 'u.notes', 'u.active', 'u.is_admin', 'u.created_at',
                'u.sms_credits', 'u.sms_used')
            ->selectSub($count('owners'), 'owners')
            ->selectSub($count('patients'), 'patients')
            ->selectSub($count('appointments'), 'appointments')
            ->selectSub(fn ($q) => $q->from('attachments')->selectRaw('COALESCE(SUM(size), 0)')->whereColumn('attachments.user_id', 'u.id'), 'storage_bytes')
            ->selectSub(fn ($q) => $q->from('sessions')->selectRaw('MAX(last_activity)')->whereColumn('sessions.user_id', 'u.id'), 'last_active')
            ->selectSub(fn ($q) => $q->from('messages')->selectRaw('COUNT(*)')->whereColumn('messages.user_id', 'u.id')->where('messages.status', 'unread'), 'unread_messages')
            // Whether it has ever changed plan: a trial is only for the start of a subscription.
            ->selectSub(fn ($q) => $q->from('account_events')->selectRaw('COUNT(*)')
                ->whereColumn('account_events.user_id', 'u.id')->where('account_events.kind', 'plan'), 'plan_changes')
            ->orderByDesc('u.created_at')->orderByDesc('u.id')
            ->get()->all();
    }

    public function find(int $id): ?User
    {
        return User::find($id);
    }

    /** Plan, storage_limit, paid_blocks, notes, active and is_admin are not mass assignable (User::$fillable): set one by one, here only. */
    public function update(User $user, array $values): void
    {
        foreach (array_intersect_key($values, array_flip(['plan', 'storage_limit', 'paid_blocks', 'notes', 'active'])) as $key => $value) {
            $user->{$key} = $value;
        }
        $user->save();
    }

    /** Sign an account out everywhere (its sessions are stored in the database). */
    public function endSessions(int $userId): int
    {
        return DB::table('sessions')->where('user_id', $userId)->delete();
    }
}
