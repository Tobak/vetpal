<?php

namespace App\Services;

use App\Models\User;
use App\Repositories\ActivityRepository;
use App\Repositories\RecordRepository;
use App\Repositories\UserRepository;
use App\Support\Registry;
use Carbon\CarbonImmutable;

/**
 * **The clinic's activity log** [342]: what everybody in a practice did,
 * who did it, and when — read a day at a time in a panel beside the chat,
 * updated while it is open, with a figure of what the **others** did that
 * this reader has not seen.
 *
 * Written by App\Listeners\LogActivity, from the two events every record
 * write already raises (RecordSaved, RecordDeleted) and from `Acted`, which
 * the few acts that are not record saves raise themselves — telling an owner,
 * a file, a request answered, an import, a merge, a colleague invited.
 *
 * **Everybody in the practice reads it**, owner and colleague alike, and
 * nobody where the practice is one person: there is no «who» to tell apart,
 * so the button is not drawn (`exists`, the chat's own rule).
 *
 * What a row says is **codes and copies**, never sentences: the action is one
 * of `ACTIONS` and the browser turns it into words in the reader's language;
 * the person and the record are named as they were named when it happened.
 * Kept **`KEEP_DAYS`** days and then deleted, by the read of a day — one
 * indexed DELETE where a scheduler would be one more moving part.
 */
class ActivityService
{
    /** Everything the log can say was done. The browser has a label for each. */
    public const ACTIONS = [
        'created', 'updated', 'deleted',
        'told_sms', 'told_email', 'told_all', 'vet_invited', 'vet_cancelled',
        'file_added', 'file_deleted', 'study_deleted', 'files_shared', 'files_unshared', 'photo_set', 'photo_removed',
        'request_booked', 'request_declined',
        'order_ready', 'order_collected', 'order_declined',
        'imported', 'merged', 'starter_added',
        'owner_messaged', 'owner_link_sent',
        'colleague_invited', 'colleague_removed',
    ];

    /**
     * Rows that are part of another record and are saved **with** it: a
     * visit's materials, a prescription's medicines. The visit or the
     * prescription is what somebody saved, and it is logged; its parts would
     * be ten lines for one act.
     */
    public const QUIET = ['stock_usage', 'prescription_items'];

    public const KEEP_DAYS = 90;

    /**
     * A day is handed over **forty at a time** [344][353], newest first:
     * the panel shows the first forty and asks for the next as it is scrolled down
     * (`?before=` the oldest it holds). A busy practice's day is hundreds of
     * lines, and nearly every opening is to read the last few.
     */
    public const PAGE = 40;

    /** The most a poll hands over. */
    public const POLL_LIMIT = 100;

    /** What a VetPal administrator viewing the account is signed as. */
    public const SUPPORT = 'VetPal';

    public function __construct(
        private ActivityRepository $log,
        private RecordRepository $records,
        private UserRepository $users,
    ) {}

