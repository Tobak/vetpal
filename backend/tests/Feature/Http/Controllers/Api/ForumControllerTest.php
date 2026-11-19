<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The forum over the API [334].
 *
 * **The doors first**, and here they open the other way from everything else
 * in the app: the point of the forum is that another practice *does* read
 * what this one wrote. So what is checked is that every signed-in account of
 * the site reaches it, that nobody else does, and that what crosses is a
 * name, a practice's name and the words — never an account's id.
 *
 * Then what a browser does with it: list the boards, write, answer, vote,
 * delete.
 */
class ForumControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->seedClinic();
        $this->user->forceFill(['name' => 'Μαρία Παπαδοπούλου', 'clinic_name' => 'Κλινική Άλφα'])->save();
    }

    private function write(string $board = 'usage', string $title = 'Πώς τυπώνω μια συνταγή;'): int
    {
        return (int) $this->api()->postJson("/api/forum/boards/{$board}", ['title' => $title, 'body' => 'Δεν βρίσκω το κουμπί.'])
            ->assertCreated()->json('post.id');
    }

    public function test_the_boards_are_five_with_the_ideas_last(): void
    {
        $this->write();

        $boards = $this->api()->getJson('/api/forum')->assertOk()->json('boards');

        $this->assertSame(['welcome', 'usage', 'tips', 'other', 'ideas'], array_column($boards, 'slug'));
        $this->assertSame([0, 1, 0, 0, 0], array_column($boards, 'posts'));
        $this->assertSame('Ideas and requests', $boards[4]['name']);
        $this->assertTrue($boards[4]['ideas']);
    }

    /** Another practice reads it, with both names on it and no id of anybody's. */
    public function test_another_practice_reads_what_this_one_wrote(): void
    {
        $id = $this->write();
        $other = $this->otherClinic();

        $this->apiAs($other)->getJson('/api/forum/boards/usage')->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('posts.0.title', 'Πώς τυπώνω μια συνταγή;')
            ->assertJsonPath('posts.0.author_name', 'Μαρία Παπαδοπούλου')
            ->assertJsonPath('posts.0.clinic_name', 'Κλινική Άλφα')
            ->assertJsonPath('posts.0.mine', false)
            ->assertJsonPath('posts.0.can_delete', false)
            ->assertJsonMissingPath('posts.0.author_id');

        $this->apiAs($other)->postJson("/api/forum/posts/{$id}/replies", ['body' => 'Από την καρτέλα της συνταγής.'])
            ->assertCreated()
            ->assertJsonPath('post.replies_count', 1)
            ->assertJsonPath('replies.0.body', 'Από την καρτέλα της συνταγής.')
            ->assertJsonPath('replies.0.mine', true)
            ->assertJsonMissingPath('replies.0.author_id');

        // And the one who asked reads the answer.
        $this->api()->getJson("/api/forum/posts/{$id}")->assertOk()
            ->assertJsonPath('post.mine', true)
            ->assertJsonPath('replies.0.mine', false);
    }

    /** The author and the practice are the session's: the body cannot name another. */
    public function test_the_body_cannot_sign_a_post_as_somebody_else(): void
    {
        $this->api()->postJson('/api/forum/boards/usage', [
            'title' => 'Τίτλος', 'body' => 'Κείμενο',
            'author_name' => 'Κάποιος άλλος', 'clinic_name' => 'Άλλη κλινική', 'author_id' => 999, 'staff' => true,
            'votes_count' => 50,
        ])->assertCreated()
            ->assertJsonPath('post.author_name', 'Μαρία Παπαδοπούλου')
            ->assertJsonPath('post.clinic_name', 'Κλινική Άλφα')
            ->assertJsonPath('post.staff', false)
            ->assertJsonPath('post.votes_count', 0);
    }

    public function test_what_is_empty_or_too_long_is_refused(): void
    {
        $this->api()->postJson('/api/forum/boards/usage', ['title' => '  ', 'body' => 'Κείμενο'])
            ->assertUnprocessable()->assertJsonPath('message', 'Give it a title first.');
        $this->api()->postJson('/api/forum/boards/usage', ['title' => 'Τίτλος', 'body' => ''])
            ->assertUnprocessable()->assertJsonPath('message', 'Write something first.');
        $this->api()->postJson('/api/forum/boards/usage', ['title' => str_repeat('α', 151), 'body' => 'Κείμενο'])
            ->assertUnprocessable()->assertJsonPath('message', 'A title can be at most 150 characters.');

        $id = $this->write();
        $this->api()->postJson("/api/forum/posts/{$id}/replies", ['body' => str_repeat('α', 3001)])
            ->assertUnprocessable()->assertJsonPath('message', 'A reply can be at most 3000 characters.');
    }

    /** Text is kept as text: markup is stored and handed back as the characters typed. */
    public function test_markup_is_only_ever_characters(): void
    {
        $typed = '<script>alert(1)</script> <b>έντονα</b>';

        $this->api()->postJson('/api/forum/boards/other', ['title' => 'Τίτλος', 'body' => $typed])
            ->assertCreated()->assertJsonPath('post.body', $typed);
    }

    /** An idea is voted up once a person, and the list follows the votes. */
    public function test_ideas_are_voted_for_and_listed_by_votes(): void
    {
        $first = $this->write('ideas', 'Επαναλαμβανόμενα ραντεβού');
        $second = $this->write('ideas', 'Εξαγωγή σε Excel');
        $other = $this->otherClinic();

        $this->apiAs($other)->postJson("/api/forum/posts/{$first}/vote")->assertOk()
            ->assertJsonPath('post.votes_count', 1)->assertJsonPath('post.voted', true);
        // Pressed again: the same one vote.
        $this->apiAs($other)->postJson("/api/forum/posts/{$first}/vote")->assertOk()->assertJsonPath('post.votes_count', 1);

        $ideas = $this->api()->getJson('/api/forum/boards/ideas')->assertOk()->json('posts');
        $this->assertSame([$first, $second], array_column($ideas, 'id'));
        $this->assertFalse($ideas[0]['voted']); // the reader's own, and this reader has not

        $this->apiAs($other)->postJson("/api/forum/posts/{$first}/vote/off")->assertOk()
            ->assertJsonPath('post.votes_count', 0)->assertJsonPath('post.voted', false);
    }

    /** Only an idea has votes: anywhere else there is no such thing. */
    public function test_a_post_that_is_not_an_idea_is_not_voted_for(): void
    {
        $id = $this->write('usage');

        $this->api()->postJson("/api/forum/posts/{$id}/vote")->assertNotFound();
    }

    public function test_a_post_is_deleted_by_its_author_or_an_administrator_and_nobody_else(): void
    {
        $other = $this->otherClinic();
        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $admin->is_admin = true;
        $admin->save();

        $mine = $this->write();
        $this->apiAs($other)->deleteJson("/api/forum/posts/{$mine}")->assertForbidden()
            ->assertJsonPath('message', 'Only whoever wrote it can delete it.');
        $this->api()->deleteJson("/api/forum/posts/{$mine}")->assertOk()->assertExactJson(['deleted' => true]);
        $this->api()->getJson("/api/forum/posts/{$mine}")->assertNotFound();

        // An administrator sees the button on anybody's, and it works.
        $theirs = $this->write();
        $this->apiAs($admin)->getJson("/api/forum/posts/{$theirs}")->assertOk()
            ->assertJsonPath('post.mine', false)->assertJsonPath('post.can_delete', true);
        $this->apiAs($admin)->deleteJson("/api/forum/posts/{$theirs}")->assertOk();
        $this->api()->getJson('/api/forum/boards/usage')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_a_reply_is_deleted_by_the_same_rule(): void
    {
        $other = $this->otherClinic();
        $id = $this->write();
        $reply = $this->apiAs($other)->postJson("/api/forum/posts/{$id}/replies", ['body' => 'Απάντηση'])->json('replies.0.id');

        // The post's author is not the reply's.
        $this->api()->deleteJson("/api/forum/replies/{$reply}")->assertForbidden();
        $this->apiAs($other)->deleteJson("/api/forum/replies/{$reply}")->assertOk()
            ->assertJsonPath('post.replies_count', 0)->assertJsonPath('replies', []);
    }

    /** An administrator answers as VetPal, marked as ours. */
    public function test_an_administrator_writes_as_vetpal(): void
    {
        $admin = User::factory()->create(['email' => 'admin@example.com', 'name' => 'Διαχειριστής']);
        $admin->is_admin = true;
        $admin->save();
        $id = $this->write();

        $this->apiAs($admin)->postJson("/api/forum/posts/{$id}/replies", ['body' => 'Από την καρτέλα.'])->assertCreated()
            ->assertJsonPath('replies.0.clinic_name', 'VetPal')
            ->assertJsonPath('replies.0.staff', true);
    }

    /**
     * **A forum per language** [335]: what is written with the page in Greek
     * is in the Greek boards and in no other — the language selector is the
     * switch, and the body has no say. A post opened by its address is read
     * whatever language the reader's page is in.
     */
    public function test_each_language_is_a_forum_of_its_own(): void
    {
        $greek = (int) $this->api()->withHeader('X-Locale', 'el')
            ->postJson('/api/forum/boards/usage', ['title' => 'Ελληνικά', 'body' => 'Κείμενο', 'lang' => 'it'])
            ->assertCreated()->assertJsonPath('post.lang', 'el')->json('post.id');
        $this->api()->withHeader('X-Locale', 'it')
            ->postJson('/api/forum/boards/usage', ['title' => 'Italiano', 'body' => 'Testo'])
            ->assertCreated()->assertJsonPath('post.lang', 'it');

        $this->api()->withHeader('X-Locale', 'el')->getJson('/api/forum/boards/usage')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('posts.0.title', 'Ελληνικά');
        $this->api()->withHeader('X-Locale', 'it')->getJson('/api/forum/boards/usage')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('posts.0.title', 'Italiano');
        $this->api()->withHeader('X-Locale', 'es')->getJson('/api/forum/boards/usage')->assertOk()
            ->assertJsonPath('total', 0);
        $this->assertSame([0, 1, 0, 0, 0],
            array_column($this->api()->withHeader('X-Locale', 'it')->getJson('/api/forum')->json('boards'), 'posts'));

        // Its own address opens it from a Spanish page as well.
        $this->api()->withHeader('X-Locale', 'es')->getJson("/api/forum/posts/{$greek}")->assertOk()
            ->assertJsonPath('post.title', 'Ελληνικά');
    }

    /** A board or an id that is not one of ours is a 404 before any controller. */
    public function test_addresses_that_are_not_ours(): void
    {
        $this->api()->getJson('/api/forum/boards/nonsense')->assertNotFound();
        $this->api()->postJson('/api/forum/boards/nonsense', ['title' => 'Τ', 'body' => 'Κ'])->assertNotFound();
        $this->api()->getJson('/api/forum/posts/abc')->assertNotFound();
        $this->api()->getJson('/api/forum/posts/999999')->assertNotFound();
        $this->api()->deleteJson('/api/forum/replies/999999')->assertNotFound();
    }

    /** Signed in is the door: an owner on the portal and a stranger reach none of it. */
    public function test_the_forum_is_behind_the_sites_own_door(): void
    {
        $id = $this->write();

        foreach ([fn () => $this->portal(), fn () => $this] as $as) {
            $this->app['auth']->forgetGuards();
            $as()->getJson('/api/forum')->assertUnauthorized();
            $as()->getJson("/api/forum/posts/{$id}")->assertUnauthorized();
            $as()->postJson('/api/forum/boards/usage', ['title' => 'Τ', 'body' => 'Κ'])->assertUnauthorized();
            $as()->postJson("/api/forum/posts/{$id}/vote")->assertUnauthorized();
        }
    }
}
