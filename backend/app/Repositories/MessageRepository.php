<?php

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

/**
 * Messages sent to whoever runs VetPal: from inside the app and from the
 * landing page's contact form. Not a clinic's data, so not per user
 * (App\Support\Tenant): an account sees only its own through ownedBy().
 */
class MessageRepository
{
    public const STATUSES = ['unread', 'read', 'answered'];

    public function insert(array $row): int
    {
        return (int) DB::table('messages')->insertGetId($row + ['created_at' => now(), 'updated_at' => now()]);
    }

    /** How many messages one page may ask for, however much it asks for. */
    public const MAX_LIMIT = 100;

    /**
     * A page of messages, newest first, with the account that sent them (app),
     * and how many of them there are in each status.
     *
     * $source null is both of them — the panel reads the app's and the landing
     * page's in one list and filters by hand. The counts are of everything the
     * search and the source leave, so the status chips say how many are behind
     * each of them; `total` is what is actually being paged through.
     *
     * @return array{data: array<int, object>, counts: array<string, int>, total: int}
     */
    public function list(?string $source, ?string $status, ?string $q = null, int $offset = 0, int $limit = 50): array
    {
        $narrow = function ($query) use ($source, $q) {
            if ($source !== null) {
                $query->where('m.source', $source);
            }
            if ($q !== null && trim($q) !== '') {
                // A % or a _ typed into the box is a character, not a wildcard —
                // the escape App\Services\RecordService::searchCriteria uses.
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], trim($q)).'%';
                $query->where(fn ($w) => $w->where('m.message', 'like', $like)
                    ->orWhere('m.name', 'like', $like)->orWhere('m.email', 'like', $like)
                    ->orWhere('m.phone', 'like', $like)->orWhere('m.reply', 'like', $like));
            }

            return $query;
        };
        $rows = $narrow(DB::table('messages as m')->leftJoin('users as u', 'u.id', '=', 'm.user_id'))
            ->when($status !== null, fn ($query) => $query->where('m.status', $status))
            ->orderByDesc('m.created_at')->orderByDesc('m.id')
            ->offset(max(0, $offset))->limit(max(1, min(self::MAX_LIMIT, $limit)))
            ->select('m.*', 'u.name as account_name', 'u.email as account_email', 'u.plan as account_plan')
            ->get()->all();
        $counts = $narrow(DB::table('messages as m'))->groupBy('m.status')
            ->selectRaw('m.status AS status, COUNT(*) AS n')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
        $counts = array_merge(array_fill_keys(self::STATUSES, 0), $counts);

        return ['data' => $rows, 'counts' => $counts,
            'total' => $status !== null ? ($counts[$status] ?? 0) : array_sum($counts)];
    }

    /** Unread messages per source: ['app' => 3, 'landing' => 1]. */
    public function unreadBySource(): array
    {
        return DB::table('messages')->where('status', 'unread')->groupBy('source')
            ->selectRaw('source, COUNT(*) AS n')->pluck('n', 'source')->map(fn ($n) => (int) $n)->all() + ['app' => 0, 'landing' => 0];
    }

    public function find(int $id): ?object
    {
        return DB::table('messages')->where('id', $id)->first();
    }

    public function update(int $id, array $values): void
    {
        DB::table('messages')->where('id', $id)->update($values + ['updated_at' => now()]);
    }

    /**
     * An account's own messages from the app, newest first, with the answers.
     *
     * @return array<int, object>
     */
    public function ownedBy(int $userId): array
    {
        return DB::table('messages')->where('source', 'app')->where('user_id', $userId)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(100)
            ->get(['id', 'category', 'name', 'phone', 'message', 'status', 'reply', 'replied_at', 'created_at'])->all();
    }
}
