<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Repositories\ChatRepository;
use App\Services\ChatService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The conversation against the real database: what a clinic's two people see
 * of each other, and the three moments that move the unread figure — saying
 * something, reading it, and joining the practice.
 */
class ChatServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private ChatService $chat;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->seedClinic();
        $this->chat = app(ChatService::class);
    }

    /** Both of them see one room, and each is told only of the other's. */
    public function test_the_two_people_of_a_clinic_share_one_room(): void
    {
        $colleague = $this->subUser();

        $this->chat->send($this->user, 'Καλημέρα');
        $this->chat->send($colleague, 'Καλημέρα!');

        $this->assertSame(['Καλημέρα', 'Καλημέρα!'],
            array_map(fn (object $m) => $m->body, $this->chat->messages()));
        // The owner has read their own and is one behind; the colleague wrote
        // last, so they are behind on nothing.
        $this->assertSame(1, $this->chat->unread($this->user->fresh()));
        $this->assertSame(0, $this->chat->unread($colleague->fresh()));
    }

    /** Reading it clears the figure. */
    public function test_reading_the_room_clears_what_is_unread(): void
    {
        $colleague = $this->subUser();
        $this->chat->send($colleague, 'Το ραντεβού άλλαξε');
        $newest = app(ChatRepository::class)->newestId();

        $this->assertSame(0, $this->chat->seen($this->user, $newest));
        $this->assertSame(0, $this->chat->unread($this->user->fresh()));
    }

    /**
     * Somebody joining on Tuesday has not failed to read Monday: they are
     * stamped with the newest message as they are made, so the button is
     * quiet rather than «47» (App\Services\ClinicUserService calls this).
     */
    public function test_a_colleague_starts_where_the_room_is(): void
    {
        $this->chat->send($this->user, 'ένα');
        $this->chat->send($this->user, 'δύο');

        $colleague = $this->subUser();
        $this->chat->startWhereItIs($colleague, (int) $this->user->id);

        $this->assertSame(0, $this->chat->unread($colleague->fresh()));

        // And is told about what is said after they arrive.
        $this->chat->send($this->user, 'τρία');
        $this->assertSame(1, $this->chat->unread($colleague->fresh()));
    }

    /**
     * One message answers another [331]: the reply keeps who wrote it and a
     * line of it, so the room reads the same whether what is quoted is on
     * screen or a hundred messages above it.
     */
    public function test_a_reply_quotes_the_message_it_answers(): void
    {
        $colleague = $this->subUser();
        $asked = $this->chat->send($colleague, 'Το κλουβί 3 είναι ελεύθερο;');

        $reply = $this->chat->send($this->user, 'Ναι, εντάξει', (string) $asked->id);

        $this->assertSame((int) $asked->id, (int) $reply->reply_to_id);
        $this->assertSame('Το κλουβί 3 είναι ελεύθερο;', $reply->reply_to_excerpt);
        // The name the quoted message was signed with, as it is kept on it.
        $this->assertSame($asked->author_name, $reply->reply_to_author);
    }

    /**
     * And another practice's message cannot be quoted: it is not in this room,
     * so the reply is sent as an ordinary message rather than refused — a 404
     * over somebody else's id would say that the id exists.
     */
    public function test_another_practices_message_cannot_be_quoted(): void
    {
        $other = $this->otherClinic();
        $theirs = Tenant::act((int) $other->id, fn () => $this->chat->send($other, 'δικό τους'));

        $reply = $this->chat->send($this->user, 'τι;', (int) $theirs->id);

        $this->assertNull($reply->reply_to_id);
        $this->assertNull($reply->reply_to_author);
        $this->assertNull($reply->reply_to_excerpt);
        $this->assertSame('τι;', $reply->body);
    }

    /**
     * A like given and taken back [332], and the window the dock reads it
     * through: the likes of everything it holds, which is what makes an unlike
     * reach the other browsers as a like does.
     */
    public function test_a_message_is_liked_and_the_window_reads_it(): void
    {
        $colleague = $this->subUser();
        $message = $this->chat->send($colleague, 'Το κλουβί 3 είναι ελεύθερο');

        $likes = $this->chat->setLike($this->user, (string) $message->id, true);
        $this->assertSame([$this->user->name], array_column($likes, 'person_name'));

        // What a poll holding this message would be handed.
        $this->assertSame([$this->user->name],
            array_column($this->chat->likes((string) $message->id, []), 'person_name'));

        $this->assertSame([], $this->chat->setLike($this->user, (int) $message->id, false));
        $this->assertSame([], $this->chat->likes((string) $message->id, []));
    }

    /** Another practice's message cannot be liked: it is not in this room. */
    public function test_another_practices_message_cannot_be_liked(): void
    {
        $other = $this->otherClinic();
        $theirs = Tenant::act((int) $other->id, fn () => $this->chat->send($other, 'δικό τους'));

        try {
            $this->chat->setLike($this->user, (int) $theirs->id, true);
            $this->fail('Another practice\'s message was liked.');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }

        Tenant::act((int) $other->id, function () use ($theirs) {
            $this->assertSame([], $this->chat->likes((string) $theirs->id, []));
        });
    }

    /** An owner alone has no room: nothing to open, nothing to be behind on. */
    public function test_an_owner_with_nobody_has_no_room(): void
    {
        $this->assertFalse($this->chat->exists($this->user));
        $this->assertSame(0, $this->chat->unread($this->user));

        $this->subUser();
        $this->assertTrue($this->chat->exists($this->user->fresh()));
    }

    /** The room is one practice's: another's messages are not in it and not counted. */
    public function test_a_practices_room_is_its_own(): void
    {
        $this->subUser();
        $this->chat->send($this->user, 'δικό μας');

        $other = $this->otherClinic();
        $theirs = $this->subUser($other, 'nurse2@example.com');

        Tenant::act((int) $other->id, function () use ($other, $theirs) {
            // A practice with people of its own, and an empty room all the same.
            $this->assertTrue($this->chat->exists($other));
            $this->assertSame([], $this->chat->messages());
            $this->assertSame(0, $this->chat->unread($other));

            $this->chat->send($theirs, 'δικό τους');
            $this->assertSame(1, $this->chat->unread($other->fresh()));
        });

        // And ours is untouched by theirs.
        $this->assertSame(['δικό μας'], array_map(fn (object $m) => $m->body, $this->chat->messages()));
    }
}
