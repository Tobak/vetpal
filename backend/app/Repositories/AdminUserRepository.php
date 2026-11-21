<?php

namespace App\Repositories;

use App\Models\User;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Every login in VetPal, for the administration's Users page: the account
 * holders, the colleagues they invited and the administrators, one row each.
 *
 * The accounts list (AccountRepository) is one row per **clinic** and names a
 * clinic's colleagues on its row; this is the other reading — one row per
 * **person** — so that support can find whoever wrote in and open the app as
 * they see it. Reads across all accounts on purpose: only the administration
 * pages use it (App\Http\Middleware\EnsureAdmin).
 *
 * Read a page at a time, the panel loading the next as it is scrolled to.
 */
class AdminUserRepository
{
    /** How many logins one page may ask for, however much it asks for. */
    public const MAX_LIMIT = 100;

    /**
     * One page of logins, by name, and how many match in all.
     *
     * $filters: q (a word in the person's name or address, or in the name of
     * the practice they work in), offset + limit.
     *
     * @param  array<string, mixed>  $filters
     * @return array{data: array<int, object>, total: int}
     */
    public function page(array $filters): array
    {
        $limit = max(1, min(self::MAX_LIMIT, (int) ($filters['limit'] ?? 25)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        return [
            'data' => $this->selected($this->narrowed($filters))
                // A second key, so two namesakes never swap places between pages.
                ->orderBy('u.name')->orderBy('u.id')
                ->offset($offset)->limit($limit)
                ->get()->all(),
            'total' => $this->narrowed($filters)->count(),
        ];
    }

    /**
     * Every login, joined to the account it works in: its own row for a
     * holder or an administrator, the holder's for a colleague.
     */
    private function users(): Builder
    {
        return DB::table('users as u')
            ->leftJoin('users as h', 'h.id', '=', 'u.clinic_id');
    }

    /** @param  array<string, mixed>  $filters */
    private function narrowed(array $filters): Builder
    {
        $query = $this->users();
        $word = trim((string) ($filters['q'] ?? ''));
        if ($word !== '') {
            // The escape is the one RecordService::searchCriteria uses: a % or a _
            // typed into the box is a character, not a wildcard.
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $word).'%';
            $query->where(fn ($w) => $w
                ->where('u.name', 'like', $like)
                ->orWhere('u.email', 'like', $like)
                ->orWhere('u.clinic_name', 'like', $like)
                // A colleague is found by the practice they work in, too.
                ->orWhere('h.name', 'like', $like)
                ->orWhere('h.clinic_name', 'like', $like));
        }

        return $query;
    }

    private function selected(Builder $query): Builder
    {
        return $query
            ->select('u.id', 'u.name', 'u.email', 'u.active', 'u.is_admin', 'u.clinic_id', 'u.created_at')
            // The practice they work in: their own for a holder, the holder's for a colleague.
            ->selectRaw('case when u.clinic_id is null then '.User::nameSql('u').' else '.User::nameSql('h').' end as clinic')
            // Whether that practice may be used at all: a colleague of a deactivated clinic is shut out with it.
            ->selectRaw('coalesce(h.active, u.active) as clinic_active')
            ->selectSub(fn (BuilderContract $q) => $q->from('sessions')->selectRaw('MAX(last_activity)')
                ->whereColumn('sessions.user_id', 'u.id'), 'last_active');
    }
}
