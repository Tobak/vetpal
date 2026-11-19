<?php

namespace App\Repositories;

use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * The clinic's activity log [342] (`activity_log`): one row per act, read a
 * day at a time, polled forwards by id, and counted for the unseen figure.
 *
 * Every query goes through App\Support\Tenant — the clinic is the Tenant's
 * column and nothing here takes one from a request — except where a person's
 * own seen mark is moved, which is their `users` row and is narrowed to it.
 */
class ActivityRepository
{
    private const COLUMNS = ['id', 'person_id', 'person_name', 'support', 'action',
        'subject_table', 'subject_id', 'subject_name', 'detail', 'created_at'];

    /** @param  array<string, mixed>  $row */
    public function add(array $row): int
    {
        return (int) DB::table('activity_log')->insertGetId(Tenant::row('activity_log', $row));
    }

    /**
     * A stretch of the clinic's day, newest first, at most `$limit` rows —
     * and, with `$before`, only what is older than that id: the next page as
     * the panel is scrolled down [344].
     *
     * @return array<int, object>
     */
    public function between(string $from, string $to, int $limit, ?int $before = null): array
    {
        return Tenant::table('activity_log')
            ->whereBetween('created_at', [$from, $to])
            ->when($before !== null, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit($limit)
            ->get(self::COLUMNS)->all();
    }

    /**
     * What has been written since `$after` (the panel's live poll), oldest
     * first so a browser can lay it on top in order.
     *
     * @return array<int, object>
     */
    public function after(int $after, int $limit): array
    {
        return Tenant::table('activity_log')
            ->where('id', '>', $after)
            ->orderBy('id')->limit($limit)
            ->get(self::COLUMNS)->all();
    }

    /** How many acts by **other** people are newer than `$seen` — one indexed COUNT. */
    public function unseenFor(int $personId, ?int $seen): int
    {
        return Tenant::table('activity_log')
            ->where('id', '>', $seen ?? 0)
            ->where(fn ($q) => $q->whereNull('person_id')->orWhere('person_id', '<>', $personId))
            ->count();
    }

    public function newestId(): ?int
    {
        $id = Tenant::table('activity_log')->max('id');

        return $id === null ? null : (int) $id;
    }

    /** Where this person has got to — never backwards, as the chat's mark. */
    public function markSeen(int $personId, int $id): void
    {
        DB::table('users')->where('id', $personId)
            ->where(fn ($q) => $q->whereNull('activity_seen_id')->orWhere('activity_seen_id', '<', $id))
            ->update(['activity_seen_id' => $id]);
    }

    /** Everything older than `$before`: what the log promises not to keep. */
    public function purgeBefore(string $before): int
    {
        return Tenant::table('activity_log')->where('created_at', '<', $before)->delete();
    }
}
