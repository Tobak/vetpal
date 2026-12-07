<?php

namespace Tests\Unit\Repositories;

use App\Repositories\ForumRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

/**
 * The forum's SQL [334], in pretend mode: what is asked, and that everything
 * a person or a request supplied is a binding.
 *
 * The other thing looked for is an **absence**. Every other repository of
 * rows people write narrows by the clinic; this one must not, the forum being
 * every account's — and must touch no table a clinic keeps anything in.
 */
class ForumRepositoryTest extends TestCase
{
    use CapturesQueries;

    public function test_a_board_is_read_by_what_was_last_touched_and_narrowed_by_no_clinic(): void
    {
        $q = $this->captureQueries(fn () => (new ForumRepository)->posts("usage' OR '1'='1", "el' OR '1'='1", false, 42, 20, 40));
        $sql = $this->sqlOf($q);

        $this->assertStringContainsString('from `forum_posts` as `p`', $sql);
        // One language's posts of one board [335], both bound.
        $this->assertStringContainsString('where `p`.`lang` = ? and `p`.`board` = ?', $sql);
        $this->assertStringContainsString('order by `p`.`last_activity_at` desc, `p`.`id` desc', $sql);
        $this->assertStringContainsString('limit 20 offset 40', $sql);
        // Whether this reader voted, by the unique key and with them bound.
        $this->assertStringContainsString('exists(select 1 from forum_votes v where v.post_id = p.id and v.person_id = ?) as voted', $sql);
        // Nobody's clinic, and nobody's records.
        $this->assertStringNotContainsString('user_id', $sql);
        $this->assertStringNotContainsString('users', $sql);
        $this->assertSame([42, "el' OR '1'='1", "usage' OR '1'='1"], $this->bindingsOf($q));
    }

    /** The ideas come in the order of their votes, the newest first within a tie. */
    public function test_the_ideas_are_read_by_their_votes(): void
    {
        $q = $this->captureQueries(fn () => (new ForumRepository)->posts('ideas', 'el', true, 42, 20, 0));

        $this->assertStringContainsString('order by `p`.`votes_count` desc, `p`.`id` desc', $this->sqlOf($q));
    }

    public function test_the_boards_are_counted_in_one_query_for_one_language(): void
    {
        $q = $this->captureQueries(fn () => (new ForumRepository)->boards('it'));

        $this->assertCount(1, $q);
        $this->assertStringContainsString('select board, count(*) as posts, max(last_activity_at) as last_activity_at from `forum_posts` where `lang` = ? group by `board`', $q[0]['query']);
        $this->assertSame(['it'], $q[0]['bindings']);
    }

    /**
     * Deleting asks «is it theirs» in the statement that deletes: the author
     * bound beside the id for anybody, and left out for an administrator.
     */
    public function test_a_delete_is_one_statement_narrowed_to_its_author(): void
    {
        $q = $this->captureQueries(fn () => (new ForumRepository)->deletePost(7, 42));
        $this->assertCount(1, $q);
        $this->assertSame('delete from `forum_posts` where `id` = ? and `author_id` = ?', $q[0]['query']);
        $this->assertSame([7, 42], $q[0]['bindings']);

        $q = $this->captureQueries(fn () => (new ForumRepository)->deletePost(7, null));
        $this->assertSame('delete from `forum_posts` where `id` = ?', $q[0]['query']);
        $this->assertSame([7], $q[0]['bindings']);
    }

    /** A reply is a row and its post lifted: one more, and touched just now. */
    public function test_a_reply_lifts_its_post(): void
    {
        $by = ['id' => 42, 'name' => 'Μαρία', 'clinic' => 'Κλινική Άλφα', 'staff' => false];
        $q = $this->captureQueries(fn () => (new ForumRepository)->addReply(7, $by, 'Από την καρτέλα.', '2026-11-19 10:00:00'));

        $this->assertStringContainsString('insert into `forum_replies`', $q[0]['query']);
        $this->assertContains('Από την καρτέλα.', $q[0]['bindings']);
        $this->assertStringContainsString('update `forum_posts` set `replies_count` = replies_count + 1, `last_activity_at` = ? where `id` = ?', $q[1]['query']);
        $this->assertSame(['2026-11-19 10:00:00', 7], $q[1]['bindings']);
    }

    /** The seeder's question [338]: one of ours, this title, this board and language — all bound. */
    public function test_whether_a_staff_post_is_there(): void
    {
        $q = $this->captureQueries(fn () => (new ForumRepository)->hasStaffPost('welcome', 'it', "Benvenuti' OR '1'='1"));

        $this->assertStringContainsString('from `forum_posts` where `board` = ? and `lang` = ? and `title` = ? and `staff` = ?', $q[0]['query']);
        $this->assertSame(['welcome', 'it', "Benvenuti' OR '1'='1", true], $q[0]['bindings']);
    }

    /** Whether a person has written: two existence questions, the id bound in each. */
    public function test_whether_a_person_has_written(): void
    {
        $q = $this->captureQueries(fn () => (new ForumRepository)->hasWritten(7));

        $this->assertStringContainsString('from `forum_posts` where `author_id` = ?', $q[0]['query']);
        $this->assertSame([7], $q[0]['bindings']);
        $this->assertStringContainsString('from `forum_replies` where `author_id` = ?', $q[1]['query']);
        $this->assertSame([7], $q[1]['bindings']);
    }

    /** A vote is INSERT IGNORE on the unique key — the rule is the database's. */
    public function test_a_vote_is_written_with_insert_ignore(): void
    {
        $q = $this->captureQueries(fn () => (new ForumRepository)->vote(7, 42, '2026-11-19 10:00:00'));

        $this->assertStringContainsString('insert ignore into `forum_votes`', $q[0]['query']);
        $this->assertSame([7, 42, '2026-11-19 10:00:00'], $q[0]['bindings']);
    }

    /** Taking it back is narrowed to the post **and** the person. */
    public function test_a_vote_is_taken_back_by_its_own_person_only(): void
    {
        $q = $this->captureQueries(fn () => (new ForumRepository)->unvote(7, 42));

        $this->assertSame('delete from `forum_votes` where `post_id` = ? and `person_id` = ?', $q[0]['query']);
        $this->assertSame([7, 42], $q[0]['bindings']);
    }
}
