<?php

namespace App\Repositories;

use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * The clinic's own conversation (App\Services\ChatService).
 *
 * One room per clinic, so every query here is an ordinary tenant query and
 * there is no room to name: `Tenant::table` adds the clinic, `Tenant::row`
 * adds it to the insert, and nothing in this class takes a clinic from a
 * caller — exactly as every other read of a practice's own rows works.
 *
 * It is read on a **timer** while the dock is open, so the three reads are
 * the same shape and all of them run on (user_id, id): the newest N, what is
 * newer than an id, and what is older than one. The id rises with time, so it
 * is the order and the paging both and no second column is ever sorted on.
 * `find` is the fourth and is not on that timer: one message by id, read once
 * when a reply is written, so what it quotes can be kept on the reply itself
 * [331] rather than joined to on every tick of every open dock.
 *
 * The likes [332] are the one thing in the room that **comes and goes**, so
 * they cannot be kept on a message the way a quote is: `chat_likes` is read
 * beside the messages, once per read, by the window the browser is drawing
 * (`likesFrom`) — one indexed query on (user_id, message_id), which is the
 * same cost class as the room's own reads and the whole reason this feature
 * can sit on a three-second poll.
 *
 * Where a person has got to is on their own row (`users.chat_seen_id`) and
 * not in a table of its own: there is one row per person already, and the
 * unread figure is then one indexed COUNT, which is what lets the navbar ask
 * for it on its own timer.
 */
class ChatRepository
{
    /**
     * What a message is, to everybody who reads one. The body is the message;
     * the name is who said it; the three `reply_to_*` are the line of the
     * message it answers, **kept on the reply** [331] so that reading the room
     * stays one indexed query per read and not a self-join on a timer.
     */
    private const COLUMNS = ['id', 'author_id', 'author_name', 'body', 'reply_to_id', 'reply_to_author', 'reply_to_excerpt', 'created_at'];

    /**
     * And what a like is [332]: which message, and who — the name kept on the
     * row as the author's is, the id only read to answer «is this one mine».
     */
    private const LIKE_COLUMNS = ['message_id', 'person_id', 'person_name'];

    /**
     * The tail of the room, oldest-first as it is read on the screen.
     *
     * Taken newest-first so the **limit** falls on the newest end — a room of
     * ten thousand messages must not be ordered forwards and then walked to
     * its end — and turned round here, where it costs nothing: it is at most
     * `$limit` rows and they are already in hand.
     *
     * @return array<int, object>
     */
    public function latest(int $limit): array
    {
        return array_reverse(Tenant::table('chat_messages')
            ->orderByDesc('id')->limit($limit)
            ->get(self::COLUMNS)->all());
    }

    /**
     * What is newer than the browser already holds — the poll's own question,
     * and almost always nothing at all.
     *
     * @return array<int, object>
     */
    public function after(int $id, int $limit): array
    {
        return Tenant::table('chat_messages')
            ->where('id', '>', $id)
            ->orderBy('id')->limit($limit)
            ->get(self::COLUMNS)->all();
    }

    /**
     * And one page further back, for the «older» button.
     *
     * @return array<int, object>
     */
    public function before(int $id, int $limit): array
    {
        return array_reverse(Tenant::table('chat_messages')
            ->where('id', '<', $id)
            ->orderByDesc('id')->limit($limit)
            ->get(self::COLUMNS)->all());
    }

    /**
     * One message of this room, or null — what a reply is quoting [331].
     *
     * Through `Tenant::table` like every other read here, which is the whole
     * check: a reply can quote the practice's own messages and nothing else,
     * and another clinic's id simply is not found.
     */
    public function find(int $id): ?object
    {
        $row = Tenant::table('chat_messages')->where('id', $id)->first(['id', 'author_name', 'body']);

        return $row === null ? null : (object) $row;
    }

