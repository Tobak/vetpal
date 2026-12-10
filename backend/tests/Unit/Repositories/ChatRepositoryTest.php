<?php

namespace Tests\Unit\Repositories;

use App\Repositories\ChatRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

/**
 * The clinic conversation's queries, as prepared.
 *
 * There is one room per clinic and no room id anywhere, so what has to hold
 * of **every** read here is that it is narrowed by App\Support\Tenant — the
 * practice is the room, and a query that forgot the clinic would be every
 * practice's conversation in one.
 *
 * The rest is the shape a timer can afford: ordered and paged on the id
 * alone, which is the index the table is built on, and nothing user-typed
 * travelling as anything but a binding.
 */
class ChatRepositoryTest extends TestCase
{
    use CapturesQueries;

    private ChatRepository $chat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chat = new ChatRepository;
    }

    /** Every read is one practice's room and is ordered on the id alone. */
    public function test_the_room_is_read_for_one_clinic_and_ordered_by_id(): void
    {
        $queries = $this->captureQueries(fn () => $this->chat->latest(30));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('from `chat_messages`', $sql);
        $this->assertStringContainsString('`chat_messages`.`user_id` = ?', $sql);
        $this->assertStringContainsString('order by `id` desc', $sql);
        $this->assertStringContainsString('limit 30', $sql);
        // The clinic is bound like everything else, never written into the SQL.
        $this->assertSame([self::TENANT], $this->bindingsOf($queries));
    }

    /** The poll's own question: newer than an id, in one practice, forwards. */
    public function test_what_is_newer_is_asked_for_by_id_and_bound(): void
    {
        $queries = $this->captureQueries(fn () => $this->chat->after(412, 50));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('`chat_messages`.`user_id` = ?', $sql);
        $this->assertStringContainsString('`id` > ?', $sql);
        $this->assertStringContainsString('order by `id` asc', $sql);
        $this->assertSame([self::TENANT, 412], $this->bindingsOf($queries));
    }

    /** And one page further back, the same way round. */
    public function test_what_is_older_is_asked_for_the_same_way(): void
    {
        $queries = $this->captureQueries(fn () => $this->chat->before(412, 30));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('`chat_messages`.`user_id` = ?', $sql);
        $this->assertStringContainsString('`id` < ?', $sql);
        $this->assertSame([self::TENANT, 412], $this->bindingsOf($queries));
    }

    /**
     * A message is written with the clinic on it, and everything about it —
     * the author, their name and the words — is a binding.
     */
    public function test_a_message_is_written_with_the_clinic_and_only_bindings(): void
    {
        $queries = $this->captureQueries(fn () => $this->chat->add(3, 'Μαρία Παπαδοπούλου', 'Το ραντεβού άλλαξε'));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('insert into `chat_messages`', $sql);
        $this->assertStringContainsString('`user_id`', $sql);
        $bindings = $this->bindingsOf($queries);
        $this->assertContains(self::TENANT, $bindings);
        $this->assertContains(3, $bindings);
        $this->assertContains('Μαρία Παπαδοπούλου', $bindings);
        $this->assertContains('Το ραντεβού άλλαξε', $bindings);
    }

    /**
     * A reply carries what it answers, and all of that is a binding too [331].
     * The quote is written onto the message, so a read never joins for it.
     */
    public function test_a_reply_is_written_with_what_it_quotes(): void
    {
        $queries = $this->captureQueries(fn () => $this->chat->add(3, 'Μαρία Παπαδοπούλου', 'Ναι, εντάξει',
            ['id' => 41, 'author' => 'Δρ. Πέτρος Σαββίδης', 'excerpt' => 'Το κλουβί 3 είναι ελεύθερο']));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('`reply_to_id`', $sql);
        $this->assertStringContainsString('`reply_to_author`', $sql);
        $this->assertStringContainsString('`reply_to_excerpt`', $sql);
        $bindings = $this->bindingsOf($queries);
        $this->assertContains(41, $bindings);
        $this->assertContains('Δρ. Πέτρος Σαββίδης', $bindings);
        $this->assertContains('Το κλουβί 3 είναι ελεύθερο', $bindings);
    }

    /**
     * And the message a reply is about is looked up **in this clinic's room**:
     * that is the whole check on what a reply may quote.
     */
    public function test_what_a_reply_quotes_is_looked_for_in_this_room(): void
    {
        $queries = $this->captureQueries(fn () => $this->chat->find(41));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('from `chat_messages`', $sql);
        $this->assertStringContainsString('`chat_messages`.`user_id` = ?', $sql);
        $this->assertStringContainsString('`id` = ?', $sql);
        $this->assertSame([self::TENANT, 41], $this->bindingsOf($queries));
        $this->assertCount(1, $queries);
    }

    /**
     * The likes of the window a dock is drawing [332]: one query, this
     * clinic's, on (user_id, message_id) — the same cost class as the room's
     * own reads, which is what lets it sit on the poll.
     */
    public function test_the_likes_of_a_window_are_one_query_for_one_clinic(): void
    {
        $queries = $this->captureQueries(fn () => $this->chat->likesFrom(40));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('from `chat_likes`', $sql);
        $this->assertStringContainsString('`chat_likes`.`user_id` = ?', $sql);
        $this->assertStringContainsString('`message_id` >= ?', $sql);
        $this->assertStringContainsString('order by `message_id` asc, `id` asc', $sql);
        $this->assertSame([self::TENANT, 40], $this->bindingsOf($queries));
        $this->assertCount(1, $queries);
    }

    /** And the likes of one message, which is what a press is answered with. */
    public function test_the_likes_of_one_message_are_read_for_this_clinic(): void
    {
        $queries = $this->captureQueries(fn () => $this->chat->likesOf(41));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('`chat_likes`.`user_id` = ?', $sql);
        $this->assertStringContainsString('`message_id` = ?', $sql);
        $this->assertSame([self::TENANT, 41], $this->bindingsOf($queries));
    }

    /**
     * A like is **one statement that cannot double**: `INSERT IGNORE` on the
     * (message, person) key, so a double tap, a slow network and two tabs are
     * all the one like.
     */
    public function test_a_like_is_one_insert_that_cannot_double(): void
    {
        $queries = $this->captureQueries(fn () => $this->chat->like(41, 3, 'Μαρία Παπαδοπούλου'));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('insert ignore into `chat_likes`', $sql);
        $this->assertStringContainsString('`user_id`', $sql);
        $bindings = $this->bindingsOf($queries);
        $this->assertContains(self::TENANT, $bindings);
        $this->assertContains(41, $bindings);
        $this->assertContains(3, $bindings);
        $this->assertContains('Μαρία Παπαδοπούλου', $bindings);
        $this->assertCount(1, $queries);
    }

    /** And taking it back is this person's like on this message, in this room. */
    public function test_taking_a_like_back_is_narrowed_to_the_person_and_the_clinic(): void
    {
        $queries = $this->captureQueries(fn () => $this->chat->unlike(41, 3));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('delete from `chat_likes`', $sql);
        $this->assertStringContainsString('`chat_likes`.`user_id` = ?', $sql);
        $this->assertStringContainsString('`message_id` = ?', $sql);
        $this->assertStringContainsString('`person_id` = ?', $sql);
        $this->assertSame([self::TENANT, 41, 3], $this->bindingsOf($queries));
    }

    /** The unread figure is one count over the room, leaving out this reader's own. */
    public function test_the_unread_count_is_one_query_and_skips_the_readers_own(): void
    {
        $queries = $this->captureQueries(fn () => $this->chat->unreadFor(3, 412));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('select count(*) as `aggregate` from `chat_messages`', $sql);
        $this->assertStringContainsString('`chat_messages`.`user_id` = ?', $sql);
        $this->assertStringContainsString('`id` > ?', $sql);
        $this->assertStringContainsString('`author_id` is null or `author_id` <> ?', $sql);
        $this->assertSame([self::TENANT, 412, 3], $this->bindingsOf($queries));
        $this->assertCount(1, $queries);
    }

    /** A reader who has read nothing is "newer than 0", not a second query. */
    public function test_having_read_nothing_counts_the_whole_room(): void
    {
        $queries = $this->captureQueries(fn () => $this->chat->unreadFor(3, null));

        $this->assertSame([self::TENANT, 0, 3], $this->bindingsOf($queries));
        $this->assertCount(1, $queries);
    }

    /**
     * Where a reader has got to is written on their own row, in one UPDATE
     * that **cannot go backwards**: two tabs of the same account read at
     * their own speeds, and the one behind must not undo the one in front.
     */
    public function test_where_a_reader_got_to_is_one_update_that_never_goes_back(): void
    {
        $queries = $this->captureQueries(fn () => $this->chat->markSeen(3, 412));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('update `users` set `chat_seen_id` = ?', $sql);
        $this->assertStringContainsString('`chat_seen_id` is null or `chat_seen_id` < ?', $sql);
        $this->assertSame([412, 3, 412], $this->bindingsOf($queries));
        $this->assertCount(1, $queries);
        // It is the person's own row and nothing to do with the tenant: a
        // colleague's reading is theirs, not the clinic's.
        $this->assertStringNotContainsString('chat_messages', $sql);
    }
}
