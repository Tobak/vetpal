<?php

namespace App\Repositories;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The forum's rows [334]: posts in a board, the replies under a post, and the
 * votes an idea has.
 *
 * **Nothing here goes through App\Support\Tenant**, which is the one thing
 * that sets this class apart from every repository of a clinic's records: the
 * forum is read by every account of the site, so its tables have no `user_id`
 * and there is no clinic to narrow to. It is the second place in the app
 * where SQL crosses clinics (App\Repositories\PortalRepository is the first),
 * and it stays safe the opposite way round — not by narrowing both halves of
 * a key, but by **touching nothing of a clinic's at all**: no join, no
 * subquery and no column in here reaches a table a practice keeps its records
 * in, `users` included. Who wrote a row is two strings copied onto it.
 *
 * A board is a slug the service has already found in its own list
 * (App\Services\ForumService::BOARDS), and it is still bound like any value.
 *
 * The three counters a post carries — its replies, its votes, when it was
 * last touched — are what the lists are sorted by, so each is moved **in the
 * same transaction** as the row it counts and only when that row really
 * came or went: a vote that was already there (INSERT IGNORE inserting
 * nothing) moves no figure, which is what makes a double press one vote.
 */
class ForumRepository
{
    /** What a list and a page draw of a post; `voted` is added per reader. */
    private const POST = ['p.id', 'p.board', 'p.lang', 'p.author_id', 'p.author_name', 'p.clinic_name', 'p.staff',
        'p.title', 'p.body', 'p.replies_count', 'p.votes_count', 'p.last_activity_at', 'p.created_at'];

    /**
     * How many posts each board holds **in one language** and when it was
     * last written in, by board [335]. A board nobody has written in, in that
     * language, is simply not in the answer.
     *
     * @return array<string, object>
     */
    public function boards(string $lang): array
    {
        return DB::table('forum_posts')
            ->selectRaw('board, count(*) as posts, max(last_activity_at) as last_activity_at')
            ->where('lang', $lang)
            ->groupBy('board')
            ->get()->keyBy('board')->all();
    }

    public function count(string $board, string $lang): int
    {
        return DB::table('forum_posts')->where('lang', $lang)->where('board', $board)->count();
    }

    /**
     * One page of a board, in one language [335]: by its votes where it is the list of ideas, by
     * what was last touched everywhere else — and by the newest within a tie
     * either way, so two ideas with a vote each do not swap places between
     * two reads.
     *
     * @return array<int, object>
     */
    public function posts(string $board, string $lang, bool $byVotes, int $personId, int $limit, int $offset): array
    {
        return $this->read($personId)
            ->where('p.lang', $lang)
            ->where('p.board', $board)
            ->orderByDesc($byVotes ? 'p.votes_count' : 'p.last_activity_at')
            ->orderByDesc('p.id')
            ->limit($limit)->offset($offset)
            ->get()->all();
    }

    public function find(int $id, int $personId): ?object
    {
        return $this->read($personId)->where('p.id', $id)->first();
    }

