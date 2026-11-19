<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Exceptions\RecordException;
use App\Http\Controllers\Api\ForumController;
use App\Models\User;
use App\Services\ForumService;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The forum's controller [334], with the service mocked: that it is thin —
 * the signed-in row and what was typed are handed over and nothing else is
 * decided here — and the one thing it does decide, that nobody writes from
 * inside an account they are only looking at.
 */
class ForumControllerTest extends TestCase
{
    /** @var MockInterface&ForumService */
    private MockInterface $forum;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->forum = Mockery::mock(ForumService::class);
        $this->user = new User;
        $this->user->id = 42;
    }

    /** A request by the signed-in user, with a session that may say who is really there. */
    private function by(array $body = [], array $session = [], array $query = []): Request
    {
        $request = Request::create('/api/forum', 'POST', $body);
        $request->query->replace($query);
        $request->setUserResolver(fn () => $this->user);
        $store = new Store('test', new ArraySessionHandler(10));
        $store->put($session);
        $request->setLaravelSession($store);

        return $request;
    }

    public function test_the_boards_and_a_board_are_the_services_answers(): void
    {
        // The language is the request's own, as SetLocale left it [335].
        app()->setLocale('it');
        $this->forum->shouldReceive('boards')->once()->with('it')->andReturn([['slug' => 'welcome']]);
        $this->assertSame(['boards' => [['slug' => 'welcome']]], (new ForumController)->index($this->forum)->getData(true));

        $this->forum->shouldReceive('board')->once()->with($this->user, 'usage', 'it', '2')->andReturn(['page' => 2]);
        $this->assertSame(['page' => 2],
            (new ForumController)->board('usage', $this->by(query: ['page' => '2']), $this->forum)->getData(true));
    }

    /** The author is the session's: the body's own «author» goes nowhere. */
    public function test_a_post_is_written_by_whoever_is_signed_in(): void
    {
        $this->forum->shouldReceive('write')->once()->with($this->user, 'usage', 'en', 'Τίτλος', 'Κείμενο')->andReturn(['id' => 7]);

        $response = (new ForumController)->store('usage',
            $this->by(['title' => 'Τίτλος', 'body' => 'Κείμενο', 'author_id' => 1, 'clinic_name' => 'Άλλη', 'lang' => 'el']), $this->forum);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(['post' => ['id' => 7]], $response->getData(true));
    }

    public function test_a_reply_and_the_two_ways_of_a_vote(): void
    {
        $this->forum->shouldReceive('reply')->once()->with($this->user, '7', 'Ναι')->andReturn(['post' => [], 'replies' => []]);
        $this->assertSame(201, (new ForumController)->reply('7', $this->by(['body' => 'Ναι']), $this->forum)->getStatusCode());

        $this->forum->shouldReceive('setVote')->once()->with($this->user, '7', true)->andReturn(['votes_count' => 1]);
        $this->forum->shouldReceive('setVote')->once()->with($this->user, '7', false)->andReturn(['votes_count' => 0]);
        $this->assertSame(['post' => ['votes_count' => 1]], (new ForumController)->vote('7', $this->by(), $this->forum)->getData(true));
        $this->assertSame(['post' => ['votes_count' => 0]], (new ForumController)->unvote('7', $this->by(), $this->forum)->getData(true));
    }

    public function test_the_deletes(): void
    {
        $this->forum->shouldReceive('deletePost')->once()->with($this->user, '7');
        $this->assertSame(['deleted' => true], (new ForumController)->destroy('7', $this->by(), $this->forum)->getData(true));

        $this->forum->shouldReceive('deleteReply')->once()->with($this->user, '3')->andReturn(['post' => [], 'replies' => []]);
        $this->assertSame(['post' => [], 'replies' => []],
            (new ForumController)->destroyReply('3', $this->by(), $this->forum)->getData(true));
    }

    /**
     * An administrator looking at an account from the panel is signed in as
     * that account: every write is refused before the service is asked, and
     * reading goes on as it would for the clinic.
     */
    public function test_nothing_is_written_from_inside_somebody_elses_account(): void
    {
        $this->forum->shouldNotReceive('write');
        $this->forum->shouldNotReceive('reply');
        $this->forum->shouldNotReceive('setVote');
        $this->forum->shouldNotReceive('deletePost');
        $this->forum->shouldNotReceive('deleteReply');
        $viewing = ['impersonator_id' => 1];
        $controller = new ForumController;

        foreach ([
            fn () => $controller->store('usage', $this->by(['title' => 'Τ', 'body' => 'Κ'], $viewing), $this->forum),
            fn () => $controller->reply('7', $this->by(['body' => 'Κ'], $viewing), $this->forum),
            fn () => $controller->vote('7', $this->by([], $viewing), $this->forum),
            fn () => $controller->unvote('7', $this->by([], $viewing), $this->forum),
            fn () => $controller->destroy('7', $this->by([], $viewing), $this->forum),
            fn () => $controller->destroyReply('3', $this->by([], $viewing), $this->forum),
        ] as $write) {
            try {
                $write();
                $this->fail('Wrote to the forum from inside another account.');
            } catch (RecordException $e) {
                $this->assertSame(403, $e->status);
            }
        }

        $this->forum->shouldReceive('post')->once()->with($this->user, '7')->andReturn(['post' => [], 'replies' => []]);
        $this->assertSame(200, $controller->show('7', $this->by([], $viewing), $this->forum)->getStatusCode());
    }
}