    /**
     * Write one act. The person is the signed-in row and never anything a
     * request said; `$support` is an administrator viewing the account, which
     * is signed «VetPal» and is nobody's own act (so it counts as unseen for
     * everybody in the practice). A record left unnamed is named here, from
     * the record, while it still exists.
     */
    public function record(User $by, bool $support, string $action, ?string $table = null, ?string $id = null,
        ?string $name = null, ?string $detail = null): void
    {
        if (! in_array($action, self::ACTIONS, true)) {
            return;
        }
        if ($name === null && $table !== null && $id !== null && Registry::get($table) !== null) {
            $name = $this->records->nameOf($table, $id);
        }
        $this->log->add([
            'person_id' => $support ? null : (int) $by->id,
            'person_name' => $support ? self::SUPPORT : mb_substr((string) $by->name, 0, 100),
            'support' => $support,
            'action' => $action,
            'subject_table' => $table,
            'subject_id' => $id,
            'subject_name' => $name === null ? null : mb_substr($name, 0, 200),
            'detail' => $detail === null ? null : mb_substr($detail, 0, 200),
            'created_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * One day of the practice, newest first, and this reader's unseen figure.
     * A day that is not a date, or is still to come, is today. Reading a day
     * is also when what is past keeping goes.
     *
     * `seen` is how far this reader had got, so the panel can mark what is
     * new to them until it is closed.
     *
     * With `$before`, the next page of that day: what is older than that id.
     * `more` says whether there is a page after this one, so the panel knows
     * when to stop asking — one row more than a page is read to find out.
     *
     * @return array{day: string, entries: array<int, array<string, mixed>>, more: bool, newest: int|null, seen: int, unseen: int}
     */
    public function day(User $reader, mixed $day = null, mixed $before = null): array
    {
        $today = CarbonImmutable::today();
        $date = $today;
        if (is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            $asked = CarbonImmutable::createFromFormat('!Y-m-d', $day);
            // Not a real day (2026-02-30 rolls over), or one still to come: today.
            if ($asked instanceof CarbonImmutable && $asked->format('Y-m-d') === $day && $asked <= $today) {
                $date = $asked;
            }
        }
        $older = self::id($before);
        // The first page of a day is when what is past keeping goes; a later
        // page of the same day is the same reading, carried on.
        if ($older === null) {
            $this->log->purgeBefore($today->subDays(self::KEEP_DAYS)->format('Y-m-d H:i:s'));
        }
        $rows = $this->log->between($date->format('Y-m-d 00:00:00'), $date->format('Y-m-d 23:59:59'), self::PAGE + 1, $older);
        $more = count($rows) > self::PAGE;

        return [
            'day' => $date->format('Y-m-d'),
            'entries' => $this->shown($reader, array_slice($rows, 0, self::PAGE)),
            'more' => $more,
            'newest' => $this->log->newestId(),
            'seen' => (int) ($reader->activity_seen_id ?? 0),
            'unseen' => $this->unseen($reader),
        ];
    }

    /**
     * What has happened since `$after` — the open panel's poll. Anything that
     * is not an id of ours reads as nothing asked, and answers nothing.
     *
     * @return array{entries: array<int, array<string, mixed>>, newest: int|null, unseen: int}
     */
    public function after(User $reader, mixed $after): array
    {
        $id = self::id($after);

        return [
            'entries' => $id === null ? [] : $this->shown($reader, $this->log->after($id, self::POLL_LIMIT)),
            'newest' => $this->log->newestId(),
            'unseen' => $this->unseen($reader),
        ];
    }

    /** This reader has seen as far as `$id` — never backwards, never past the newest. */
    public function seen(User $reader, mixed $id): int
    {
        $asked = self::id($id);
        $newest = $this->log->newestId();
        if ($asked !== null && $newest !== null) {
            $this->log->markSeen((int) $reader->id, min($asked, $newest));
        }

        return $this->unseen($reader->refresh());
    }

    /** What the **others** did that this reader has not seen; 0 where there are no others. */
    public function unseen(User $reader): int
    {
        if (! $this->exists($reader)) {
            return 0;
        }
        $seen = $reader->activity_seen_id;

        return $this->log->unseenFor((int) $reader->id, $seen === null ? null : (int) $seen);
    }

    /**
     * Whether this reader has colleagues, which is whether there is a log to
     * show at all: a colleague is somebody's, without a query; an owner only
     * if they have invited anybody.
     */
    public function exists(User $reader): bool
    {
        return ! $reader->isOwner() || $this->users->peopleOf((int) $reader->id) !== [];
    }

    /**
     * Rows as a reader is given them: whose act it was said as `mine`, not as
     * an account's id, and whether what it was about **is still there** — one
     * query per table named, so a deleted record is drawn as words and not as
     * a link to nothing.
     *
     * @param  array<int, object>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function shown(User $reader, array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if ($row->subject_table !== null && $row->subject_id !== null && Registry::get($row->subject_table) !== null) {
                $ids[$row->subject_table][] = (string) $row->subject_id;
            }
        }
        $there = [];
        foreach ($ids as $table => $list) {
            $there[$table] = $this->records->existing($table, array_unique($list));
        }

        return array_map(function (object $row) use ($reader, $there) {
            $shown = (array) $row;
            unset($shown['person_id']);
            $shown['id'] = (int) $row->id;
            $shown['support'] = (bool) $row->support;
            $shown['mine'] = $row->person_id !== null && (int) $row->person_id === (int) $reader->id;
            $shown['there'] = $row->subject_table !== null && $row->subject_id !== null
                && isset($there[$row->subject_table][(string) $row->subject_id]);

            return $shown;
        }, $rows);
    }

    private static function id(mixed $value): ?int
    {
        return (is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value > 0 ? (int) $value : null;
    }
}
