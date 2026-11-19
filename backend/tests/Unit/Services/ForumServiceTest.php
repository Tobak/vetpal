<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\ForumRepository;
use App\Services\ForumService;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\ReadsDictionaries;
use Tests\TestCase;

/**
 * The forum's rules [334], with no database: who a post is signed by, what
 * may be written, who may delete, what may be voted for — and what a reader
 * is **not** handed.
 */
class ForumServiceTest extends TestCase
{
    use ReadsDictionaries;

    /** @var MockInterface&ForumRepository */
    private MockInterface $forum;

    private ForumService $service;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->forum = Mockery::mock(ForumRepository::class);
        $this->service = new ForumService($this->forum);
    }

    private function person(int $id, string $name = 'Μαρία Παπαδοπούλου', ?string $clinic = 'Κλινική Άλφα', bool $admin = false): User
    {
        $user = new User;
        $user->id = $id;
        $user->name = $name;
        $user->clinic_name = $clinic;
        $user->is_admin = $admin;

        return $user;
    }

    private function row(array $over = []): object
    {
        return (object) ($over + ['id' => 7, 'board' => 'ideas', 'author_id' => 42, 'author_name' => 'Μαρία Παπαδοπούλου',
            'clinic_name' => 'Κλινική Άλφα', 'staff' => 0, 'title' => 'Ιδέα', 'body' => 'Κείμενο',
            'replies_count' => 0, 'votes_count' => 0, 'voted' => 0,
            'last_activity_at' => '2026-11-19 09:00:00', 'created_at' => '2026-11-19 09:00:00']);
    }

    /** The five boards, in order, the ideas last — and counted where anybody has written. */
    public function test_the_boards_are_listed_in_order_with_their_counts(): void
    {
        $this->forum->shouldReceive('boards')->once()->with('el')->andReturn([
            'usage' => (object) ['posts' => 3, 'last_activity_at' => '2026-11-19 10:00:00'],
        ]);

        $boards = $this->service->boards('el');

        $this->assertSame(['welcome', 'usage', 'tips', 'other', 'ideas'], array_column($boards, 'slug'));
        $this->assertSame([0, 3, 0, 0, 0], array_column($boards, 'posts'));
        $this->assertTrue(end($boards)['ideas']);
        $this->assertSame([false, false, false, false, true], array_column($boards, 'ideas'));
    }

    /**
     * A board is named by the server in English and drawn through the
     * browser's dictionaries, as a table's label is — so a board added here
     * and not there is a Greek practice reading one English line in its
     * forum, and nothing else would fail.
     */
    public function test_every_board_is_named_in_every_language(): void
    {
        foreach (['el', 'es', 'it'] as $lang) {
            $keys = $this->dictionary($lang);
            foreach (ForumService::BOARDS as $slug => $board) {
                $this->assertArrayHasKey($board['name'], $keys, "lang-$lang.ts has no name for the board «{$slug}»");
                $this->assertArrayHasKey($board['about'], $keys, "lang-$lang.ts has no line for the board «{$slug}»");
            }
        }
    }

    /** Signed by the account's name and the practice's own — both the session's. */
    public function test_a_post_is_signed_by_the_person_and_their_practice(): void
    {
        $this->forum->shouldReceive('addPost')->once()
            ->with('usage', 'el', ['id' => 42, 'name' => 'Μαρία Παπαδοπούλου', 'clinic' => 'Κλινική Άλφα', 'staff' => false],
                'Πώς τυπώνω μια συνταγή;', "Δεν βρίσκω\nτο κουμπί.", Mockery::type('string'))
            ->andReturn(7);
        $this->forum->shouldReceive('find')->once()->with(7, 42)->andReturn($this->row(['board' => 'usage']));

        // The title is put on one line; the body keeps its own.
        $post = $this->service->write($this->person(42), 'usage', 'el', "  Πώς τυπώνω\n μια   συνταγή;  ", "  Δεν βρίσκω\nτο κουμπί.  ");

        $this->assertTrue($post['mine']);
        $this->assertTrue($post['can_delete']);
        // No account's id leaves: the reader is told what it means and no more.
        $this->assertArrayNotHasKey('author_id', $post);
    }

    /** An administrator has no practice, and writes as VetPal. */
    public function test_an_administrator_writes_as_vetpal(): void
    {
        $this->forum->shouldReceive('addPost')->once()
            // Signed by the role, which the browser translates — not by the account's own name [339].
            ->with('welcome', 'it', ['id' => 1, 'name' => 'Administrator', 'clinic' => 'VetPal', 'staff' => true],
                'Καλώς ήρθατε', 'Γεια σας.', Mockery::type('string'))
            ->andReturn(8);
        $this->forum->shouldReceive('find')->once()->andReturn($this->row(['id' => 8, 'author_id' => 1, 'staff' => 1]));

        $this->assertTrue($this->service->write($this->person(1, 'Διαχειριστής', null, true), 'welcome', 'it', 'Καλώς ήρθατε', 'Γεια σας.')['staff']);
    }

    public function test_what_is_empty_or_too_long_is_refused_before_anything_is_written(): void
    {
        $this->forum->shouldNotReceive('addPost');
        $who = $this->person(42);

        foreach ([
            ['', 'κείμενο', 'Give it a title first.'],
            ["  \n ", 'κείμενο', 'Give it a title first.'],
            [['an array'], 'κείμενο', 'Give it a title first.'],
            ['τίτλος', '   ', 'Write something first.'],
            // Counted in characters: 150 Greek letters are a title, 151 are not.
            [str_repeat('α', 151), 'κείμενο', 'A title can be at most 150 characters.'],
            ['τίτλος', str_repeat('α', 5001), 'A post can be at most 5000 characters.'],
        ] as [$title, $body, $said]) {
            try {
                $this->service->write($who, 'usage', 'el', $title, $body);
                $this->fail("Not refused: $said");
            } catch (RecordException $e) {
                $this->assertSame($said, $e->getMessage());
                $this->assertSame(422, $e->status);
            }
        }
    }

    public function test_a_title_of_exactly_the_length_is_taken(): void
    {
        $this->forum->shouldReceive('addPost')->once()->andReturn(7);
        $this->forum->shouldReceive('find')->once()->andReturn($this->row());

        $this->service->write($this->person(42), 'usage', 'el', str_repeat('α', 150), 'κείμενο');
        $this->addToAssertionCount(1);
    }

    public function test_a_board_that_is_not_ours_is_not_found(): void
    {
        $this->forum->shouldNotReceive('addPost');
        $this->forum->shouldNotReceive('posts');

        foreach ([fn () => $this->service->write($this->person(42), 'nonsense', 'el', 'τίτλος', 'κείμενο'),
            fn () => $this->service->board($this->person(42), 'nonsense', 'el')] as $ask) {
            try {
                $ask();
                $this->fail('Found a board that is not there.');
            } catch (RecordException $e) {
                $this->assertSame(404, $e->status);
            }
        }
    }

    /** A page that is not a page is the first; the ideas are asked for by votes. */
    public function test_a_board_is_paged_and_the_ideas_are_read_by_votes(): void
    {
        $this->forum->shouldReceive('posts')->once()->with('ideas', 'el', true, 42, 20, 40)->andReturn([$this->row()]);
        $this->forum->shouldReceive('count')->once()->with('ideas', 'el')->andReturn(41);
        $page = $this->service->board($this->person(42), 'ideas', 'el', '3');
        $this->assertSame(3, $page['page']);
        $this->assertSame(41, $page['total']);
        $this->assertTrue($page['board']['ideas']);

        // A language that is not one of ours is English, as SetLocale answers it.
        $this->forum->shouldReceive('posts')->once()->with('usage', 'en', false, 42, 20, 0)->andReturn([]);
        $this->forum->shouldReceive('count')->once()->with('usage', 'en')->andReturn(0);
        $this->assertSame(1, $this->service->board($this->person(42), 'usage', "el' OR 1=1", "1' OR 1=1")['page']);
    }

    /** Its author's delete names its author; an administrator's names nobody. */
    public function test_who_may_delete_a_post(): void
    {
        $this->forum->shouldReceive('find')->andReturn($this->row());

        $this->forum->shouldReceive('deletePost')->once()->with(7, 42)->andReturn(true);
        $this->service->deletePost($this->person(42), '7');

        $this->forum->shouldReceive('deletePost')->once()->with(7, null)->andReturn(true);
        $this->service->deletePost($this->person(1, 'Διαχειριστής', null, true), 7);

        // Somebody else's: the statement deletes nothing, and that is a 403.
        $this->forum->shouldReceive('deletePost')->once()->with(7, 99)->andReturn(false);
        try {
            $this->service->deletePost($this->person(99), 7);
            $this->fail('Deleted somebody else\'s post.');
        } catch (RecordException $e) {
            $this->assertSame(403, $e->status);
            $this->assertSame('Only whoever wrote it can delete it.', $e->getMessage());
        }
    }

    /** What a reader may do with a row that is not theirs is said, not left to be guessed. */
    public function test_a_reader_is_told_what_is_theirs_and_what_they_may_delete(): void
    {
        $this->forum->shouldReceive('find')->andReturn($this->row());
        $this->forum->shouldReceive('replies')->andReturn([
            (object) ['id' => 3, 'post_id' => 7, 'author_id' => 99, 'author_name' => 'Πέτρος', 'clinic_name' => 'Κλινική Βήτα',
                'staff' => 0, 'body' => 'Ναι', 'created_at' => '2026-11-19 09:30:00'],
        ]);

        $read = $this->service->post($this->person(99), 7);
        $this->assertFalse($read['post']['mine']);
        $this->assertFalse($read['post']['can_delete']);
        $this->assertTrue($read['replies'][0]['mine']);
        $this->assertArrayNotHasKey('author_id', $read['replies'][0]);

        $asAdmin = $this->service->post($this->person(1, 'Διαχειριστής', null, true), 7);
        $this->assertFalse($asAdmin['post']['mine']);
        $this->assertTrue($asAdmin['post']['can_delete']);
        $this->assertTrue($asAdmin['replies'][0]['can_delete']);
    }

    /** Only an idea is voted for; which way is the caller's to say. */
    public function test_only_an_idea_is_voted_for(): void
    {
        $this->forum->shouldReceive('find')->with(7, 42)->andReturn($this->row());
        $this->forum->shouldReceive('vote')->once()->with(7, 42, Mockery::type('string'));
        $this->forum->shouldReceive('unvote')->once()->with(7, 42);
        $this->service->setVote($this->person(42), 7, true);
        $this->service->setVote($this->person(42), 7, false);

        $this->forum->shouldReceive('find')->with(8, 42)->andReturn($this->row(['id' => 8, 'board' => 'usage']));
        try {
            $this->service->setVote($this->person(42), 8, true);
            $this->fail('Voted for a post that is not an idea.');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
    }

    /** An id that is not one of ours never reaches the repository. */
    public function test_a_nonsense_id_is_not_found(): void
    {
        $this->forum->shouldNotReceive('find');
        $this->forum->shouldNotReceive('findReply');

        foreach (['abc', '0', '-3', '7 OR 1=1', null, ['7']] as $id) {
            foreach ([fn () => $this->service->post($this->person(42), $id),
                fn () => $this->service->deleteReply($this->person(42), $id)] as $ask) {
                try {
                    $ask();
                    $this->fail('Found a post by a nonsense id.');
                } catch (RecordException $e) {
                    $this->assertSame(404, $e->status);
                }
            }
        }
    }
}
