<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Http\Middleware\SetLocale;
use App\Models\User;
use App\Repositories\ForumRepository;

/**
 * **The forum** [334]: where the people of every practice on VetPal talk to
 * each other, and where what they want built next is written down once and
 * voted up.
 *
 * Built like the forums everybody has used and one level shallower: there are
 * **boards**, a board holds **posts**, a post has **replies**, and that is
 * the bottom — no categories over the boards, no boards inside boards and no
 * reply to a reply. The last board is the list of ideas: the same posts and
 * replies, with a vote on each and the list in the order of the votes.
 *
 * **It crosses clinics, on purpose and by exactly this much:** a post leaves
 * its practice carrying the writer's name, the practice's name and the words
 * they chose to type. Nothing else. No address, no id of an account (a reader
 * is told `mine` and `can_delete`, never who the author *is*), and nothing of
 * a clinic's records — there is no way to attach, quote or link one, which is
 * the plainest way of keeping a patient out of a public room. The tables have
 * no `user_id` and App\Repositories\ForumRepository touches no clinic table.
 *
 * **The author is the session's and never the body's**, as in the chat: the
 * name on the account and what its practice is called
 * (`User::clinicRow()->clinicName()`), both **copied onto the row** as it is
 * written. An administrator has no practice and writes as «VetPal», marked
 * `staff` so the page can say an answer is ours.
 *
 * **Plain text.** A title and a body, trimmed, refused empty and capped in
 * **characters** (a limit on writing, and a Greek sentence is no longer than
 * an English one to whoever types it). There is no markup to parse and so
 * none to sanitise; the browser draws it by interpolation.
 *
 * **No editing**, as in the chat and for the same reason turned outwards: a
 * reply answers what it was written under, and a post that could change
 * afterwards makes liars of the people who answered it. What can be done is
 * **deleting** — one's own, or anything for an administrator.
 *
 * **One forum per language** [335]. A post belongs to the language it was
 * written in — the one the writer's page was in, which every request already
 * carries (`X-Locale`, App\Http\Middleware\SetLocale) — and the boards and
 * their lists show one language's posts only, so the page's own language
 * selector is the switch between them. A reply has its post's language by
 * being under it. A post asked for by its **id** is read in any language: an
 * address somebody was sent is not refused for being in Italian.
 *
 * **Voting** is the chat's like [332] with a figure that matters: one vote a
 * person, the database's own rule, the direction said by the address and not
 * worked out here. Only in the board of ideas — a vote on a post anywhere
 * else is a 404, there being no such thing.
 */
class ForumService
{
    /**
     * The boards, in the order they are listed. `ideas` is the one whose
     * posts are voted for and listed by their votes, and it is last.
     *
     * English here, as the Registry's labels are: the browser draws them
     * through its dictionaries (`core/lang-{el,es,it}.ts`), so a board is
     * named in the reader's language without the server knowing which.
     *
     * A constant and not a table: five fixed boards want no seeder on every
     * deploy and no screen to manage them, and one more is one line here.
     */
    public const BOARDS = [
        'welcome' => ['name' => 'Welcome', 'about' => 'Say hello, and tell the others where your practice is.', 'ideas' => false],
        'usage' => ['name' => 'Using VetPal', 'about' => 'How something is done, and what to do when it is not working.', 'ideas' => false],
        'tips' => ['name' => 'Between practices', 'about' => 'What works in your practice: how you run the day, the stock, the reminders.', 'ideas' => false],
        'other' => ['name' => 'Everything else', 'about' => 'Whatever fits none of the others.', 'ideas' => false],
        'ideas' => ['name' => 'Ideas and requests', 'about' => 'What VetPal should do next. Write an idea once and vote for the ones you want: the most wanted come first.', 'ideas' => true],
    ];

    /** A page of a board, and the most replies a post is read with. */
    public const PER_PAGE = 20;

    public const MAX_REPLIES = 500;

    /** The lengths, in characters. */
    public const TITLE_LENGTH = 150;

    public const BODY_LENGTH = 5000;

    public const REPLY_LENGTH = 3000;

    /** What an administrator's posts name where a practice would be. */
    public const STAFF = 'VetPal';

    /**
     * And where a person would be [339]: the **role**, in English, which the
     * browser draws through its dictionaries as it does a board's name. The
     * account's own name is one word in one language («Διαχειριστής»), and
     * the administrator writes in all four forums.
     */
    public const STAFF_NAME = 'Administrator';

