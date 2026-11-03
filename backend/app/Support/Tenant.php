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
    public const OTHER_TABLES = ['notifications', 'attachments', 'import_mappings'];

    /**
     * Links that are only cleared when the linked record is deleted. A link
     * includes the user, and the database can't clear user_id (the row's
     * own) — so each of these has a copy of it, {column}_user, that the
     * database clears with the link; a CHECK keeps it equal to user_id.
     * [table => [column => linked table]]
     */
    public const CLEARED_LINKS = [
        // A deleted room must not take a day's appointments with it: they stand,
        // without a room, and are asked for one the next time they are saved.
        'appointments' => ['room_id' => 'rooms'],
        'clinical_history' => ['appointment_id' => 'appointments'],
        'reminders' => ['veterinarian_id' => 'veterinarians'],
        'medications' => ['record_id' => 'clinical_history'],
        'stock_usage' => ['batch_id' => 'stock_batches'],
        'charges' => ['service_id' => 'services'],
        // The money stands whatever becomes of what it was about — the owner included,
        // or deleting one would change a turnover already reported.
        'ledger_entries' => ['owner_id' => 'owners', 'record_id' => 'clinical_history',
            'appointment_id' => 'appointments', 'batch_id' => 'stock_batches'],
        'attachments' => ['record_id' => 'clinical_history'],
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

    /** Changed values: with the user copy of each cleared link among them. */
    public static function links(string $table, array $values): array
    {
        foreach (self::CLEARED_LINKS[$table] ?? [] as $column => $linked) {
            if (array_key_exists($column, $values)) {
                $values[self::linkUser($column)] = $values[$column] === null ? null : self::id();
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
