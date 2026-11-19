<?php

namespace Tests\Feature\Repositories;

use App\Repositories\ChatRepository;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The clinic conversation against the real database: the order it is read
 * in, the two ways of paging through it, and the two things that decide what
 * somebody is told about — the count that skips their own messages, and the
 * stamp that never goes backwards.
 *
 * And the one that matters most: a message written in one practice is in no
 * other practice's room.
 */
class ChatRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private ChatRepository $chat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->chat = app(ChatRepository::class);
    }

    /** The bodies of a list of messages, in the order they came back. */
    private function words(array $messages): array
    {
        return array_map(fn (object $m) => $m->body, $messages);
    }

    private function say(string $body, ?int $author = null): object
    {
        return $this->chat->add($author ?? (int) $this->user->id, 'Δημήτρης', $body);
    }

    /** The tail comes back oldest-first — as it is read down a screen — and capped at the newest end. */
    public function test_the_tail_is_the_newest_messages_oldest_first(): void
    {
        foreach (['ένα', 'δύο', 'τρία', 'τέσσερα'] as $word) {
            $this->say($word);
        }

        $this->assertSame(['δύο', 'τρία', 'τέσσερα'], $this->words($this->chat->latest(3)));
        $this->assertSame(['ένα', 'δύο', 'τρία', 'τέσσερα'], $this->words($this->chat->latest(30)));
    }

    /** What a poll asks for, and what the «older» button does. */
    public function test_the_room_is_paged_forwards_and_backwards_by_id(): void
    {
        $one = $this->say('ένα');
        $two = $this->say('δύο');
        $three = $this->say('τρία');

        $this->assertSame(['δύο', 'τρία'], $this->words($this->chat->after((int) $one->id, 50)));
        $this->assertSame([], $this->words($this->chat->after((int) $three->id, 50)));
        $this->assertSame(['ένα', 'δύο'], $this->words($this->chat->before((int) $three->id, 30)));
        $this->assertSame((int) $three->id, $this->chat->newestId());
    }

    /** A message is written with its author, their name and the clinic, and read back as stored. */
    public function test_a_message_keeps_its_author_and_their_name(): void
    {
        $colleague = $this->subUser();

        $written = $this->chat->add((int) $colleague->id, 'Μαρία Παπαδοπούλου', 'Το ραντεβού άλλαξε');

        $this->assertSame('Μαρία Παπαδοπούλου', $written->author_name);
        $this->assertSame((int) $colleague->id, (int) $written->author_id);
        $this->assertSame('Το ραντεβού άλλαξε', $written->body);
        $this->assertNotNull($written->created_at);
    }

    /**
     * And it goes on saying who said it after they are gone: removing a
     * colleague deletes their row (App\Services\ClinicUserService), which
     * clears the link and leaves the name — the Registry's `keeps_name` rule,
     * outside the Registry.
     */
    public function test_what_was_said_outlives_whoever_said_it(): void
    {
        $colleague = $this->subUser();
        $this->chat->add((int) $colleague->id, 'Μαρία Παπαδοπούλου', 'Το ραντεβού άλλαξε');

        $colleague->delete();

        $message = $this->chat->latest(1)[0];
        $this->assertNull($message->author_id);
        $this->assertSame('Μαρία Παπαδοπούλου', $message->author_name);
        $this->assertSame('Το ραντεβού άλλαξε', $message->body);
    }

    /**
     * A reply keeps the line it answers **on itself** [331], so every read of
     * the room hands it over without a join — and a message that answers
     * nothing in particular keeps three nulls.
     */
    public function test_a_reply_is_read_back_with_what_it_quotes(): void
    {
        $quoted = $this->say('Το κλουβί 3 είναι ελεύθερο');
        $this->chat->add((int) $this->user->id, 'Μαρία Παπαδοπούλου', 'Ναι, εντάξει', [
            'id' => (int) $quoted->id,
            'author' => 'Δημήτρης',
            'excerpt' => 'Το κλουβί 3 είναι ελεύθερο',
        ]);

        [$first, $reply] = $this->chat->latest(30);
        $this->assertNull($first->reply_to_id);
        $this->assertNull($first->reply_to_author);
        $this->assertNull($first->reply_to_excerpt);
        $this->assertSame((int) $quoted->id, (int) $reply->reply_to_id);
        $this->assertSame('Δημήτρης', $reply->reply_to_author);
        $this->assertSame('Το κλουβί 3 είναι ελεύθερο', $reply->reply_to_excerpt);
    }

    /** What a reply may quote is this room's messages and nothing else. */
    public function test_a_message_is_found_only_inside_its_own_room(): void
    {
        $ours = $this->say('δικό μας');
        $other = $this->otherClinic();

        $this->assertSame('δικό μας', $this->chat->find((int) $ours->id)?->body);

        Tenant::act((int) $other->id, function () use ($ours) {
            // The id exists, in another practice: here it is simply not found.
            $this->assertNull($this->chat->find((int) $ours->id));
        });
    }

    /**
     * A like is one per person per message [332], however many times it is
     * given, and it is taken back by the one who gave it.
     */
    public function test_a_like_is_one_per_person_and_can_be_taken_back(): void
    {
        $colleague = $this->subUser();
        $message = $this->say('Το κλουβί 3 είναι ελεύθερο');

        $this->chat->like((int) $message->id, (int) $this->user->id, 'Δημήτρης');
        // Pressed again — a double tap, a slow network, a second tab.
        $this->chat->like((int) $message->id, (int) $this->user->id, 'Δημήτρης');
        $this->chat->like((int) $message->id, (int) $colleague->id, 'Μαρία Παπαδοπούλου');

        $likes = $this->chat->likesOf((int) $message->id);
        $this->assertSame(['Δημήτρης', 'Μαρία Παπαδοπούλου'], array_column($likes, 'person_name'));

        $this->chat->unlike((int) $message->id, (int) $this->user->id);
        $this->assertSame(['Μαρία Παπαδοπούλου'],
            array_column($this->chat->likesOf((int) $message->id), 'person_name'));
    }

    /** The window read is the likes of everything from a message upwards. */
    public function test_the_likes_of_a_window_are_the_messages_from_there_up(): void
    {
        $one = $this->say('ένα');
        $two = $this->say('δύο');
        $this->chat->like((int) $one->id, (int) $this->user->id, 'Δημήτρης');
        $this->chat->like((int) $two->id, (int) $this->user->id, 'Δημήτρης');

        $this->assertSame([(int) $one->id, (int) $two->id],
            array_map('intval', array_column($this->chat->likesFrom((int) $one->id), 'message_id')));
        $this->assertSame([(int) $two->id],
            array_map('intval', array_column($this->chat->likesFrom((int) $two->id), 'message_id')));
    }

    /**
     * And a like outlives whoever gave it, as a message outlives whoever said
     * it: the colleague's row goes, the link is cleared, the name stays — so
     * the counter does not drop by one under the people reading it.
     */
    public function test_a_like_outlives_whoever_gave_it(): void
    {
        $colleague = $this->subUser();
        $message = $this->say('Το κλουβί 3 είναι ελεύθερο');
        $this->chat->like((int) $message->id, (int) $colleague->id, 'Μαρία Παπαδοπούλου');

        $colleague->delete();

        $likes = $this->chat->likesOf((int) $message->id);
        $this->assertCount(1, $likes);
        $this->assertNull($likes[0]->person_id);
        $this->assertSame('Μαρία Παπαδοπούλου', $likes[0]->person_name);
    }

    /** One room per practice here too: another clinic's likes are in nobody else's. */
    public function test_likes_are_read_for_one_practice_only(): void
    {
        $ours = $this->say('δικό μας');
        $this->chat->like((int) $ours->id, (int) $this->user->id, 'Δημήτρης');
        $other = $this->otherClinic();

        Tenant::act((int) $other->id, function () use ($ours) {
            $this->assertSame([], $this->chat->likesFrom(1));
            $this->assertSame([], $this->chat->likesOf((int) $ours->id));
        });

        $this->assertCount(1, $this->chat->likesFrom(1));
    }

    /** Nobody is told about what they said themselves. */
    public function test_the_unread_count_leaves_out_the_readers_own_messages(): void
    {
        $colleague = $this->subUser();
        $this->say('δικό μου');
        $this->chat->add((int) $colleague->id, 'Μαρία', 'δικό της');
        $this->chat->add((int) $colleague->id, 'Μαρία', 'και άλλο');

        $this->assertSame(2, $this->chat->unreadFor((int) $this->user->id, null));
        $this->assertSame(1, $this->chat->unreadFor((int) $colleague->id, null));
    }

    /** Reading as far as a message leaves only what came after it. */
    public function test_marking_read_moves_forwards_and_never_back(): void
    {
        $colleague = $this->subUser();
        $first = $this->chat->add((int) $colleague->id, 'Μαρία', 'ένα');
        $second = $this->chat->add((int) $colleague->id, 'Μαρία', 'δύο');

        $this->chat->markSeen((int) $this->user->id, (int) $second->id);
        $this->assertSame(0, $this->chat->unreadFor((int) $this->user->id, (int) $this->user->fresh()->chat_seen_id));

        // A second tab, behind: it must not undo what the first one has read.
        $this->chat->markSeen((int) $this->user->id, (int) $first->id);
        $this->assertSame((int) $second->id, (int) $this->user->fresh()->chat_seen_id);
    }

    /** One room per practice: another clinic's messages are in nobody else's. */
    public function test_a_practices_room_is_its_own(): void
    {
        $this->say('δικό μας');
        $other = $this->otherClinic();

        Tenant::act((int) $other->id, function () use ($other) {
            $this->chat->add((int) $other->id, 'Άλλος', 'δικό τους');
            $this->assertSame(['δικό τους'], $this->words($this->chat->latest(30)));
        });

        $this->assertSame(['δικό μας'], $this->words($this->chat->latest(30)));
    }
}
