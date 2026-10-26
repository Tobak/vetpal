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

    /**
     * One source's messages, newest first, with the account that sent them (app), and
     * how many there are in each status.
     *
     * @return array{data: array<int, object>, counts: array<string, int>}
     */
    public function list(string $source, ?string $status, int $limit = 200): array
    {
        $rows = DB::table('messages as m')->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.source', $source)->when($status !== null, fn ($q) => $q->where('m.status', $status))
            ->orderByDesc('m.created_at')->orderByDesc('m.id')->limit($limit)
            ->select('m.*', 'u.name as account_name', 'u.email as account_email', 'u.plan as account_plan')
            ->get()->all();
        $counts = DB::table('messages')->where('source', $source)->groupBy('status')
            ->selectRaw('status, COUNT(*) AS n')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();

        return ['data' => $rows, 'counts' => array_merge(array_fill_keys(self::STATUSES, 0), $counts)];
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
