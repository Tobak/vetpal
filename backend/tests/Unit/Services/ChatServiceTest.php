<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\ChatRepository;
use App\Repositories\UserRepository;
use App\Services\ChatService;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The conversation's rules, with no database: what a message may be, where
 * its author comes from, and who has a room at all.
 *
 * The one that has to hold whatever a browser sends is that **nothing about
 * the writer comes from the request**: the id and the name are the signed-in
 * row's, so a body carrying an author of its own changes nothing.
 */
class ChatServiceTest extends TestCase
{
    /** @var MockInterface&ChatRepository */
    private MockInterface $chat;

    /** @var MockInterface&UserRepository */
    private MockInterface $users;

    private ChatService $service;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->chat = Mockery::mock(ChatRepository::class);
        $this->users = Mockery::mock(UserRepository::class);
        $this->service = new ChatService($this->chat, $this->users);
    }

    private function person(bool $owner, string $name = 'Δημήτρης'): User
    {
        $user = new User(['name' => $name]);
        $user->id = $owner ? 1 : 2;
        $user->clinic_id = $owner ? null : 1;

        return $user;
    }

    /** The author and the name are the signed-in row's, and the body is trimmed. */
    public function test_a_message_is_written_as_the_signed_in_person(): void
    {
        $written = (object) ['id' => 9];
        $this->chat->shouldReceive('add')->once()->with(1, 'Δημήτρης', 'Το ραντεβού άλλαξε', null)->andReturn($written);
        // Whoever writes has read: their own message is the newest in the room.
        $this->chat->shouldReceive('markSeen')->once()->with(1, 9);

        $this->assertSame($written, $this->service->send($this->person(true), "  Το ραντεβού άλλαξε \n"));
    }

    /**
     * And it is signed with the writer's **whole name** [330] and not with
     * their nickname: «Μαρία» is who somebody is to themselves, on the one
     * page that is about them, and a message is read by somebody else beside
     * four other people's. The practice is named over the conversation now, so
     * the signature has nothing left to do but name the person.
     */
    public function test_a_message_is_signed_with_the_writers_whole_name(): void
    {
        $owner = $this->person(true, 'Μαρία Παπαδοπούλου');
        // Given, and deliberately not read: it greets them on their dashboard
        // and does nothing here.
        $owner->nickname = 'Μαρία';
        $this->chat->shouldReceive('add')->once()->with(1, 'Μαρία Παπαδοπούλου', 'Γεια', null)->andReturn((object) ['id' => 1]);
        $this->chat->shouldReceive('markSeen')->once();

        $this->service->send($owner, 'Γεια');

        $colleague = $this->person(false, 'Δρ. Πέτρος Σαββίδης');
        $this->chat->shouldReceive('add')->once()->with(2, 'Δρ. Πέτρος Σαββίδης', 'Γεια', null)->andReturn((object) ['id' => 2]);
        $this->chat->shouldReceive('markSeen')->once();

        $this->service->send($colleague, 'Γεια');
    }

    /**
     * A reply quotes the message it answers [331]: the author's name and a
     * line of the body, copied onto it once by the service — so the room goes
     * on being read by one indexed query and never a join.
     */
    public function test_a_reply_keeps_the_line_it_answers(): void
    {
        $this->chat->shouldReceive('find')->once()->with(41)
            ->andReturn((object) ['id' => 41, 'author_name' => 'Μαρία Παπαδοπούλου', 'body' => 'Το κλουβί 3 είναι ελεύθερο']);
        $this->chat->shouldReceive('add')->once()->with(1, 'Δημήτρης', 'Ναι, εντάξει', [
            'id' => 41,
            'author' => 'Μαρία Παπαδοπούλου',
            'excerpt' => 'Το κλουβί 3 είναι ελεύθερο',
        ])->andReturn((object) ['id' => 42]);
        $this->chat->shouldReceive('markSeen')->once();

        $this->service->send($this->person(true), 'Ναι, εντάξει', '41');
    }

    /** A long message is quoted by its first line's worth, counted in characters. */
    public function test_a_quote_is_cut_to_a_line(): void
    {
        $long = str_repeat('α', ChatService::QUOTE_LENGTH + 40);
        $this->chat->shouldReceive('find')->once()->andReturn((object) ['id' => 7, 'author_name' => 'Μαρία', 'body' => $long]);
        $this->chat->shouldReceive('add')->once()
            ->with(1, 'Δημήτρης', 'Ναι', Mockery::on(fn (array $quote) => $quote['excerpt'] === str_repeat('α', ChatService::QUOTE_LENGTH).'…'))
            ->andReturn((object) ['id' => 8]);
        $this->chat->shouldReceive('markSeen')->once();

        $this->service->send($this->person(true), 'Ναι', 7);
    }

    /**
     * And a reply to a message that is not in this room is an ordinary
     * message. `find` goes through the Tenant, so another practice's id is not
     * found — and the answer to that is to send what was written, never a 404
     * that would say the id exists.
     */
    public function test_a_reply_to_a_message_that_is_not_in_the_room_is_sent_as_an_ordinary_one(): void
    {
        $this->chat->shouldReceive('find')->once()->with(99)->andReturn(null);
        $this->chat->shouldReceive('add')->once()->with(1, 'Δημήτρης', 'Γεια', null)->andReturn((object) ['id' => 1]);
        $this->chat->shouldReceive('markSeen')->once();

        $this->service->send($this->person(true), 'Γεια', 99);

        // An id that is no id at all is not even looked for.
        $nonsense = [null, '', 'abc', '-3', '0'];
        $this->chat->shouldReceive('add')->times(count($nonsense))
            ->with(1, 'Δημήτρης', 'Γεια', null)->andReturn((object) ['id' => 2]);
        $this->chat->shouldReceive('markSeen')->times(count($nonsense));

        foreach ($nonsense as $asked) {
            $this->service->send($this->person(true), 'Γεια', $asked);
        }
    }

    /** A message of spaces is empty, and so is one that is not a string at all. */
    public function test_an_empty_message_is_refused(): void
    {
        $this->chat->shouldNotReceive('add');

        foreach (['', '   ', "\n\t", null, 42, ['body']] as $body) {
            try {
                $this->service->send($this->person(true), $body);
                $this->fail('An empty message was accepted.');
            } catch (RecordException $e) {
                $this->assertSame(422, $e->status);
            }
        }
    }

    /** And one too long to be a message: counted in characters, which is what somebody types. */
    public function test_a_message_past_the_limit_is_refused(): void
    {
        $this->chat->shouldNotReceive('add');

        // Greek, so the count cannot quietly be of bytes: 2001 characters is
        // 4002 bytes and only one of those numbers is a limit on writing.
        $tooLong = str_repeat('α', ChatService::MAX_LENGTH + 1);
        try {
            $this->service->send($this->person(true), $tooLong);
            $this->fail('An over-long message was accepted.');
        } catch (RecordException $e) {
            $this->assertSame(422, $e->status);
            $this->assertStringContainsString((string) ChatService::MAX_LENGTH, $e->errors[0]);
        }
    }

    /** Exactly at the limit is still a message. */
    public function test_a_message_at_the_limit_is_written(): void
    {
        $body = str_repeat('α', ChatService::MAX_LENGTH);
        $this->chat->shouldReceive('add')->once()->with(1, 'Δημήτρης', $body, null)->andReturn((object) ['id' => 3]);
        $this->chat->shouldReceive('markSeen')->once();

        $this->service->send($this->person(true), $body);
    }

    /** The poll's question, the first read and the «older» button are the three reads. */
    public function test_the_three_reads_are_told_apart_by_what_is_asked(): void
    {
        $this->chat->shouldReceive('after')->once()->with(7, ChatService::MAX)->andReturn([]);
        $this->assertSame([], $this->service->messages(after: '7'));

        $this->chat->shouldReceive('before')->once()->with(7, ChatService::PAGE)->andReturn([]);
        $this->assertSame([], $this->service->messages(before: '7'));

        $this->chat->shouldReceive('latest')->once()->with(ChatService::PAGE)->andReturn([]);
        $this->assertSame([], $this->service->messages());
    }

    /** Anything that is not an id of ours is read as "not given" and never as an error. */
    public function test_a_nonsense_id_is_the_room_and_not_a_refusal(): void
    {
        $this->chat->shouldReceive('latest')->times(4)->with(ChatService::PAGE)->andReturn([]);

        foreach (['', 'abc', '-3', '0'] as $asked) {
            $this->assertSame([], $this->service->messages(after: $asked));
        }
    }

    /**
     * The likes are asked for over **everything the browser will hold** [332]:
     * the window it says it is drawing, or the messages being sent where that
     * is the lower — which is the one rule that serves the first read, the
     * poll and a page read backwards alike.
     */
    public function test_the_likes_window_is_the_lower_of_what_is_held_and_what_is_sent(): void
    {
        // A poll: nothing new, and the browser holding from 40 up.
        $this->chat->shouldReceive('likesFrom')->once()->with(40)->andReturn([]);
        $this->assertSame([], $this->service->likes('40', []));

        // A first read: nothing held, so the page being sent is the window.
        $this->chat->shouldReceive('likesFrom')->once()->with(51)->andReturn([]);
        $this->service->likes(null, [(object) ['id' => 51], (object) ['id' => 52]]);

        // A page read backwards: older than what is held, so the page wins.
        $this->chat->shouldReceive('likesFrom')->once()->with(30)->andReturn([]);
        $this->service->likes('40', [(object) ['id' => 30], (object) ['id' => 31]]);
    }

    /** With nothing held and nothing sent there is nothing to ask about. */
    public function test_no_window_asks_for_no_likes(): void
    {
        $this->chat->shouldNotReceive('likesFrom');

        $this->assertSame([], $this->service->likes(null, []));
        $this->assertSame([], $this->service->likes('abc', []));
    }

    /**
     * A like is given as the signed-in person, with their whole name kept on
     * it, and the message's likes come back as they now are.
     */
    public function test_a_like_is_given_as_the_signed_in_person(): void
    {
        $likes = [(object) ['message_id' => 8, 'person_id' => 1, 'person_name' => 'Δημήτρης']];
        $this->chat->shouldReceive('find')->once()->with(8)->andReturn((object) ['id' => 8]);
        $this->chat->shouldReceive('like')->once()->with(8, 1, 'Δημήτρης');
        $this->chat->shouldReceive('likesOf')->once()->with(8)->andReturn($likes);

        $this->assertSame($likes, $this->service->setLike($this->person(true), '8', true));
    }

    /** And taken back the same way round, never worked out from what is stored. */
    public function test_taking_a_like_back_is_the_other_way_of_the_same_call(): void
    {
        $this->chat->shouldReceive('find')->once()->with(8)->andReturn((object) ['id' => 8]);
        $this->chat->shouldNotReceive('like');
        $this->chat->shouldReceive('unlike')->once()->with(8, 1);
        $this->chat->shouldReceive('likesOf')->once()->with(8)->andReturn([]);

        $this->assertSame([], $this->service->setLike($this->person(true), 8, false));
    }

    /**
     * A message that is not this room's is a 404 — unlike a reply's quote,
     * which is dropped: there the id is beside something a person wrote, here
     * it is the whole of what was asked.
     */
    public function test_liking_a_message_that_is_not_in_the_room_is_a_404(): void
    {
        $this->chat->shouldNotReceive('like');
        $this->chat->shouldReceive('find')->once()->with(99)->andReturn(null);

        foreach ([99, 'abc', '0', null] as $asked) {
            try {
                $this->service->setLike($this->person(true), $asked, true);
                $this->fail('A message outside the room was liked.');
            } catch (RecordException $e) {
                $this->assertSame(404, $e->status);
            }
        }
    }

    /**
     * Who has a room: a colleague always — they are somebody's colleague — and
     * an owner only once they have invited somebody. The colleague's answer
     * costs no query at all, which is the point of asking it that way round.
     */
    public function test_a_colleague_always_has_a_room_and_an_owner_alone_has_none(): void
    {
        $this->users->shouldNotReceive('peopleOf');
        $this->assertTrue($this->service->exists($this->person(false)));

        $this->users->shouldReceive('peopleOf')->once()->with(1)->andReturn([]);
        $this->assertFalse($this->service->exists($this->person(true)));

        $this->users->shouldReceive('peopleOf')->once()->with(1)->andReturn([(object) ['id' => 2]]);
        $this->assertTrue($this->service->exists($this->person(true)));
    }

    /** With no room there is nothing to be behind on: no count is even asked for. */
    public function test_an_owner_alone_is_told_of_nothing(): void
    {
        $this->users->shouldReceive('peopleOf')->once()->andReturn([]);
        $this->chat->shouldNotReceive('unreadFor');

        $this->assertSame(0, $this->service->unread($this->person(true)));
    }

    /** Reading cannot be claimed past the end of the room. */
    public function test_reading_is_never_marked_past_the_newest_message(): void
    {
        $this->chat->shouldReceive('newestId')->once()->andReturn(12);
        $this->chat->shouldReceive('markSeen')->once()->with(2, 12);
        $this->users->shouldNotReceive('peopleOf');
        $this->chat->shouldReceive('unreadFor')->once()->andReturn(0);

        $person = $this->person(false);
        $this->assertSame(0, $this->service->seen($person, '99999'));
    }

    /** And nothing is written at all for an id that is no id, or an empty room. */
    public function test_nothing_is_marked_for_a_nonsense_id_or_an_empty_room(): void
    {
        $this->chat->shouldNotReceive('markSeen');
        $this->chat->shouldReceive('newestId')->andReturn(null);
        $this->chat->shouldReceive('unreadFor')->andReturn(0);

        $this->service->seen($this->person(false), 'abc');
        $this->service->seen($this->person(false), '5');
    }
}