    public function __construct(private ForumRepository $forum) {}

    /**
     * The boards as the first page lists them: each with how many posts it
     * holds in this language and when it was last written in.
     *
     * @return array<int, array<string, mixed>>
     */
    public function boards(mixed $lang): array
    {
        $counted = $this->forum->boards(self::lang($lang));
        $boards = [];
        foreach (self::BOARDS as $slug => $board) {
            $boards[] = ['slug' => $slug, ...$board,
                'posts' => (int) ($counted[$slug]->posts ?? 0),
                'last_activity_at' => $counted[$slug]->last_activity_at ?? null];
        }

        return $boards;
    }

    /**
     * One page of a board. A page that is not a number, or is before the
     * first, is the first — a list is never refused over its own paging.
     *
     * @return array{board: array<string, mixed>, posts: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws RecordException 404 for a board that is not one of ours
     */
    public function board(User $reader, string $slug, mixed $lang, mixed $page = null): array
    {
        $board = self::BOARDS[$slug] ?? throw RecordException::notFound();
        $lang = self::lang($lang);
        $page = is_numeric($page) ? max(1, (int) $page) : 1;
        $posts = $this->forum->posts($slug, $lang, $board['ideas'], (int) $reader->id, self::PER_PAGE, ($page - 1) * self::PER_PAGE);

        return [
            'board' => ['slug' => $slug, ...$board],
            'posts' => array_map(fn (object $post) => $this->shown($post, $reader), $posts),
            'total' => $this->forum->count($slug, $lang),
            'page' => $page,
            'per_page' => self::PER_PAGE,
        ];
    }

    /**
     * A post and what was answered under it.
     *
     * @return array{post: array<string, mixed>, replies: array<int, array<string, mixed>>}
     *
     * @throws RecordException 404
     */
    public function post(User $reader, mixed $id): array
    {
        $post = $this->found($reader, $id);

        return [
            'post' => $this->shown($post, $reader),
            'replies' => array_map(fn (object $reply) => $this->shown($reply, $reader),
                $this->forum->replies((int) $post->id, self::MAX_REPLIES)),
        ];
    }

    /**
     * Write a post in a board, in the language the writer's page is in.
     *
     * @return array<string, mixed>
     *
     * @throws RecordException 404 for an unknown board, 422 for a title or a body that is empty or too long
     */
    public function write(User $author, string $slug, mixed $lang, mixed $title, mixed $body): array
    {
        if (! isset(self::BOARDS[$slug])) {
            throw RecordException::notFound();
        }
        $title = self::text($title, self::TITLE_LENGTH, __('Give it a title first.'),
            __('A title can be at most :max characters.', ['max' => self::TITLE_LENGTH]), oneLine: true);
        $body = self::text($body, self::BODY_LENGTH, __('Write something first.'),
            __('A post can be at most :max characters.', ['max' => self::BODY_LENGTH]));

        $id = $this->forum->addPost($slug, self::lang($lang), self::signed($author), $title, $body, now()->format('Y-m-d H:i:s'));

        return $this->shown($this->forum->find($id, (int) $author->id) ?? throw RecordException::notFound(), $author);
    }

    /**
     * Answer a post. Whatever else is in the request, what is answered is the
     * post in the address: there is no reply to a reply.
     *
     * @return array{post: array<string, mixed>, replies: array<int, array<string, mixed>>}
     *
     * @throws RecordException 404, 422
     */
    public function reply(User $author, mixed $id, mixed $body): array
    {
        $post = $this->found($author, $id);
        $body = self::text($body, self::REPLY_LENGTH, __('Write something first.'),
            __('A reply can be at most :max characters.', ['max' => self::REPLY_LENGTH]));
        $this->forum->addReply((int) $post->id, self::signed($author), $body, now()->format('Y-m-d H:i:s'));

        return $this->post($author, $post->id);
    }

    /**
     * Delete a post: its author may, and an administrator may delete any.
     * Somebody else's is a **403 and not a 404** — the post is on every
     * account's screen, so there is nothing to hide by pretending otherwise.
     *
     * @throws RecordException 404 where there is no such post, 403 where it is not theirs
     */
    public function deletePost(User $who, mixed $id): void
    {
        $post = $this->found($who, $id);
        if (! $this->forum->deletePost((int) $post->id, $who->is_admin ? null : (int) $who->id)) {
            throw self::notYours();
        }
    }

