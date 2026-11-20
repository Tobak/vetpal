<?php

namespace App\Repositories;

use App\Support\Tenant;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Whether the owner has been told about an appointment or about one
 * occurrence of a reminder, by SMS and by email (sms_sent_at, email_sent_at),
 * and whether they could be told at all: when it is due, and how the owner
 * can be reached (App\Support\Notifiable).
 *
 * The two things that can be notified, and the two channels, are the constant
 * maps below: a caller names one of their keys, never a table or a column, so
 * nothing from a request can reach the SQL as an identifier. Rows are found
 * through Tenant, so one clinic can never read or mark another's.
 */
class NotifyRepository
{
    /**
     * What can be notified: its table, the column its key is in, the column
     * saying when it is due, what a row must be for a whole day of them to go
     * out at once (a cancelled appointment is not reminded of; every
     * occurrence of a reminder is one), where its vet is, and what the
     * message calls it — the appointment's own columns, or, for an
     * occurrence, its reminder's, which is reached through the join named in
     * 'through' (the same join for both, added once). Identifiers only ever
     * come from here, never from a request.
     */
    public const ABOUT = [
        'appointment' => ['appointments', 'appointment_id', 'start_time', ['status' => 'scheduled'],
            ['column' => 'r.veterinarian_id'], ['column' => 'r.reason']],
        'notification' => ['notifications', 'id', 'due_date', [],
            ['column' => 'rem.veterinarian_id', 'through' => ['reminders as rem', 'rem.reminder_id', 'r.reminder_id']],
            ['column' => 'rem.title', 'through' => ['reminders as rem', 'rem.reminder_id', 'r.reminder_id']]],
    ];

    /** How the owner was told, and the column that remembers it. */
    public const CHANNELS = ['sms' => 'sms_sent_at', 'email' => 'email_sent_at'];

    /**
     * One thing to notify about, with what the rules need: when it is due, the
     * owner's phone, their email and the address they confirmed (an email goes
     * to neither a missing one nor an unconfirmed one — App\Support\Notifiable),
     * when they were last told either way, and what a message about it says
     * (the pet, and the appointment's reason or the reminder's title). Null
     * when this clinic has no such row.
     *
     * $onlyDue holds it to what a message is still due about — ABOUT's own
     * test, the one a whole day's sending uses: a cancelled appointment is not
     * reminded of, while every occurrence of a reminder is one. It is asked
     * for rather than always applied, because the moment an appointment is
     * cancelled is the moment the owner is told so, and that message is sent
     * about the row as it now stands (App\Services\NotifyService::send).
     */
    public function find(string $about, string $id, bool $onlyDue = false): ?object
    {
        [$table, $key, $due, $only, , $detail] = self::ABOUT[$about];
        $query = Tenant::table("$table as r")
            ->join('patients as p', fn ($j) => Tenant::on($j, 'p.patient_id', 'r.patient_id'))
            ->join('owners as o', fn ($j) => Tenant::on($j, 'o.owner_id', 'p.owner_id'))
            ->where("r.$key", $id)
            ->select('r.sms_sent_at', 'r.email_sent_at', "r.$due as due_at",
                'p.name as patient', $detail['column'].' as detail',
                'o.name as owner', 'o.email as owner_email', 'o.email_confirmed_as as owner_confirmed_email',
                'o.phone as owner_phone', 'o.notify as owner_notify');
        $joined = [];
        self::alsoJoin($query, $detail, $joined);
        if ($onlyDue && $only !== []) {
            // The columns come from ABOUT above, never from a request; the values are bound.
            $query->where(array_combine(array_map(fn (string $c) => "r.$c", array_keys($only)), $only));
        }

        return $query->first();
    }

