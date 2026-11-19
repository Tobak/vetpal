<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\ChatRepository;
use App\Repositories\UserRepository;
use App\Support\Tenant;

/**
 * What a clinic's people say to each other [327].
 *
 * **One room per clinic.** A practice is two to ten people who share one set
 * of records already (App\Support\Tenant), so the room is the practice: no
 * choosing who to write to, and nothing missed because it went to the wrong
 * person. The clinic is never taken from a request body — it is
 * `Tenant::id()`, worked out from the session by UseTenant like every other
 * read and write in here — and neither is the author: both come off the
 * signed-in row, so a browser can say what it likes and still only ever
 * writes as itself, into its own practice.
 *
 * **It is not the record.** `clinical_history` is what the practice answers
 * for and is where a thing done to an animal is written. Nothing here is
 * attached to a patient, shared with an owner, exported or notified about by
 * SMS. A corridor must not quietly become the chart, and the plainest way to
 * keep it from becoming one is to give it nothing to attach.
 *
 * **Who gets a room at all** (`exists`): a colleague always, since they are
 * by definition not alone; an owner only once they have invited somebody. A
 * practice of one would otherwise be given a door to a room with nobody in
 * it, which is the furniture this app keeps taking out.
 *
 * **A message may answer one message in particular** [331] and is then drawn
 * with a line of it over its own. What it quotes is **copied onto the reply**
 * as it is written (`quote()`), never joined to as it is read: the room is
 * polled every few seconds, a message can be neither edited nor deleted, and
 * the copy therefore cannot go stale.
 *
 * **And a message may be liked** [332], which is the smallest thing that says
 * *read, and fine* about the half of a clinic's room that needs no answer. One
 * like per person per message, kept unique by the database; the liker's name
 * is kept on the row as an author's is; and the likes are **read** beside the
 * messages rather than kept on them, a like being the one thing in here that
 * is taken back again.
 *
 * The reads are deliberately plain — the newest N, what is newer than an id,
 * what is older than one — because this is asked on a timer by every open
 * dock and an unread figure by every open page.
 */
class ChatService
{
    /** How long one message may be. Room for a paragraph, and an end to it. */
    public const MAX_LENGTH = 2000;

    /**
     * How many messages a read hands over. The dock opens on `PAGE` of them
     * and asks for another `PAGE` whenever the reader scrolls to the top of
     * what is drawn [329] — so a page is small on purpose: it is what the
     * panel holds and what a reader going back through a conversation asks
     * for a few of, rather than a wall nobody reads the start of.
     *
     * `MAX` is the cap on a poll that has been away for a while, so a browser
     * left open over lunch catches up in one answer rather than in fifty.
     */
    public const PAGE = 20;

    public const MAX = 50;

    /**
     * How much of the message a reply answers is kept beside it [331].
     *
     * A line, which is what a quote is for: enough to know which of the three
     * things going on in the room is being answered, and not so much that the
     * answer is read second. The dock draws it on one line and the rest of a
     * long message is the ellipsis.
     */
    public const QUOTE_LENGTH = 160;

    public function __construct(private ChatRepository $chat, private UserRepository $users) {}

    /**
     * Whether this reader has anybody to talk to — the one thing that decides
     * whether the button and the dock are drawn at all.
     *
     * A colleague is somebody's colleague, so the answer is yes without a
     * query. Only an owner is counted, and only against their own people.
     */
    public function exists(User $who): bool
    {
        return ! $who->isOwner() || $this->users->peopleOf((int) $who->id) !== [];
    }

    /**
     * The room as a browser reads it: the newest `PAGE` when it asks for
     * nothing, what is newer than `$after` when it is polling, what is older
     * than `$before` when it is reading back.
     *
     * `$after` and `$before` are ids of ours and nothing else: anything that
     * is not a positive whole number is read as "not given", because a
     * browser asking a nonsense question should get the room rather than an
     * error about it.
     *
     * @return array<int, object>
     */
    public function messages(mixed $after = null, mixed $before = null): array
    {
        $after = self::id($after);
        $before = self::id($before);
        if ($after !== null) {
            return $this->chat->after($after, self::MAX);
        }

        return $before === null ? $this->chat->latest(self::PAGE) : $this->chat->before($before, self::PAGE);
    }

