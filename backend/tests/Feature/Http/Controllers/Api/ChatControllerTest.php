<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Services\ChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The clinic's conversation over the API.
 *
 * **The doors first**, because this is the one feature in VetPal whose rows
 * are written by people rather than about animals: another practice's room is
 * invisible and unwritable, an owner on the portal and a signed-out reader
 * reach none of it, and a colleague reaches all of it — a conversation a
 * colleague could not join would be no conversation.
 *
 * Then the three things a browser does with it: open it, poll it, say
 * something.
 */
class ChatControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->seedClinic();
    }

    /** The bodies in an answer, in order. */
    private function words(array $json): array
    {
        return array_column($json['messages'], 'body');
    }

    /** Both of a clinic's people write into one room and read the same one. */
    public function test_a_colleague_and_the_owner_share_the_room(): void
    {
        $colleague = $this->subUser();

        $this->api()->postJson('/api/chat', ['body' => 'Καλημέρα'])->assertCreated()
            ->assertJsonPath('message.body', 'Καλημέρα')
            ->assertJsonPath('message.author_name', $this->user->name);
        $this->apiAs($colleague)->postJson('/api/chat', ['body' => 'Το ραντεβού άλλαξε'])->assertCreated();

        $this->assertSame(['Καλημέρα', 'Το ραντεβού άλλαξε'],
            $this->words($this->apiAs($colleague)->getJson('/api/chat')->assertOk()->json()));
        $this->assertSame(['Καλημέρα', 'Το ραντεβού άλλαξε'],
            $this->words($this->api()->getJson('/api/chat')->assertOk()->json()));
    }

    /** Another practice's room is neither read nor written into. */
    public function test_a_practices_room_is_its_own(): void
    {
        $this->subUser();
        $this->api()->postJson('/api/chat', ['body' => 'δικό μας'])->assertCreated();

        $other = $this->otherClinic();
        $this->subUser($other, 'nurse2@example.com');

        $this->assertSame([], $this->words($this->apiAs($other)->getJson('/api/chat')->assertOk()->json()));

        $this->apiAs($other)->postJson('/api/chat', ['body' => 'δικό τους'])->assertCreated();
        $this->assertSame(['δικό μας'], $this->words($this->api()->getJson('/api/chat')->assertOk()->json()));
    }

    /** Nobody without a clinic may ask: not an owner on the portal, not a stranger. */
    public function test_the_room_is_behind_the_same_door_as_the_records(): void
    {
        $this->portal()->getJson('/api/chat')->assertUnauthorized();
        $this->portal()->postJson('/api/chat', ['body' => 'Γεια'])->assertUnauthorized();
        $this->getJson('/api/chat')->assertUnauthorized();
        $this->postJson('/api/chat', ['body' => 'Γεια'])->assertUnauthorized();
        $this->postJson('/api/chat/seen', ['id' => 1])->assertUnauthorized();
        // A like is behind that same door [332] — turned away before any
        // controller, which is why the id here need not be a message.
        $this->portal()->postJson('/api/chat/1/like')->assertUnauthorized();
        $this->postJson('/api/chat/1/like')->assertUnauthorized();
        $this->postJson('/api/chat/1/like/off')->assertUnauthorized();
    }

    /** The poll asks for what is newer and is handed that and nothing else. */
    public function test_the_poll_is_handed_only_what_is_newer(): void
    {
        $colleague = $this->subUser();
        $first = $this->api()->postJson('/api/chat', ['body' => 'ένα'])->json('message.id');

        $this->assertSame([], $this->words($this->api()->getJson("/api/chat?after={$first}")->json()));

        $this->apiAs($colleague)->postJson('/api/chat', ['body' => 'δύο'])->assertCreated();

        $answer = $this->api()->getJson("/api/chat?after={$first}")->assertOk()->json();
        $this->assertSame(['δύο'], $this->words($answer));
        $this->assertSame(1, $answer['unread']);
    }

    /** Reading back: the page before the oldest on screen. */
    public function test_older_messages_are_read_one_page_at_a_time(): void
    {
        $this->subUser();
        for ($i = 1; $i <= ChatService::PAGE + 5; $i++) {
            $this->api()->postJson('/api/chat', ['body' => "μήνυμα {$i}"])->assertCreated();
        }

        $first = $this->api()->getJson('/api/chat')->assertOk()->json();
        $this->assertCount(ChatService::PAGE, $first['messages']);
        $this->assertSame('μήνυμα 6', $first['messages'][0]['body']);

        $older = $this->api()->getJson('/api/chat?before='.$first['messages'][0]['id'])->assertOk()->json();
        $this->assertSame(['μήνυμα 1', 'μήνυμα 2', 'μήνυμα 3', 'μήνυμα 4', 'μήνυμα 5'], $this->words($older));
    }

    /** The unread figure moves with what the other person says, and clears on reading. */
    public function test_the_unread_figure_counts_the_others_and_clears_when_read(): void
    {
        $colleague = $this->subUser();
        $this->apiAs($colleague)->postJson('/api/chat', ['body' => 'ένα'])->assertCreated();
        $newest = $this->apiAs($colleague)->postJson('/api/chat', ['body' => 'δύο'])->json('message.id');

        $this->assertSame(2, $this->api()->getJson('/api/chat')->json('unread'));
        // The one who wrote them is behind on nothing.
        $this->assertSame(0, $this->apiAs($colleague)->getJson('/api/chat')->json('unread'));

        $this->api()->postJson('/api/chat/seen', ['id' => $newest])->assertOk()->assertJson(['unread' => 0]);
        $this->assertSame(0, $this->api()->getJson('/api/chat')->json('unread'));
    }

    /**
     * A reply answers one message in particular [331] and is handed back with
     * the quote on it — the browser draws it without asking for anything else.
     */
    public function test_a_message_may_answer_another(): void
    {
        $colleague = $this->subUser();
        $asked = $this->apiAs($colleague)->postJson('/api/chat', ['body' => 'Το κλουβί 3 είναι ελεύθερο;'])
            ->json('message.id');

        $this->api()->postJson('/api/chat', ['body' => 'Ναι, εντάξει', 'reply_to' => $asked])->assertCreated()
            ->assertJsonPath('message.reply_to_id', $asked)
            ->assertJsonPath('message.reply_to_author', $colleague->name)
            ->assertJsonPath('message.reply_to_excerpt', 'Το κλουβί 3 είναι ελεύθερο;');

        // And the poll hands the same thing over to the other browser.
        $this->assertSame($asked, $this->apiAs($colleague)->getJson("/api/chat?after={$asked}")
            ->assertOk()->json('messages.0.reply_to_id'));
    }

    /**
     * Another practice's message cannot be quoted: it is not in this room, so
     * what was written is sent as an ordinary message. Nothing of theirs comes
     * back either way — which is the point of keeping the quote by the pair
     * (clinic, id) and not by the id alone.
     */
    public function test_a_reply_cannot_quote_another_practices_message(): void
    {
        $this->subUser();
        $other = $this->otherClinic();
        $this->subUser($other, 'nurse2@example.com');
        $theirs = $this->apiAs($other)->postJson('/api/chat', ['body' => 'δικό τους'])->json('message.id');

        $this->api()->postJson('/api/chat', ['body' => 'τι;', 'reply_to' => $theirs])->assertCreated()
            ->assertJsonPath('message.reply_to_id', null)
            ->assertJsonPath('message.reply_to_author', null)
            ->assertJsonPath('message.reply_to_excerpt', null);
    }

    /**
     * A like over the API [332]: both of a clinic's people may give one, the
     * press is the same press however many times it is made, it is taken back
     * by whoever gave it, and every read of the room carries the likes of the
     * window the browser says it is drawing.
     */
    public function test_a_message_is_liked_by_both_and_rides_every_read(): void
    {
        $colleague = $this->subUser();
        $id = $this->api()->postJson('/api/chat', ['body' => 'Το κλουβί 3 είναι ελεύθερο'])->json('message.id');

        $this->api()->postJson("/api/chat/{$id}/like")->assertOk()
            ->assertJsonPath('likes.0.person_name', $this->user->name)
            ->assertJsonCount(1, 'likes');
        // Pressed twice: still one like, and still the same one.
        $this->api()->postJson("/api/chat/{$id}/like")->assertOk()->assertJsonCount(1, 'likes');
        $this->apiAs($colleague)->postJson("/api/chat/{$id}/like")->assertOk()->assertJsonCount(2, 'likes');

        // The colleague's own read: the two likes on the message it is drawing.
        $answer = $this->apiAs($colleague)->getJson("/api/chat?likes_from={$id}")->assertOk()->json();
        $this->assertSame([$id, $id], array_column($answer['likes'], 'message_id'));
        $this->assertSame([$this->user->name, $colleague->name], array_column($answer['likes'], 'person_name'));

        // And taken back by the one who gave it, the other's left standing.
        $this->api()->postJson("/api/chat/{$id}/like/off")->assertOk()
            ->assertJsonCount(1, 'likes')
            ->assertJsonPath('likes.0.person_name', $colleague->name);
        $this->assertCount(1, $this->api()->getJson('/api/chat')->assertOk()->json('likes'));
    }

    /** Another practice's message cannot be liked, and neither can a message that is none. */
    public function test_a_like_reaches_no_other_practices_message(): void
    {
        $this->subUser();
        $id = $this->api()->postJson('/api/chat', ['body' => 'δικό μας'])->json('message.id');

        $other = $this->otherClinic();
        $this->subUser($other, 'nurse2@example.com');
        $this->apiAs($other)->postJson("/api/chat/{$id}/like")->assertNotFound();
        $this->apiAs($other)->postJson("/api/chat/{$id}/like/off")->assertNotFound();

        // Nothing of theirs reached it, and an id that is no message is a 404.
        $this->assertSame([], $this->api()->getJson('/api/chat')->json('likes'));
        $this->api()->postJson('/api/chat/999999/like')->assertNotFound();
    }

    /** An empty message and one too long are refused, in words naming the limit. */
    public function test_an_empty_or_over_long_message_is_refused(): void
    {
        $this->subUser();

        $this->api()->postJson('/api/chat', ['body' => '   '])->assertStatus(422)
            ->assertJsonPath('errors.0', 'Write something first.');
        $this->api()->postJson('/api/chat', ['body' => str_repeat('α', ChatService::MAX_LENGTH + 1)])
            ->assertStatus(422)
            ->assertJsonPath('errors.0', 'A message can be at most '.ChatService::MAX_LENGTH.' characters.');

        $this->assertSame([], $this->words($this->api()->getJson('/api/chat')->json()));
    }

    /** What was said goes on saying who said it after they have gone. */
    public function test_a_removed_colleagues_messages_keep_their_name(): void
    {
        $colleague = $this->subUser();
        $this->apiAs($colleague)->postJson('/api/chat', ['body' => 'Το ραντεβού άλλαξε'])->assertCreated();

        $this->api()->deleteJson("/api/user/people/{$colleague->id}")->assertOk();

        $message = $this->api()->getJson('/api/chat')->assertOk()->json('messages.0');
        $this->assertNull($message['author_id']);
        $this->assertSame($colleague->name, $message['author_name']);
        $this->assertSame('Το ραντεβού άλλαξε', $message['body']);
    }
}
