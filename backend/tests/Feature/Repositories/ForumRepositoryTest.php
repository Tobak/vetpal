<?php

namespace Tests\Feature\Repositories;

use App\Models\User;
use App\Repositories\ForumRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The forum's rows against a real database [334]: the three figures a post
 * carries are what its lists are sorted by, so what is tested is that each
 * moves **only** when the row it counts really came or went.
 */
class ForumRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private ForumRepository $forum;

    private User $maria;

    private User $petros;

    protected function setUp(): void
    {
        parent::setUp();
        $this->forum = new ForumRepository;
        $this->maria = User::factory()->create(['email' => 'maria@example.com']);
        $this->petros = User::factory()->create(['email' => 'petros@example.com']);
    }

    /** @return array{id: int, name: string, clinic: string, staff: bool} */
    private function by(User $who): array
    {
        return ['id' => (int) $who->id, 'name' => (string) $who->name, 'clinic' => 'Κλινική', 'staff' => false];
    }

    private function wrote(string $board = 'ideas', string $at = '2026-11-19 09:00:00', string $title = 'Ιδέα', string $lang = 'el'): int
    {
        return $this->forum->addPost($board, $lang, $this->by($this->maria), $title, 'Κείμενο', $at);
    }

    /** One vote a person, however often it is pressed — and the figure with it. */
    public function test_a_vote_counts_once_and_comes_back_off_once(): void
    {
        $id = $this->wrote();

        $this->forum->vote($id, (int) $this->petros->id, '2026-11-19 09:01:00');
        $this->forum->vote($id, (int) $this->petros->id, '2026-11-19 09:02:00');
        $this->forum->vote($id, (int) $this->maria->id, '2026-11-19 09:03:00');
        $this->assertSame(2, (int) $this->forum->find($id, (int) $this->petros->id)->votes_count);
        $this->assertSame(2, DB::table('forum_votes')->count());

        $this->forum->unvote($id, (int) $this->petros->id);
        $this->forum->unvote($id, (int) $this->petros->id);
        $this->assertSame(1, (int) $this->forum->find($id, (int) $this->petros->id)->votes_count);
    }

    /** A post or a reply is having written; somebody else's is not. */
    public function test_has_written_by_a_post_or_a_reply(): void
    {
        $this->assertFalse($this->forum->hasWritten((int) $this->petros->id));
        $id = $this->wrote();
        $this->assertTrue($this->forum->hasWritten((int) $this->maria->id));
        $this->assertFalse($this->forum->hasWritten((int) $this->petros->id));

        $this->forum->addReply($id, $this->by($this->petros), 'Γεια σας', '2026-11-19 09:05:00');
        $this->assertTrue($this->forum->hasWritten((int) $this->petros->id));
    }

    /** `voted` is the reader's own, and nobody else's. */
    public function test_voted_is_said_per_reader(): void
    {
        $id = $this->wrote();
        $this->forum->vote($id, (int) $this->petros->id, '2026-11-19 09:01:00');

        $this->assertSame(1, (int) $this->forum->find($id, (int) $this->petros->id)->voted);
        $this->assertSame(0, (int) $this->forum->find($id, (int) $this->maria->id)->voted);
    }

    /** The ideas by their votes; a board by what was last touched. */
    public function test_the_two_orders(): void
    {
        $first = $this->wrote('ideas', '2026-11-19 09:00:00', 'πρώτη');
        $second = $this->wrote('ideas', '2026-11-19 10:00:00', 'δεύτερη');
        $this->forum->vote($first, (int) $this->petros->id, '2026-11-19 11:00:00');
        $this->assertSame(['πρώτη', 'δεύτερη'],
            array_column($this->forum->posts('ideas', 'el', true, (int) $this->maria->id, 20, 0), 'title'));

        $old = $this->wrote('usage', '2026-11-19 09:00:00', 'παλιά');
        $this->wrote('usage', '2026-11-19 10:00:00', 'νέα');
        $this->assertSame(['νέα', 'παλιά'],
            array_column($this->forum->posts('usage', 'el', false, (int) $this->maria->id, 20, 0), 'title'));
        // A reply lifts its post to the head of the board.
        $this->forum->addReply($old, $this->by($this->petros), 'Απάντηση', '2026-11-19 11:00:00');
        $this->assertSame(['παλιά', 'νέα'],
            array_column($this->forum->posts('usage', 'el', false, (int) $this->maria->id, 20, 0), 'title'));
    }

    /** A reply is counted as it comes and as it goes, and only its author's delete takes it. */
    public function test_replies_are_counted_and_deleted_by_their_author_only(): void
    {
        $id = $this->wrote('usage');
        $reply = $this->forum->addReply($id, $this->by($this->petros), 'Απάντηση', '2026-11-19 09:30:00');
        $this->assertSame(1, (int) $this->forum->find($id, 0)->replies_count);

        $this->assertFalse($this->forum->deleteReply($reply, $id, (int) $this->maria->id));
        $this->assertSame(1, (int) $this->forum->find($id, 0)->replies_count);

        $this->assertTrue($this->forum->deleteReply($reply, $id, (int) $this->petros->id));
        $this->assertSame(0, (int) $this->forum->find($id, 0)->replies_count);
    }

    /** A post goes with everything under it; somebody else's delete takes nothing. */
    public function test_a_post_takes_its_replies_and_votes_with_it(): void
    {
        $id = $this->wrote();
        $this->forum->addReply($id, $this->by($this->petros), 'Απάντηση', '2026-11-19 09:30:00');
        $this->forum->vote($id, (int) $this->petros->id, '2026-11-19 09:31:00');

        $this->assertFalse($this->forum->deletePost($id, (int) $this->petros->id));
        $this->assertTrue($this->forum->deletePost($id, null)); // an administrator names nobody
        $this->assertSame(0, DB::table('forum_replies')->count());
        $this->assertSame(0, DB::table('forum_votes')->count());
    }

    /** What was said and voted outlives the account: the link is cleared, the names and the figure stay. */
    public function test_a_post_and_a_vote_outlive_their_account(): void
    {
        $id = $this->wrote();
        $this->forum->vote($id, (int) $this->petros->id, '2026-11-19 09:31:00');
        $name = (string) $this->maria->name;

        $this->maria->delete();
        $this->petros->delete();

        $post = $this->forum->find($id, 0);
        $this->assertNull($post->author_id);
        $this->assertSame($name, $post->author_name);
        $this->assertSame(1, (int) $post->votes_count);
    }

    /** Each language is a forum of its own [335]: its lists, its counts. */
    public function test_a_language_reads_its_own_posts_only(): void
    {
        $this->wrote('usage', '2026-11-19 09:00:00', 'Ελληνικά', 'el');
        $this->wrote('usage', '2026-11-19 10:00:00', 'Italiano', 'it');

        $this->assertSame(['Ελληνικά'], array_column($this->forum->posts('usage', 'el', false, 0, 20, 0), 'title'));
        $this->assertSame(['Italiano'], array_column($this->forum->posts('usage', 'it', false, 0, 20, 0), 'title'));
        $this->assertSame([], $this->forum->posts('usage', 'es', false, 0, 20, 0));
        $this->assertSame(1, $this->forum->count('usage', 'it'));
        $this->assertSame('2026-11-19 09:00:00', (string) $this->forum->boards('el')['usage']->last_activity_at);
        $this->assertSame([], $this->forum->boards('en'));
    }

    public function test_the_boards_are_counted(): void
    {
        $this->wrote('usage', '2026-11-19 09:00:00');
        $this->wrote('usage', '2026-11-19 10:00:00');
        $this->wrote('ideas', '2026-11-19 08:00:00');

        $boards = $this->forum->boards('el');
        $this->assertSame(2, (int) $boards['usage']->posts);
        $this->assertSame('2026-11-19 10:00:00', (string) $boards['usage']->last_activity_at);
        $this->assertSame(1, (int) $boards['ideas']->posts);
        $this->assertArrayNotHasKey('welcome', $boards);
    }
}