    /**
     * Say something. The author, their name and the clinic are all the
     * session's; the body is all that comes from the browser, and it is
     * trimmed before it is judged so that a message of spaces is empty.
     *
     * `$replyTo` is the id of the message this one answers, or anything at all
     * — see `quote()`.
     *
     * @throws RecordException 422 for an empty message or one over MAX_LENGTH
     */
    public function send(User $who, mixed $body, mixed $replyTo = null): object
    {
        $text = is_string($body) ? trim($body) : '';
        if ($text === '') {
            throw new RecordException([__('Write something first.')]);
        }
        // Counted in characters and not bytes: it is a limit on what somebody
        // may write, and a Greek sentence is no longer than an English one to
        // the person typing it. The column holds 2000 characters of utf8mb4.
        if (mb_strlen($text) > self::MAX_LENGTH) {
            throw new RecordException([__('A message can be at most :max characters.', ['max' => self::MAX_LENGTH])]);
        }

        $message = $this->chat->add((int) $who->id, self::nameOf($who), $text, $this->quote($replyTo));
        // Whoever writes has read: their own message is the newest thing in
        // the room and nobody is told about what they said themselves.
        $this->chat->markSeen((int) $who->id, (int) $message->id);

        return $message;
    }

    /**
     * The likes on everything the browser will hold once it has this answer
     * [332]: what it already holds — `$from`, the oldest message it is drawing
     * — **and** the messages being handed over with them.
     *
     * The window is the lower of the two, which is what makes one rule serve
     * all three reads: the dock's first read holds nothing and gets the likes
     * of the page it is given; a poll gets the likes of everything on screen,
     * so a like given to a message said an hour ago reaches the other browsers
     * within a tick; and a page read backwards gets its own, the browser not
     * being able to name a window for messages it has not seen yet.
     *
     * It is also why a poll's answer can simply **replace** what a browser
     * holds: a like is the one thing in the room that is taken back, and a
     * window that covers what is drawn is the only answer that can say so.
     *
     * @param  array<int, object>  $messages
     * @return array<int, object>
     */
    public function likes(mixed $from, array $messages): array
    {
        $held = self::id($from);
        $first = isset($messages[0]) ? (int) $messages[0]->id : null;
        $window = min($held ?? PHP_INT_MAX, $first ?? PHP_INT_MAX);

        return $window === PHP_INT_MAX ? [] : $this->chat->likesFrom($window);
    }

    /**
     * Like a message or take the like back [332], and answer with the likes
     * that message now has.
     *
     * The message is found **in this room** (`ChatRepository::find` goes
     * through the Tenant), so another practice's message is a 404 as any
     * unknown record is — unlike a reply's quote, which is dropped rather than
     * refused, because there the id is beside something a person wrote and
     * here it is the whole of what was asked.
     *
     * Which way the press goes is the **browser's** to say and is never worked
     * out from what is stored: a toggle decided here would turn two presses of
     * a slow button into a like and an unlike. Both ways are then one
     * statement each (`INSERT IGNORE`, `DELETE`), so pressing twice is
     * pressing once.
     *
     * @return array<int, object>
     *
     * @throws RecordException 404 where the message is not this room's
     */
    public function setLike(User $who, mixed $message, bool $on): array
    {
        $id = self::id($message);
        if ($id === null || $this->chat->find($id) === null) {
            throw RecordException::notFound();
        }
        if ($on) {
            $this->chat->like($id, (int) $who->id, self::nameOf($who));
        } else {
            $this->chat->unlike($id, (int) $who->id);
        }

        return $this->chat->likesOf($id);
    }

