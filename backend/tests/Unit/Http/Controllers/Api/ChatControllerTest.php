<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Http\Controllers\Api\ChatController;
use App\Models\User;
use App\Services\ChatService;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

/**
 * The chat controller's whole job: hand the service what the address and the
 * body carry, and hand back what it answers.
 *
 * What is checked here is what it does **not** do — it reads no clinic and no
 * author out of the request. Both are the signed-in row's, so a body naming
 * an author of its own is simply a body with a spare key in it.
 */
class ChatControllerTest extends TestCase
{
    private function by(User $user, array $query = [], array $body = []): Request
    {
        $request = Request::create('/api/chat', $body === [] ? 'GET' : 'POST', $query + $body);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function person(): User
    {
        $user = new User(['name' => 'Δημήτρης']);
        $user->id = 1;

        return $user;
    }

    /**
     * The three things the address may say are passed straight through — and
     * the likes are asked for with the window the browser named **and** the
     * messages going back to it [332].
     */
    public function test_the_read_passes_after_and_before_to_the_service(): void
    {
        $user = $this->person();
        $messages = [(object) ['id' => 8]];
        $chat = Mockery::mock(ChatService::class);
        $chat->shouldReceive('messages')->once()->with('7', null)->andReturn($messages);
        $chat->shouldReceive('likes')->once()->with('5', $messages)->andReturn([]);
        $chat->shouldReceive('unread')->once()->with($user)->andReturn(3);

        $answer = (new ChatController)
            ->index($this->by($user, ['after' => '7', 'likes_from' => '5']), $chat)->getData(true);

        $this->assertSame(['messages', 'likes', 'unread'], array_keys($answer));
        $this->assertSame(3, $answer['unread']);
    }

    /**
     * A message is sent as the signed-in person and nothing else: whatever
     * else the body holds is never looked at.
     */
    public function test_a_message_is_sent_as_the_signed_in_person_alone(): void
    {
        $user = $this->person();
        $chat = Mockery::mock(ChatService::class);
        // The body's own `author_id` and `user_id` are not arguments of anything.
        $chat->shouldReceive('send')->once()->with($user, 'Γεια', null)->andReturn((object) ['id' => 4]);

        $response = (new ChatController)->store(
            $this->by($user, [], ['body' => 'Γεια', 'author_id' => 99, 'user_id' => 42]), $chat);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(['message' => ['id' => 4]], $response->getData(true));
    }

    /**
     * What the message answers is the third thing the body may carry [331] —
     * and the only one, with the words, that is read at all. Which room that
     * id has to be in is the service's to settle.
     */
    public function test_what_a_message_answers_is_passed_through(): void
    {
        $user = $this->person();
        $chat = Mockery::mock(ChatService::class);
        $chat->shouldReceive('send')->once()->with($user, 'Ναι, εντάξει', '41')->andReturn((object) ['id' => 42]);

        $response = (new ChatController)->store(
            $this->by($user, [], ['body' => 'Ναι, εντάξει', 'reply_to' => '41']), $chat);

        $this->assertSame(201, $response->getStatusCode());
    }

    /**
     * A like and taking it back are **two addresses** [332] and the same
     * service call with the one argument turned over: which way the press goes
     * is the browser's to say, so nothing here or below works it out.
     */
    public function test_a_like_and_taking_it_back_are_the_two_ways_of_one_call(): void
    {
        $user = $this->person();
        $likes = [['message_id' => 8, 'person_id' => 1, 'person_name' => 'Δημήτρης']];
        $chat = Mockery::mock(ChatService::class);
        $chat->shouldReceive('setLike')->once()->with($user, '8', true)->andReturn($likes);
        $chat->shouldReceive('setLike')->once()->with($user, '8', false)->andReturn([]);

        $this->assertSame(['likes' => $likes],
            (new ChatController)->like('8', $this->by($user, [], ['x' => 1]), $chat)->getData(true));
        $this->assertSame(['likes' => []],
            (new ChatController)->unlike('8', $this->by($user, [], ['x' => 1]), $chat)->getData(true));
    }

    /** And where the reader has got to is their own, with the figure back. */
    public function test_marking_read_answers_with_what_is_left(): void
    {
        $user = $this->person();
        $chat = Mockery::mock(ChatService::class);
        $chat->shouldReceive('seen')->once()->with($user, '12')->andReturn(0);

        $this->assertSame(['unread' => 0],
            (new ChatController)->seen($this->by($user, [], ['id' => '12']), $chat)->getData(true));
    }
}
