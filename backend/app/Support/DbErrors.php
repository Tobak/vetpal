<?php

namespace App\Support;

use Illuminate\Database\QueryException;

/** Turns database errors into user-facing messages; details go to the log. */
final class DbErrors
{
    public static function message(QueryException $e): string
    {
        $code = $e->errorInfo[1] ?? 0;

        return match ($code) {
            1451 => __('This record is referenced by other records and cannot be deleted/changed.'),
            // A link is (user_id, column) — or (column_user_id, column): the field is the last column.
            1452 => __('Referenced record does not exist (:field).', ['field' => preg_match('/FOREIGN KEY \((?:`\w+`, )*`(\w+)`\)/', $e->getMessage(), $m) ? $m[1] : 'foreign key']),
            // A cleared link's user copy (App\Support\Tenant::CLEARED_LINKS) not matching: a link to no record of this user.
            4025 => __('Referenced record does not exist (:field).', ['field' => self::clearedLink($e->getMessage())]),
            1062 => __('Duplicate value: :field must be unique.', ['field' => self::uniqueField($e->getMessage())]),
            1406 => __('A value is too long for its field.'),
            1048, 1364 => __('A required value is missing.'),
            1292, 1366 => __('A value has an invalid format.'),
            default => self::logged($e),
        };
    }

    /** True for "can't delete/change: other records refer to it". */
    public static function isReferenced(QueryException $e): bool
    {
        return ($e->errorInfo[1] ?? 0) === 1451;
    }

    /**
     * The field behind a unique-index violation, by its label: MySQL names the
     * index ("for key 'patients.patients_microchip_unique'"), Laravel builds
     * index names as {table}_{column}_unique → "Microchip" / "Μικροτσίπ".
     */
    private static function uniqueField(string $message): string
    {
        if (! preg_match("/for key '(?:\\w+\\.)?(\\w+)'/", $message, $m)) {
            return __('value');
        }
        foreach (Registry::TABLES as $table => $meta) {
            if (preg_match('/^'.$table.'_(\w+)_unique$/', $m[1], $c) && isset($meta['fields'][$c[1]])) {
                return Registry::fieldLabel($table, $c[1]);
            }
        }

        return str_replace('_', ' ', preg_replace('/_unique$/', '', $m[1]));
    }

    /** The link whose user copy failed its CHECK ("CONSTRAINT `clinical_history_appointment_user_id_check` failed"). */
    private static function clearedLink(string $message): string
    {
        foreach (Tenant::CLEARED_LINKS as $table => $links) {
            foreach (array_keys($links) as $column) {
                if (str_contains($message, '`'.$table.'_'.Tenant::linkUser($column).'_check`')) {
                    return $column;
                }
            }
        }

        return 'foreign key';
    }

    private static function logged(QueryException $e): string
    {
        logger()->error('VetPal DB error: '.$e->getMessage());

        return __('A database error occurred. Please try again.');
    }
}