    /**
     * What a reply keeps of the message it answers [331], or null.
     *
     * The message is found **in this room** (`ChatRepository::find` goes
     * through the Tenant), so a reply can only quote the practice's own: an id
     * belonging to another clinic is not found here, and neither is one that
     * is nothing at all. Either way the message is still sent, as an ordinary
     * one with nothing quoted — never a refusal, for the reason every other id
     * in here is read leniently, and for one more: a 404 over somebody else's
     * id would say that it exists.
     *
     * What is kept is a **copy** and not a link: who wrote the quoted message
     * and a line of it, written onto the reply once. A message can be neither
     * edited nor deleted, so the copy cannot go stale, and the room goes on
     * being read by one indexed query per read rather than a self-join on a
     * three-second timer (the migration says it at more length).
     *
     * @return array{id: int, author: string, excerpt: string}|null
     */
    private function quote(mixed $replyTo): ?array
    {
        $id = self::id($replyTo);
        $quoted = $id === null ? null : $this->chat->find($id);
        if ($quoted === null) {
            return null;
        }
        $body = (string) $quoted->body;

        return [
            'id' => (int) $quoted->id,
            'author' => (string) $quoted->author_name,
            // Counted in characters, as the length of a message is: a Greek
            // line is no longer than an English one to whoever reads it.
            'excerpt' => mb_strlen($body) > self::QUOTE_LENGTH
                ? mb_substr($body, 0, self::QUOTE_LENGTH).'…'
                : $body,
        ];
    }

    /**
     * Where a colleague's reading starts: at the end of the room.
     *
     * Somebody joining a practice on Tuesday has not failed to read what was
     * said in it on Monday — it was not theirs to read — so they are stamped
     * with the newest message as they are made, and arrive to a quiet button
     * rather than to «47». Called by App\Services\ClinicUserService when an
     * invitation is accepted, which is the one moment a person appears in a
     * room that already has a history.
     *
     * The clinic is named rather than taken from a session, because there is
     * none: the invitation link is a public route and nothing has set the
     * tenant on that request.
     */
    public function startWhereItIs(User $person, int $clinicId): void
    {
        $newest = Tenant::act($clinicId, fn () => $this->chat->newestId());
        if ($newest !== null) {
            $this->chat->markSeen((int) $person->id, $newest);
        }
    }

    /** How many this reader has not read, 0 where there is no room for them. */
    public function unread(User $who): int
    {
        if (! $this->exists($who)) {
            return 0;
        }

        return $this->chat->unreadFor((int) $who->id, self::id($who->chat_seen_id));
    }

    /**
     * This reader has read as far as `$id`. Never backwards (the repository
     * holds that), and never past the room: a browser naming an id that does
     * not exist yet would otherwise silence messages it has not seen.
     */
    public function seen(User $who, mixed $id): int
    {
        $asked = self::id($id);
        $newest = $this->chat->newestId();
        if ($asked !== null && $newest !== null) {
            $this->chat->markSeen((int) $who->id, min($asked, $newest));
        }

        return $this->unread($who->refresh());
    }

    /**
     * What a message is signed with: **the writer's whole name** [330], as the
     * account carries it.
     *
     * Not the `nickname`, which it was until the practice got a name of its
     * own (`users.clinic_name`): the nickname is a first name the reader gave
     * for the one place that is **about** them, the greeting on their own
     * dashboard, and «Μαρία» is who you are to yourself. A message is read by
     * somebody else, hours later, beside four other people's — and there the
     * name on the account is the one that says which Μαρία. The clinic is
     * named over the conversation now, so the signature has nothing left to do
     * but name the person.
     *
     * `name` is required of every account, so there is nothing to fall back
     * to and no case where this is empty.
     */
    private static function nameOf(User $who): string
    {
        return (string) $who->name;
    }

    /** An id of ours, or null: a positive whole number and nothing else. */
    private static function id(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
