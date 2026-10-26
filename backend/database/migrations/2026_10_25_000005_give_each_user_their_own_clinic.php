<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Each user has a clinic of their own (see App\Support\Tenant): every clinic
 * table gets user_id, records are keyed by (user_id, code) so every user
 * numbers from O001, values that must be unique are unique per user, and
 * every link includes the user — the database refuses a link to another
 * user's record. Links that are only cleared when the linked record goes
 * (a visit's appointment…) carry their own copy of the user, which the
 * database can clear; a CHECK keeps it equal to the row's user.
 *
 * Records already here belong to the first user (the one who has used
 * VetPal so far).
 */
return new class extends Migration
{
    /** [table => primary key]: records with a code; the others have an ID of their own. */
    private const CODED = [
        'owners' => 'owner_id', 'species' => 'species_id', 'breeds' => 'breed_id', 'patients' => 'patient_id',
        'veterinarians' => 'veterinarian_id', 'appointments' => 'appointment_id', 'clinical_history' => 'record_id',
        'reminders' => 'reminder_id', 'medications' => 'medication_id', 'products' => 'product_id',
        'stock_batches' => 'batch_id', 'stock_usage' => 'usage_id',
    ];

    private const NUMBERED = ['notifications', 'attachments', 'import_mappings'];

    /** [table, column, linked table, linked key, on delete] */
    private const LINKS = [
        ['breeds', 'species_id', 'species', 'species_id', 'cascade'],
        ['patients', 'owner_id', 'owners', 'owner_id', 'cascade'],
        ['patients', 'species_id', 'species', 'species_id', 'cascade'],
        ['patients', 'breed_id', 'breeds', 'breed_id', 'cascade'],
        ['appointments', 'patient_id', 'patients', 'patient_id', 'cascade'],
        ['appointments', 'veterinarian_id', 'veterinarians', 'veterinarian_id', 'cascade'],
        ['clinical_history', 'patient_id', 'patients', 'patient_id', 'cascade'],
        ['clinical_history', 'appointment_id', 'appointments', 'appointment_id', 'set null'],
        ['reminders', 'patient_id', 'patients', 'patient_id', 'cascade'],
        ['notifications', 'reminder_id', 'reminders', 'reminder_id', 'cascade'],
        ['notifications', 'patient_id', 'patients', 'patient_id', 'cascade'],
        ['medications', 'patient_id', 'patients', 'patient_id', 'cascade'],
        ['medications', 'record_id', 'clinical_history', 'record_id', 'set null'],
        ['stock_batches', 'product_id', 'products', 'product_id', 'cascade'],
        ['stock_usage', 'record_id', 'clinical_history', 'record_id', 'cascade'],
        ['stock_usage', 'product_id', 'products', 'product_id', 'cascade'],
        ['stock_usage', 'batch_id', 'stock_batches', 'batch_id', 'set null'],
        ['attachments', 'patient_id', 'patients', 'patient_id', 'cascade'],
        ['attachments', 'record_id', 'clinical_history', 'record_id', 'set null'],
    ];

    /** Unique values, now per user: [table => [index name => columns]] (names kept: they name the field in errors). */
    private const UNIQUE = [
        'owners' => ['owners_vat_number_unique' => ['vat_number']],
        'species' => ['species_name_unique' => ['name']],
        'breeds' => ['breeds_species_id_name_unique' => ['species_id', 'name']],
        'patients' => ['patients_microchip_unique' => ['microchip']],
        'veterinarians' => ['veterinarians_license_number_unique' => ['license_number']],
        'notifications' => ['notifications_reminder_id_due_date_unique' => ['reminder_id', 'due_date']],
        'import_mappings' => ['import_mappings_signature_table_name_unique' => ['signature', 'table_name']],
    ];

    public function up(): void
    {
        $tables = [...array_keys(self::CODED), ...self::NUMBERED];
        $first = DB::table('users')->min('id');
        foreach ($tables as $t) {
            if ($first === null && DB::table($t)->exists()) {
                throw new RuntimeException("$t has records but there is no user to give them to: create a login first.");
            }
        }

        $this->dropLinks($tables);
        foreach ($tables as $t) {
            $after = self::CODED[$t] ?? 'id';
            DB::statement("ALTER TABLE `$t` ADD `user_id` BIGINT UNSIGNED NULL AFTER `$after`");
            DB::table($t)->update(['user_id' => $first]);
            DB::statement("ALTER TABLE `$t` MODIFY `user_id` BIGINT UNSIGNED NOT NULL");
            DB::statement("ALTER TABLE `$t` ADD CONSTRAINT `{$t}_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE");
            if (isset(self::CODED[$t])) {
                DB::statement("ALTER TABLE `$t` DROP PRIMARY KEY, ADD PRIMARY KEY (`user_id`, `".self::CODED[$t].'`)');
            }
            foreach (self::UNIQUE[$t] ?? [] as $name => $columns) {
                DB::statement("ALTER TABLE `$t` DROP INDEX `$name`, ADD UNIQUE `$name` (`user_id`, `".implode('`, `', $columns).'`)');
            }
        }
        foreach (self::LINKS as [$t, $column, $linked, $key, $onDelete]) {
            if ($onDelete === 'set null') {
                // The user copy for a link the database clears (it can't clear user_id itself).
                $user = preg_replace('/_id$/', '', $column).'_user_id';
                DB::statement("ALTER TABLE `$t` ADD `$user` BIGINT UNSIGNED NULL AFTER `$column`");
                DB::table($t)->whereNotNull($column)->update([$user => DB::raw('user_id')]);
                DB::statement("ALTER TABLE `$t` ADD CONSTRAINT `{$t}_{$user}_check` CHECK ((`$column` IS NULL) = (`$user` IS NULL) AND (`$user` IS NULL OR `$user` = `user_id`))");
                $local = "`$user`, `$column`";
            } else {
                $local = "`user_id`, `$column`";
            }
            DB::statement("ALTER TABLE `$t` ADD CONSTRAINT `{$t}_{$column}_foreign` FOREIGN KEY ($local) REFERENCES `$linked` (`user_id`, `$key`) ON DELETE ".strtoupper($onDelete).' ON UPDATE CASCADE');
        }
    }

    /** Back to one clinic: only while a single user has records (codes must not repeat). */
    public function down(): void
    {
        $tables = [...array_keys(self::CODED), ...self::NUMBERED];
        foreach ($tables as $t) {
            if (DB::table($t)->distinct()->count('user_id') > 1) {
                throw new RuntimeException("$t has records of several users: they can't be put back into one clinic.");
            }
        }
        $this->dropLinks($tables);
        foreach (self::LINKS as [$t, $column, , , $onDelete]) {
            if ($onDelete === 'set null') {
                $user = preg_replace('/_id$/', '', $column).'_user_id';
                DB::statement("ALTER TABLE `$t` DROP CONSTRAINT `{$t}_{$user}_check`, DROP COLUMN `$user`");
            }
        }
        foreach ($tables as $t) {
            foreach (self::UNIQUE[$t] ?? [] as $name => $columns) {
                DB::statement("ALTER TABLE `$t` DROP INDEX `$name`, ADD UNIQUE `$name` (`".implode('`, `', $columns).'`)');
            }
            if (isset(self::CODED[$t])) {
                DB::statement("ALTER TABLE `$t` DROP PRIMARY KEY, ADD PRIMARY KEY (`".self::CODED[$t].'`)');
            }
            DB::statement("ALTER TABLE `$t` DROP COLUMN `user_id`");
        }
        foreach (self::LINKS as [$t, $column, $linked, $key, $onDelete]) {
            DB::statement("ALTER TABLE `$t` ADD CONSTRAINT `{$t}_{$column}_foreign` FOREIGN KEY (`$column`) REFERENCES `$linked` (`$key`) ON DELETE ".strtoupper($onDelete).' ON UPDATE CASCADE');
        }
    }

    /** Drop every link between clinic tables and to users (except a file's uploader), and the indexes they had. */
    private function dropLinks(array $tables): void
    {
        $links = DB::select("SELECT TABLE_NAME AS t, CONSTRAINT_NAME AS c FROM information_schema.REFERENTIAL_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME IN ('".implode("','", $tables)."') AND CONSTRAINT_NAME <> 'attachments_uploaded_by_foreign'");
        foreach ($links as $l) {
            DB::statement("ALTER TABLE `$l->t` DROP FOREIGN KEY `$l->c`");
            $index = DB::select('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$l->t, $l->c]);
            if ($index) {
                DB::statement("ALTER TABLE `$l->t` DROP INDEX `$l->c`");
            }
        }
    }
};
