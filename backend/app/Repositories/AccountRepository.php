<?php

namespace App\Repositories;

use App\Models\User;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Query\Builder;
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
 *
 * It is read a **page at a time** (page()), and that is the point of the
 * class rather than a nicety: each row carries eight correlated subqueries —
 * three record counts, the space, the last session, the unread messages, the
 * plan changes and the colleagues — so reading every account to draw twenty
 * of them is eight queries' work per account nobody looks at. The same select
 * answers for one account (one()), so the list and the account's own page can
 * never disagree about what a row says.
 */
class AccountRepository
{
    /** How many accounts one page may ask for, however much it asks for. */
    public const MAX_LIMIT = 100;

    /**
     * How a page may be sorted: what the panel sends, and the column it means.
     * A whitelist, because this is the one identifier here that comes from a
     * request — the five on the row itself are qualified, the six below them
     * are the aliases of the subqueries in selected().
     */
    public const SORTS = [
        'name' => 'u.name', 'email' => 'u.email', 'plan' => 'u.plan',
        'created_at' => 'u.created_at', 'paid_blocks' => 'u.paid_blocks',
        'last_active' => 'last_active', 'storage_bytes' => 'storage_bytes',
        'owners' => 'owners', 'patients' => 'patients', 'appointments' => 'appointments',
        'unread_messages' => 'unread_messages',
    ];

    /**
     * One page of accounts, and how many there are in all.
     *
     * $filters: q (a word in the name or the email — the colleagues' too, since
     * they are logins of the clinic), plan, status (active | inactive | ending |
     * ended), sort + dir, offset + limit.
     *
     * @param  array<string, mixed>  $filters
     * @return array{data: array<int, object>, total: int}
     */
    public function page(array $filters): array
    {
        $sort = self::SORTS[is_string($filters['sort'] ?? null) ? $filters['sort'] : ''] ?? 'u.created_at';
        $dir = ($filters['dir'] ?? null) === 'asc' ? 'asc' : 'desc';
        $limit = max(1, min(self::MAX_LIMIT, (int) ($filters['limit'] ?? 25)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        return [
            'data' => $this->selected($this->narrowed($filters))
                // A second key, so two accounts that tie never swap places between pages.
                ->orderBy($sort, $dir)->orderByDesc('u.id')
                ->offset($offset)->limit($limit)
                ->get()->all(),
            // Counted without the subqueries: it is one number, not a page of rows.
            'total' => $this->narrowed($filters)->count(),
        ];
    }

    /** One account, as its row in the list reads — the owner of a clinic, never a colleague. */
    public function one(int $id): ?object
    {
        return $this->selected($this->clinics()->where('u.id', $id))->first();
    }

    /**
     * The colleagues of each clinic, by clinic id — read in one query beside
     * a page of accounts, rather than a name-joining subquery per row. The
     * ids are the page's, so a page of twenty never reads every login in
     * VetPal; none of them matches nothing, which is what an empty page wants.
     *
     * @param  array<int, int>  $clinicIds
     * @return array<int, array<int, object>>
     */
    public function peopleByClinic(array $clinicIds): array
    {
        $rows = DB::table('users')->whereNotNull('clinic_id')
            ->whereIn('clinic_id', $clinicIds)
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

    /** The accounts that are clinics: one row per clinic, never a colleague's login. */
    private function clinics(): Builder
    {
        return DB::table('users as u')->whereNull('u.clinic_id');
    }

    /**
     * The clinics a page asks for: the search and the filters, and nothing
     * else — so the same narrowing counts the total and reads the rows.
     *
     * @param  array<string, mixed>  $filters
     */
    private function narrowed(array $filters): Builder
    {
        $query = $this->clinics();
        $word = trim((string) ($filters['q'] ?? ''));
        if ($word !== '') {
            // The escape is the one RecordService::searchCriteria uses: a % or a _
            // typed into the box is a character, not a wildcard.
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $word).'%';
            $query->where(fn ($w) => $w
                ->where('u.name', 'like', $like)
                ->orWhere('u.email', 'like', $like)
                // A colleague's address signs into this clinic, so it finds it.
                ->orWhereExists(fn ($e) => $e->from('users as c')->whereColumn('c.clinic_id', 'u.id')
                    ->where(fn ($n) => $n->where('c.name', 'like', $like)->orWhere('c.email', 'like', $like))));
        }
        if (is_string($filters['plan'] ?? null) && $filters['plan'] !== '') {
            $query->where('u.plan', $filters['plan']);
        }
        // `ending` is a subscription with a day on it that has not come yet;
        // `ended` is one whose day has passed — the question the lock asks
        // (App\Services\SubscriptionService::ended).
        match ($filters['status'] ?? null) {
            'active' => $query->where('u.active', true),
            'inactive' => $query->where('u.active', false),
            'ending' => $query->whereNotNull('u.ends_at')->where('u.ends_at', '>', now()),
            'ended' => $query->whereNotNull('u.ends_at')->where('u.ends_at', '<=', now()),
            default => null,
        };

        return $query;
    }

    /** What a row says about an account: the columns, and the counts that hang off u.id. */
    private function selected(Builder $query): Builder
    {
        $count = fn (string $table) => fn (BuilderContract $q) => $q->from($table)->selectRaw('COUNT(*)')->whereColumn("$table.user_id", 'u.id');
        // The clinic's own sessions and its people's, so "last used" means the clinic.
        $ofClinic = fn (BuilderContract $q) => $q->select('p.id')->from('users as p')->whereColumn('p.clinic_id', 'u.id');

        return $query
            ->select('u.id', 'u.name', 'u.email', 'u.plan', 'u.ends_at', 'u.storage_limit', 'u.paid_blocks', 'u.notes', 'u.active', 'u.is_admin', 'u.created_at',
                'u.sms_credits', 'u.sms_used')
            ->selectSub($count('owners'), 'owners')
            ->selectSub($count('patients'), 'patients')
            ->selectSub($count('appointments'), 'appointments')
            ->selectSub(fn (BuilderContract $q) => $q->from('attachments')->selectRaw('COALESCE(SUM(size), 0)')->whereColumn('attachments.user_id', 'u.id'), 'storage_bytes')
            ->selectSub(fn (BuilderContract $q) => $q->from('sessions')->selectRaw('MAX(last_activity)')
                ->where(fn ($w) => $w->whereColumn('sessions.user_id', 'u.id')->orWhereIn('sessions.user_id', $ofClinic)), 'last_active')
            ->selectSub(fn (BuilderContract $q) => $q->from('messages')->selectRaw('COUNT(*)')->whereColumn('messages.user_id', 'u.id')->where('messages.status', 'unread'), 'unread_messages')
            // Whether it has ever changed plan: a trial is only for the start of a subscription.
            ->selectSub(fn (BuilderContract $q) => $q->from('account_events')->selectRaw('COUNT(*)')
                ->whereColumn('account_events.user_id', 'u.id')->where('account_events.kind', 'plan'), 'plan_changes')
            // The colleagues working in this clinic, for the administrator to see who is in it.
            ->selectSub(fn (BuilderContract $q) => $q->from('users as p')->selectRaw('COUNT(*)')->whereColumn('p.clinic_id', 'u.id'), 'people');
    }
}