    /**
     * Say something. The author and their name are the caller's to establish
     * from the signed-in row — never from anything a browser sent — and the
     * clinic is `Tenant::row`'s, as on every other insert.
     *
     * `$quoted` is the message this one answers, as `ChatService::quote` has
     * already found it in **this** room: its id, who wrote it and the line of
     * it the reply is drawn with.
     *
     * @param  array{id: int, author: string, excerpt: string}|null  $quoted
     */
    public function add(int $authorId, string $name, string $body, ?array $quoted = null): object
    {
        $id = (int) DB::table('chat_messages')->insertGetId(Tenant::row('chat_messages', [
            'author_id' => $authorId,
            'author_name' => $name,
            'body' => $body,
            'reply_to_id' => $quoted['id'] ?? null,
            'reply_to_author' => $quoted['author'] ?? null,
            'reply_to_excerpt' => $quoted['excerpt'] ?? null,
            'created_at' => now(),
        ]));

        // Read back rather than built here, so what the sender is shown is the
        // row as it is stored — the stamp the database wrote included — and is
        // the same object the other browsers will be handed by `after()`.
        return (object) Tenant::table('chat_messages')->where('id', $id)->first(self::COLUMNS);
    }

    /**
     * The likes on the messages from `$fromId` upwards [332] — the window a
     * dock is drawing, which is the one read of this table on the timer.
     *
     * (user_id, message_id) is the index and the order both, so the names
     * come back in the order they were given, message by message, and the
     * browser groups them without sorting anything.
     *
     * @return array<int, object>
     */
    public function likesFrom(int $fromId): array
    {
        return Tenant::table('chat_likes')
            ->where('message_id', '>=', $fromId)
            ->orderBy('message_id')->orderBy('id')
            ->get(self::LIKE_COLUMNS)->all();
    }

    /**
     * And the likes on one message, which is what a press is answered with:
     * the row as it now is, so the browser draws the truth rather than its own
     * guess at it.
     *
     * @return array<int, object>
     */
    public function likesOf(int $messageId): array
    {
        return Tenant::table('chat_likes')
            ->where('message_id', $messageId)
            ->orderBy('id')
            ->get(self::LIKE_COLUMNS)->all();
    }

    /**
     * Like a message — **once per person**, however many times it is pressed.
     *
     * `INSERT IGNORE` on the (message_id, person_id) key rather than a read
     * and then a write: a slow network, a double tap and two tabs all press
     * this at once, and the database is the only place that can settle it in
     * one statement. The clinic is `Tenant::row`'s, as on every other insert;
     * the person and their name are the caller's, off the signed-in row.
     */
    public function like(int $messageId, int $personId, string $name): void
    {
        DB::table('chat_likes')->insertOrIgnore(Tenant::row('chat_likes', [
            'message_id' => $messageId,
            'person_id' => $personId,
            'person_name' => $name,
            'created_at' => now(),
        ]));
    }

    /** And take it back: this person's like on this message, in this room. */
    public function unlike(int $messageId, int $personId): void
    {
        Tenant::table('chat_likes')
            ->where('message_id', $messageId)
            ->where('person_id', $personId)
            ->delete();
    }

    /**
     * How many this person has not read: newer than where they got to, and
     * not their own — nobody is told about what they said themselves.
     *
     * A null stamp is "nothing read yet", which counts everything; a colleague
     * is stamped with the room's newest id as they join
     * (App\Services\ClinicUserService), so nobody arrives to a roomful of
     * messages from before they existed.
     */
    public function unreadFor(int $personId, ?int $seen): int
    {
        return Tenant::table('chat_messages')
            ->where('id', '>', $seen ?? 0)
            ->where(fn ($q) => $q->whereNull('author_id')->orWhere('author_id', '<>', $personId))
            ->count();
    }

    /** The newest message in the room, or null in an empty one. */
    public function newestId(): ?int
    {
        $id = Tenant::table('chat_messages')->max('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Where this person has got to. **Never backwards**: two tabs of the same
     * account read the room at their own speeds, and the one that is behind
     * must not undo what the one in front has already seen.
     */
    public function markSeen(int $personId, int $id): void
    {
        DB::table('users')->where('id', $personId)
            ->where(fn ($q) => $q->whereNull('chat_seen_id')->orWhere('chat_seen_id', '<', $id))
            ->update(['chat_seen_id' => $id]);
    }
}