    /**
     * Everything of one kind due between $from and $to (inclusive), with what
     * the rules need, in the order the dashboard shows it. This is what a
     * whole day's worth goes out from (App\Services\NotifyService::sendAll):
     * a day of appointments, the next few days of reminders' occurrences.
     * With $vetId, only what is that vet's — the dashboard filtered to one
     * doctor tells that doctor's owners and nobody else's.
     *
     * @return array<int, object>
     */
    public function due(string $about, string $from, string $to, ?string $vetId = null): array
    {
        [$table, $key, $due, $only, $vet, $detail] = self::ABOUT[$about];
        $query = Tenant::table("$table as r")
            ->join('patients as p', fn ($j) => Tenant::on($j, 'p.patient_id', 'r.patient_id'))
            ->join('owners as o', fn ($j) => Tenant::on($j, 'o.owner_id', 'p.owner_id'))
            ->whereBetween("r.$due", [$from, $to])
            // The columns come from ABOUT above, never from a request; the values are bound.
            ->where(array_combine(array_map(fn (string $c) => "r.$c", array_keys($only)), $only))
            ->orderBy("r.$due")->orderBy("r.$key")
            ->select("r.$key as id", 'r.sms_sent_at', 'r.email_sent_at', "r.$due as due_at",
                'p.name as patient', $detail['column'].' as detail',
                'o.name as owner', 'o.email as owner_email', 'o.email_confirmed_as as owner_confirmed_email',
                'o.phone as owner_phone', 'o.notify as owner_notify');
        $joined = [];
        self::alsoJoin($query, $detail, $joined);
        if ($vetId !== null) {
            self::alsoJoin($query, $vet, $joined); // an occurrence's vet is on its reminder, where its title is too
            $query->where($vet['column'], $vetId);
        }

        return $query->get()->all();
    }

    /**
     * The table a column of ABOUT lives in, joined — once: an occurrence's
     * title and its vet are both its reminder's, and the same join serves
     * them both, while an appointment's are its own and need none.
     *
     * @param  array{column: string, through?: array{string, string, string}}  $spec
     * @param  array<string, true>  $joined  which ones are in already
     */
    private static function alsoJoin(Builder $query, array $spec, array &$joined): void
    {
        [$join, $left, $right] = $spec['through'] ?? [null, null, null];
        if ($join === null || isset($joined[$join])) {
            return;
        }
        $joined[$join] = true;
        $query->join($join, fn ($j) => Tenant::on($j, $left, $right));
    }

    /**
     * Forget that the owner was ever told about it, both channels at once: for
     * when the row has changed into something they were never told about (a
     * moved appointment — App\Listeners\ForgetNotified). Nothing is returned,
     * as for stamp(): a row already blank changes nothing.
     */
    public function forget(string $about, string $id): void
    {
        [$table, $key] = self::ABOUT[$about];

        Tenant::table($table)->where($key, $id)->update(array_fill_keys(array_values(self::CHANNELS), null));
    }

    /**
     * Mark it as notified at $at through $channel, leaving the other channel
     * as it was. Nothing is returned: the row is looked up before this
     * (find), and a count of changed rows would be 0 for a stamp that is the
     * same to the second as the one already there.
     *
     * **And the clinic's own counter with it** [333], which is how everybody
     * else's open page comes to hear of it: the two moves are one act, so the
     * bump is here rather than in the service, where a path that stamped
     * without it (a whole day sent at once goes through this same method for
     * every row) would leave the other screens saying «Send» for a message
     * already gone. What it counts is of no interest — it is only ever
     * compared with itself (App\Services\NotifyService::told).
     *
     * `Tenant::id()` is the clinic, so one practice's sending can never move
     * another's figure, and the column is the clinic row's own primary key
     * away, which is what lets `GET /nav-counts` carry it on its timer.
     */
    public function stamp(string $about, string $id, string $channel, string $at): void
    {
        [$table, $key] = self::ABOUT[$about];

        Tenant::table($table)->where($key, $id)->update([self::CHANNELS[$channel] => $at]);
        DB::table('users')->where('id', Tenant::id())->increment('told_count');
    }
}