    /**
     * A post's replies, oldest first — the order they were said in, which is
     * the order an answer is read in.
     *
     * @return array<int, object>
     */
    public function replies(int $postId, int $limit): array
    {
        return DB::table('forum_replies')
            ->where('post_id', $postId)
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'post_id', 'author_id', 'author_name', 'clinic_name', 'staff', 'body', 'created_at'])
            ->all();
    }

    /**
     * Whether one of VetPal's own people has already written a post of this
     * title in this board and language — what lets the welcome seeder [338]
     * be run again without writing it twice.
     */
    public function hasStaffPost(string $board, string $lang, string $title): bool
    {
        return DB::table('forum_posts')
            ->where('board', $board)->where('lang', $lang)->where('title', $title)->where('staff', true)
            ->exists();
    }

    /**
     * Whether this person has written anything in the forum, a post or a
     * reply, in any board or language: the quick start's last step
     * (App\Services\QuickStartService). By the account's own id, which never
     * leaves the server.
     */
    public function hasWritten(int $personId): bool
    {
        return DB::table('forum_posts')->where('author_id', $personId)->exists()
            || DB::table('forum_replies')->where('author_id', $personId)->exists();
    }

    public function findReply(int $id): ?object
    {
        return DB::table('forum_replies')->where('id', $id)->first(['id', 'post_id', 'author_id']);
    }

    /**
     * @param  array{id: int|null, name: string, clinic: string, staff: bool}  $by
     */
    public function addPost(string $board, string $lang, array $by, string $title, string $body, string $at): int
    {
        return (int) DB::table('forum_posts')->insertGetId([
            'board' => $board, 'lang' => $lang,
            'author_id' => $by['id'], 'author_name' => $by['name'], 'clinic_name' => $by['clinic'], 'staff' => $by['staff'],
            'title' => $title, 'body' => $body,
            'last_activity_at' => $at, 'created_at' => $at,
        ]);
    }

    /**
     * A reply, and the post it is under lifted with it: one more reply, and
     * touched just now — which is what carries the post to the head of its
     * board.
     *
     * @param  array{id: int|null, name: string, clinic: string, staff: bool}  $by
     */
    public function addReply(int $postId, array $by, string $body, string $at): int
    {
        return DB::transaction(function () use ($postId, $by, $body, $at) {
            $id = (int) DB::table('forum_replies')->insertGetId([
                'post_id' => $postId,
                'author_id' => $by['id'], 'author_name' => $by['name'], 'clinic_name' => $by['clinic'], 'staff' => $by['staff'],
                'body' => $body, 'created_at' => $at,
            ]);
            DB::table('forum_posts')->where('id', $postId)
                ->update(['replies_count' => DB::raw('replies_count + 1'), 'last_activity_at' => $at]);

            return $id;
        });
    }

    /**
     * Delete a post — its author's, or anybody's where `$authorId` is null,
     * which is an administrator. One conditional statement, so «is it theirs»
     * is asked by the same query that deletes and never by a read before it.
     * The replies and the votes go with it (the foreign keys cascade).
     */
    public function deletePost(int $id, ?int $authorId): bool
    {
        return $this->owned(DB::table('forum_posts')->where('id', $id), $authorId)->delete() > 0;
    }

    /** The same for a reply, and its post is one reply shorter if it went. */
    public function deleteReply(int $id, int $postId, ?int $authorId): bool
    {
        return DB::transaction(function () use ($id, $postId, $authorId) {
            $gone = $this->owned(DB::table('forum_replies')->where('id', $id), $authorId)->delete() > 0;
            if ($gone) {
                // Never below nothing: the column is unsigned, and a counter
                // that had drifted would otherwise refuse the delete itself.
                DB::table('forum_posts')->where('id', $postId)->where('replies_count', '>', 0)
                    ->decrement('replies_count');
            }

            return $gone;
        });
    }

    /**
     * Vote for a post, once: INSERT IGNORE on the unique (post, person), and
     * the post's figure moved only where a row was really written — pressing
     * twice, a slow network and two tabs are the one vote.
     */
    public function vote(int $postId, int $personId, string $at): void
    {
        DB::transaction(function () use ($postId, $personId, $at) {
            $new = DB::table('forum_votes')->insertOrIgnore(['post_id' => $postId, 'person_id' => $personId, 'created_at' => $at]);
            if ($new > 0) {
                DB::table('forum_posts')->where('id', $postId)->increment('votes_count');
            }
        });
    }

    /** Take the vote back, and the figure with it only if there was one. */
    public function unvote(int $postId, int $personId): void
    {
        DB::transaction(function () use ($postId, $personId) {
            $gone = DB::table('forum_votes')->where('post_id', $postId)->where('person_id', $personId)->delete();
            if ($gone > 0) {
                DB::table('forum_posts')->where('id', $postId)->where('votes_count', '>', 0)->decrement('votes_count');
            }
        });
    }

    /**
     * A post as a reader gets it: its own columns, and whether **this**
     * reader has voted for it — an EXISTS on the unique key, the person
     * bound, so the list of ideas is one query however long it is.
     */
    private function read(int $personId): Builder
    {
        return DB::table('forum_posts as p')
            ->select(self::POST)
            ->selectRaw('exists(select 1 from forum_votes v where v.post_id = p.id and v.person_id = ?) as voted', [$personId]);
    }

    /** Narrowed to its author's own, unless nobody is named (an administrator). */
    private function owned(Builder $query, ?int $authorId): Builder
    {
        return $authorId === null ? $query : $query->where('author_id', $authorId);
    }
}
