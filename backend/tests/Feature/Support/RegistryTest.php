<?php

namespace Tests\Feature\Support;

use App\Support\Registry;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The Registry must match the real database schema the migrations build —
 * where every table is per user (App\Support\Tenant): user_id in the key
 * and in every link.
 */
class RegistryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Columns the app keeps itself, beside the fields: nothing types them into
     * a form, so they are not Registry fields on purpose — when the owner was
     * last told about an appointment (App\Services\NotifyService), and whether
     * they have confirmed their email address, with the one-time link that is
     * out for it (App\Services\OwnerEmailService). Every other column of a
     * Registry table must be a field.
     */
    private const APP_COLUMNS = [
        'appointments' => ['sms_sent_at', 'email_sent_at', 'vet_invited_at', 'vet_invited_to', 'vet_invited_name'],
        // When the owner asked and when the clinic answered: stamps the app
        // writes, as the two above are, and nothing types into them.
        'appointment_requests' => ['requested_at', 'answered_at'],
        // The same two, and when it was set aside.
        'product_orders' => ['ready_at', 'answered_at'],
        'owners' => ['email_confirmed_as', 'email_confirmed_at', 'email_token', 'email_token_for', 'email_token_at'],
    ];

    public function test_every_table_and_field_exists_in_the_database(): void
    {
        foreach (Registry::TABLES as $table => $m) {
            $this->assertTrue(Schema::hasTable($table), "table $table");
            // Beside the fields: the user, the user copy of each link the database
            // clears, and the name a row keeps of a cleared link's record once that
            // record is deleted (the Registry's 'keeps_name').
            $userColumns = ['user_id', ...array_map([Tenant::class, 'linkUser'], array_keys(Tenant::CLEARED_LINKS[$table] ?? [])),
                ...array_values(Registry::keptNames($table))];
            $this->assertEqualsCanonicalizing([...array_keys($m['fields']), ...$userColumns, ...self::APP_COLUMNS[$table] ?? []],
                Schema::getColumnListing($table), "columns of $table");
        }
    }

    public function test_primary_keys_and_foreign_keys_match(): void
    {
        foreach (Registry::TABLES as $table => $m) {
            $primary = collect(Schema::getIndexes($table))->firstWhere('primary', true);
            $this->assertSame(['user_id', $m['pk']], $primary['columns'], "primary key of $table: codes are per user");

            // Each link: [its columns] => [linked table, linked columns]. The user is always part of it.
            $foreign = collect(Schema::getForeignKeys($table))->mapWithKeys(fn ($fk) => [implode(',', $fk['columns']) => [$fk['foreign_table'], $fk['foreign_columns']]])->all();
            $this->assertSame(['users', ['id']], $foreign['user_id'] ?? null, "$table belongs to a user");
            foreach ($m['fields'] as $col => $f) {
                if ($f['type'] === 'fk') {
                    $user = isset(Tenant::CLEARED_LINKS[$table][$col]) ? Tenant::linkUser($col) : 'user_id';
                    $refPk = Registry::get($f['ref'])['pk'];
                    $this->assertSame([$f['ref'], ['user_id', $refPk]], $foreign["$user,$col"] ?? null, "foreign key $table.$col");
                }
            }
        }
    }

    public function test_enum_options_match_the_database_enum_values(): void
    {
        foreach (Registry::TABLES as $table => $m) {
            foreach ($m['fields'] as $col => $f) {
                if ($f['type'] !== 'enum') {
                    continue;
                }
                $type = DB::selectOne('SELECT COLUMN_TYPE AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $col])->t;
                preg_match_all("/'([^']*)'/", $type, $values);
                $this->assertSame(array_map('strval', array_keys($f['options'])), $values[1], "$table.$col");
            }
        }
    }
}
