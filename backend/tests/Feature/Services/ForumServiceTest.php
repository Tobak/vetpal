<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Services\ForumService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The forum against a real database [334]: a post written by one practice and
 * read, answered and voted for by another, which is the whole of what it is
 * for.
 */
class ForumServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private ForumService $forum;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->seedClinic();
        $this->forum = app(ForumService::class);
    }

    /** One practice writes, another reads it with both names on it and answers. */
    public function test_two_practices_read_and_answer_each_other(): void
    {
        $this->user->forceFill(['name' => 'Μαρία Παπαδοπούλου', 'clinic_name' => 'Κλινική Άλφα'])->save();
        $other = $this->otherClinic();
        $other->forceFill(['name' => 'Πέτρος Σαββίδης'])->save(); // a practice that has not named itself

        $post = $this->forum->write($this->user, 'usage', 'el', 'Πώς τυπώνω μια συνταγή;', 'Δεν βρίσκω το κουμπί.');

        $read = $this->forum->post($other, $post['id']);
        $this->assertSame('Μαρία Παπαδοπούλου', $read['post']['author_name']);
        $this->assertSame('Κλινική Άλφα', $read['post']['clinic_name']);
        $this->assertFalse($read['post']['mine']);

        $answered = $this->forum->reply($other, $post['id'], 'Από την καρτέλα της συνταγής.');
        $this->assertSame(1, (int) $answered['post']['replies_count']);
        // A practice with no name of its own is called by the account's.
        $this->assertSame('Πέτρος Σαββίδης', $answered['replies'][0]['clinic_name']);
        $this->assertTrue($answered['replies'][0]['mine']);

        $this->assertSame(1, $this->forum->boards('el')[1]['posts']);
    }

    /** A colleague is signed with their own name and the practice they work in. */
    public function test_a_colleague_writes_under_the_practices_name(): void
    {
        $this->user->forceFill(['clinic_name' => 'Κλινική Άλφα'])->save();
        $nurse = $this->subUser();
        $nurse->forceFill(['name' => 'Ιωάννα Μελετίου'])->save();

        $post = $this->forum->write($nurse->fresh(), 'welcome', 'el', 'Γεια σας', 'Από τη Θεσσαλονίκη.');

        $this->assertSame('Ιωάννα Μελετίου', $post['author_name']);
        $this->assertSame('Κλινική Άλφα', $post['clinic_name']);
    }

    /** The names are copies: renaming afterwards rewrites nothing already said. */
    public function test_what_was_said_keeps_the_names_it_was_said_under(): void
    {
        $this->user->forceFill(['name' => 'Μαρία', 'clinic_name' => 'Κλινική Άλφα'])->save();
        $post = $this->forum->write($this->user, 'other', 'el', 'Τίτλος', 'Κείμενο');

        $this->user->forceFill(['name' => 'Άλλο όνομα', 'clinic_name' => 'Άλλη κλινική'])->save();

        $read = $this->forum->post($this->user, $post['id'])['post'];
        $this->assertSame(['Μαρία', 'Κλινική Άλφα'], [$read['author_name'], $read['clinic_name']]);
    }

    /** The ideas rise by their votes, and a vote is one a person. */
    public function test_ideas_are_voted_up_and_listed_by_their_votes(): void
    {
        $other = $this->otherClinic();
        $third = $this->otherClinic('third@example.com');
        $first = $this->forum->write($this->user, 'ideas', 'el', 'Επαναλαμβανόμενα ραντεβού', 'Κάθε εβδομάδα.');
        $second = $this->forum->write($this->user, 'ideas', 'el', 'Εξαγωγή σε Excel', 'Για τον λογιστή.');

        // Newest first while nobody has voted.
        $this->assertSame([$second['id'], $first['id']], array_column($this->forum->board($other, 'ideas', 'el')['posts'], 'id'));

        $this->forum->setVote($other, $first['id'], true);
        $again = $this->forum->setVote($other, $first['id'], true);
        $this->assertSame(1, (int) $again['votes_count']);
        $this->assertTrue($again['voted']);
        $this->assertSame(2, (int) $this->forum->setVote($third, $first['id'], true)['votes_count']);

        $ideas = $this->forum->board($this->user, 'ideas', 'el')['posts'];
        $this->assertSame([$first['id'], $second['id']], array_column($ideas, 'id'));
        // Whether it is voted is the reader's own.
        $this->assertFalse($ideas[0]['voted']);

        $back = $this->forum->setVote($other, $first['id'], false);
        $this->assertSame(1, (int) $back['votes_count']);
        $this->assertFalse($back['voted']);
    }

    /** A post is its author's to delete, and anybody's for an administrator. */
    public function test_deleting_is_the_authors_and_the_administrators(): void
    {
        $other = $this->otherClinic();
        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $admin->is_admin = true;
        $admin->save();

        $post = $this->forum->write($this->user, 'usage', 'el', 'Τίτλος', 'Κείμενο');
        $reply = $this->forum->reply($other, $post['id'], 'Απάντηση')['replies'][0];

        try {
            $this->forum->deletePost($other, $post['id']);
            $this->fail('Deleted another practice\'s post.');
        } catch (RecordException $e) {
            $this->assertSame(403, $e->status);
        }

        // The administrator takes the reply; the author takes their own post.
        $this->assertSame([], $this->forum->deleteReply($admin, $reply['id'])['replies']);
        $this->forum->deletePost($this->user, $post['id']);
        $this->assertSame(0, $this->forum->board($this->user, 'usage', 'el')['total']);
    }
}