    /**
     * And a reply, by the same rule. Answers with the post as it now reads.
     *
     * @return array{post: array<string, mixed>, replies: array<int, array<string, mixed>>}
     *
     * @throws RecordException 404, 403
     */
    public function deleteReply(User $who, mixed $id): array
    {
        $replyId = self::id($id);
        $reply = $replyId === null ? null : $this->forum->findReply($replyId);
        if ($reply === null) {
            throw RecordException::notFound();
        }
        if (! $this->forum->deleteReply((int) $reply->id, (int) $reply->post_id, $who->is_admin ? null : (int) $who->id)) {
            throw self::notYours();
        }

        return $this->post($who, $reply->post_id);
    }

    /**
     * Vote for an idea, or take the vote back, and answer with the post as it
     * now stands. Which way is the caller's to say (two addresses), never
     * worked out from what is stored.
     *
     * @return array<string, mixed>
     *
     * @throws RecordException 404 for no such post, and for one that is not an idea
     */
    public function setVote(User $who, mixed $id, bool $on): array
    {
        $post = $this->found($who, $id);
        if (! self::BOARDS[$post->board]['ideas']) {
            throw RecordException::notFound();
        }
        if ($on) {
            $this->forum->vote((int) $post->id, (int) $who->id, now()->format('Y-m-d H:i:s'));
        } else {
            $this->forum->unvote((int) $post->id, (int) $who->id);
        }

        return $this->shown($this->found($who, $post->id), $who);
    }

    /**
     * The post an id names, in a board that still exists (a board taken out
     * of the list takes its posts off the site with it).
     *
     * @throws RecordException 404
     */
    private function found(User $reader, mixed $id): object
    {
        $id = self::id($id);
        $post = $id === null ? null : $this->forum->find($id, (int) $reader->id);
        if ($post === null || ! isset(self::BOARDS[$post->board])) {
            throw RecordException::notFound();
        }

        return $post;
    }

    /**
     * A post or a reply as a reader is given it. **`author_id` is not in
     * it**: the reader is told whether it is theirs and whether they may
     * delete it, which is all the link was ever for, and no account's id
     * leaves its own clinic.
     *
     * @return array<string, mixed>
     */
    private function shown(object $row, User $reader): array
    {
        $mine = $row->author_id !== null && (int) $row->author_id === (int) $reader->id;
        $shown = (array) $row;
        unset($shown['author_id']);
        $shown['staff'] = (bool) $row->staff;
        if (property_exists($row, 'voted')) {
            $shown['voted'] = (bool) $row->voted;
        }

        return [...$shown, 'mine' => $mine, 'can_delete' => $mine || (bool) $reader->is_admin];
    }

    /**
     * Who a post is signed by: the name on the account and the practice's
     * own name — or «Administrator · VetPal» where the writer is one of us.
     *
     * @return array{id: int, name: string, clinic: string, staff: bool}
     */
    private static function signed(User $author): array
    {
        $staff = (bool) $author->is_admin;

        return [
            'id' => (int) $author->id,
            'name' => $staff ? self::STAFF_NAME : (string) $author->name,
            'clinic' => $staff ? self::STAFF : $author->clinicRow()->clinicName(),
            'staff' => $staff,
        ];
    }

    /**
     * What somebody typed, ready to keep: trimmed, refused empty, refused
     * over its length in characters. A title is also put on one line — it is
     * drawn as a line of a list, and a newline pasted into it is a space.
     *
     * @throws RecordException 422
     */
    private static function text(mixed $typed, int $max, string $empty, string $tooLong, bool $oneLine = false): string
    {
        $text = is_string($typed) ? trim($typed) : '';
        if ($oneLine) {
            $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        }
        if ($text === '') {
            throw new RecordException([$empty]);
        }
        if (mb_strlen($text) > $max) {
            throw new RecordException([$tooLong]);
        }

        return $text;
    }

    /**
     * One of the app's languages, or English for anything else — the same
     * answer SetLocale gives a request that names none it knows.
     */
    private static function lang(mixed $lang): string
    {
        return is_string($lang) && in_array($lang, SetLocale::LOCALES, true) ? $lang : 'en';
    }

    private static function notYours(): RecordException
    {
        return new RecordException([__('Only whoever wrote it can delete it.')], 403);
    }

    /** An id of ours, or null for anything that is not a positive whole number. */
    private static function id(mixed $value): ?int
    {
        return (is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value > 0 ? (int) $value : null;
    }
}
