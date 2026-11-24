<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Whose clinic a query is about. Each clinic table has a user_id column,
 * records are keyed by (user_id, code) — so every clinic numbers from O001 —
 * and links between records include the user_id, so the database itself
 * refuses a link to another clinic's record. Queries go through table() and
 * join() here, which add the current clinic; with none known they fail
 * instead of seeing everyone's.
 *
 * The id is the clinic the signed-in user **works in**, not their own row:
 * App\Http\Middleware\UseTenant hands it User::clinicId(), which is their
 * own id for an account holder and the owner's for a colleague they invited
 * (App\Services\ClinicUserService). So a clinic's people share one set of
 * records, and nothing else here needs to know they exist. Otherwise it is
 * one set with act() by a command, a seeder or a test.
 */
final class Tenant
{
    /** The tables holding a user's records (every table in the Registry, and these). */
    public const OTHER_TABLES = ['notifications', 'attachments', 'import_mappings', 'chat_messages', 'chat_likes', 'activity_log'];

    /**
     * Links that are only cleared when the linked record is deleted. A link
     * includes the user, and the database can't clear user_id (the row's
     * own) — so each of these has a copy of it, {column}_user, that the
     * database clears with the link; a CHECK keeps it equal to user_id.
     * [table => [column => linked table]]
     */
    public const CLEARED_LINKS = [
        // Nothing deletes an appointment, a visit, a charge or a use of a
        // material: what the clinic did and what it charged outlive the pet, the
        // vet, the room, the material and the lot they were about, each row
        // keeping the name of what it pointed at (the Registry's 'keeps_name').
        'appointments' => ['patient_id' => 'patients', 'veterinarian_id' => 'veterinarians', 'room_id' => 'rooms'],
        // An owner's ask outlives the pet it was about, and the appointment it
        // became is only ever cleared: a request that was booked goes on saying
        // it was, whatever became of the booking.
        'appointment_requests' => ['patient_id' => 'patients', 'appointment_id' => 'appointments'],
        'clinical_history' => ['patient_id' => 'patients', 'appointment_id' => 'appointments'],
        // A stay is a record of what the clinic did and outlives all four of
        // the things it was about — the animal, the vet who looked after it,
        // the cage it was in and the visit it belonged to. The sheet written
        // during it is **part of the stay** and goes with it, so its own link
        // is not here: only the hand that wrote a line is ever cleared.
        'hospitalizations' => ['patient_id' => 'patients', 'veterinarian_id' => 'veterinarians',
            'cage_id' => 'cages', 'record_id' => 'clinical_history'],
        'hospital_entries' => ['veterinarian_id' => 'veterinarians'],
        'reminders' => ['veterinarian_id' => 'veterinarians'],
        'medications' => ['record_id' => 'clinical_history'],
        'stock_usage' => ['record_id' => 'clinical_history', 'product_id' => 'products', 'batch_id' => 'stock_batches'],
        'charges' => ['record_id' => 'clinical_history', 'appointment_id' => 'appointments', 'service_id' => 'services'],
        // The money stands whatever becomes of what it was about — the owner included,
        // or deleting one would change a turnover already reported.
        'ledger_entries' => ['owner_id' => 'owners', 'record_id' => 'clinical_history',
            'appointment_id' => 'appointments', 'batch_id' => 'stock_batches'],
        'attachments' => ['record_id' => 'clinical_history'],
        // A prescription is a document the clinic answers for and keeps for five
        // years: nothing deletes it either, and it goes on saying which animal it
        // was for, who signed it and what was prescribed.
        'prescriptions' => ['patient_id' => 'patients', 'veterinarian_id' => 'veterinarians',
            'record_id' => 'clinical_history'],
        'prescription_items' => ['product_id' => 'products', 'medication_id' => 'medications'],
        // An owner's order outlives the client it was for and the entry it became;
        // its lines (not a Registry table) keep the material's name the same way.
        'product_orders' => ['owner_id' => 'owners', 'entry_id' => 'ledger_entries'],
    ];

    private ?int $id = null;

    /** The current user's ID (set for each signed-in request by UseTenant; never guessed). */
    public static function id(): int
    {
        $id = app(self::class)->id;
        if ($id === null) {
            throw new LogicException('No user: clinic records are always read and written for a user.');
        }

        return (int) $id;
    }

    /** Act for $userId (null: the signed-in user again) until set otherwise. */
    public static function set(?int $userId): void
    {
        app(self::class)->id = $userId;
    }

    /** Run $work for $userId, then go back to whoever it was before. */
    public static function act(int $userId, Closure $work): mixed
    {
        $before = app(self::class)->id;
        self::set($userId);
        try {
            return $work();
        } finally {
            self::set($before);
        }
    }

    /** A query on one of the current user's tables ("owners" or "owners as o"). */
    public static function table(string $table): Builder
    {
        $alias = preg_match('/\s+as\s+(\w+)$/i', $table, $m) ? $m[1] : $table;

        return DB::table($table)->where("$alias.user_id", self::id());
    }

    /**
     * Join another of the user's tables on a link: the code and the user both match
     * (codes repeat between users). Also usable on a JoinClause's first condition.
     */
    public static function on(JoinClause $join, string $first, string $second): JoinClause
    {
        $userOf = fn (string $column) => explode('.', $column)[0].'.user_id';

        return $join->on($first, '=', $second)->on($userOf($first), '=', $userOf($second));
    }

    /** A new row: with the user, and the user copy of each link that is only cleared (see CLEARED_LINKS). */
    public static function row(string $table, array $row): array
    {
        return self::links($table, ['user_id' => self::id()] + $row);
    }

    /**
     * Changed values: with the user copy of each cleared link among them, and
     * without the name kept of whatever such a link used to point at. That name
     * is what a **deleted** record left behind (the Registry's 'keeps_name',
     * written by App\Services\RecordService::keepNames) and is only read while
     * the link is empty — so a save that writes the link, to another record or
     * to nothing at all, clears it: a vet taken off an appointment by the clinic
     * must not read as a vet who has been deleted.
     */
    public static function links(string $table, array $values): array
    {
        foreach (self::CLEARED_LINKS[$table] ?? [] as $column => $linked) {
            if (array_key_exists($column, $values)) {
                $values[self::linkUser($column)] = $values[$column] === null ? null : self::id();
            }
        }
        foreach (Registry::keptNames($table) as $column => $name) {
            if (array_key_exists($column, $values)) {
                $values[$name] = null;
            }
        }

        return $values;
    }

    /** The user copy kept beside a cleared link: appointment_id → appointment_user_id. */
    public static function linkUser(string $column): string
    {
        return preg_replace('/_id$/', '', $column).'_user_id';
    }
}
