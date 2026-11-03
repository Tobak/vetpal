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
 *
 * One row per clinic, not per login. The colleagues a clinic has invited
 * (users.clinic_id) are logins of that same clinic, holding no records,
 * plan, space or SMS of their own — a row each would be a table of empty
 * accounts — so they are left out and named on their clinic's row instead.
 * Every count here hangs on u.id, which only means what it says because of
 * that: drop the filter and the table fills with zeroes.
 */
class AccountRepository
{
    /** @return array<int, object> */
    public function all(): array
    {
        $count = fn (string $table) => fn ($q) => $q->from($table)->selectRaw('COUNT(*)')->whereColumn("$table.user_id", 'u.id');
        // The clinic's own sessions and its people's, so "last used" means the clinic.
        $ofClinic = fn ($q) => $q->select('p.id')->from('users as p')->whereColumn('p.clinic_id', 'u.id');

        return DB::table('users as u')
            ->whereNull('u.clinic_id')
            ->select('u.id', 'u.name', 'u.email', 'u.plan', 'u.ends_at', 'u.storage_limit', 'u.paid_blocks', 'u.notes', 'u.active', 'u.is_admin', 'u.created_at',
                'u.sms_credits', 'u.sms_used')
            ->selectSub($count('owners'), 'owners')
            ->selectSub($count('patients'), 'patients')
            ->selectSub($count('appointments'), 'appointments')
            ->selectSub(fn ($q) => $q->from('attachments')->selectRaw('COALESCE(SUM(size), 0)')->whereColumn('attachments.user_id', 'u.id'), 'storage_bytes')
            ->selectSub(fn ($q) => $q->from('sessions')->selectRaw('MAX(last_activity)')
                ->where(fn ($w) => $w->whereColumn('sessions.user_id', 'u.id')->orWhereIn('sessions.user_id', $ofClinic)), 'last_active')
            ->selectSub(fn ($q) => $q->from('messages')->selectRaw('COUNT(*)')->whereColumn('messages.user_id', 'u.id')->where('messages.status', 'unread'), 'unread_messages')
            // Whether it has ever changed plan: a trial is only for the start of a subscription.
            ->selectSub(fn ($q) => $q->from('account_events')->selectRaw('COUNT(*)')
                ->whereColumn('account_events.user_id', 'u.id')->where('account_events.kind', 'plan'), 'plan_changes')
            // The colleagues working in this clinic, for the administrator to see who is in it.
            ->selectSub(fn ($q) => $q->from('users as p')->selectRaw('COUNT(*)')->whereColumn('p.clinic_id', 'u.id'), 'people')
            ->orderByDesc('u.created_at')->orderByDesc('u.id')
            ->get()->all();
    }

    /**
     * The colleagues of each clinic, by clinic id — read in one query beside
     * all(), rather than a name-joining subquery per row.
     *
     * @return array<int, array<int, object>>
     */
    public function peopleByClinic(): array
    {
        $rows = DB::table('users')->whereNotNull('clinic_id')
            ->orderBy('name')->orderBy('id')
            ->get(['id', 'clinic_id', 'name', 'email', 'created_at']);
        $byClinic = [];
        foreach ($rows as $row) {
            $byClinic[(int) $row->clinic_id][] = $row;
        }

        return $byClinic;
    }

    public function find(int $id): ?User
    {
        return User::find($id);
    }

    /** Plan, ends_at, storage_limit, paid_blocks, notes, active and is_admin are not mass assignable (User::$fillable): set one by one, here only. */
    public function update(User $user, array $values): void
    {
        foreach (array_intersect_key($values, array_flip(['plan', 'ends_at', 'storage_limit', 'paid_blocks', 'notes', 'active'])) as $key => $value) {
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
