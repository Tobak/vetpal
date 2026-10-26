<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;

/**
 * Rebuilds the 'legacy' connection's database — in tests the throwaway
 * vetpal_test_legacy from .env.testing (LEGACY_DB_DATABASE), created by
 * tests/bootstrap.php — with the clinic tables and no rows. The real
 * `vetpal` database is never touched (Tests\TestCase guards the name).
 */
trait UsesLegacyDatabase
{
    protected function setUpLegacyDatabase(): void
    {
        // Parallel runs: each worker gets its own copy (vetpal_test_legacy_1, _2, …), like Laravel
        // does for the main test database, so workers never rebuild each other's tables.
        if ($token = ParallelTesting::token()) {
            $database = config('database.connections.legacy.database').'_'.$token;
            DB::statement("CREATE DATABASE IF NOT EXISTS `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            config(['database.connections.legacy.database' => $database]);
            DB::purge('legacy');
        }
        Artisan::call('migrate:fresh', [
            '--database' => 'legacy',
            '--path' => 'database/migrations/2026_10_21_000001_create_vetpal_tables.php',
            '--force' => true,
        ]);
    }

    /** Rows in the legacy database, parents first. */
    protected function insertLegacy(string $table, array $rows): void
    {
        DB::connection('legacy')->table($table)->insert($rows);
    }

    /** A small legacy clinic: one owner, one dog (species/breed rows included), one appointment. */
    protected function seedLegacyClinic(): void
    {
        $this->insertLegacy('owners', [['owner_id' => 'O001', 'name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com', 'phone' => '306900000001', 'address' => 'Θεσσαλονίκη']]);
        $this->insertLegacy('species', [['species_id' => 'S001', 'name' => 'Σκύλος', 'name_en' => 'Dog']]);
        $this->insertLegacy('breeds', [['breed_id' => 'B001', 'species_id' => 'S001', 'name' => 'Ημίαιμο', 'name_en' => 'Mixed']]);
        $this->insertLegacy('patients', [['patient_id' => 'P001', 'owner_id' => 'O001', 'name' => 'Λούνα', 'species_id' => 'S001', 'breed_id' => 'B001', 'sex' => 'Female', 'date_of_birth' => '2021-04-12', 'microchip' => 'GR1']]);
        $this->insertLegacy('veterinarians', [['veterinarian_id' => 'V001', 'name' => 'Δρ. Κωστόπουλος', 'status' => 'active']]);
        $this->insertLegacy('appointments', [['appointment_id' => 'A001', 'patient_id' => 'P001', 'start_time' => '2026-10-20 09:00:00', 'status' => 'completed', 'veterinarian_id' => 'V001']]);
        $this->insertLegacy('clinical_history', [['record_id' => 'H001', 'patient_id' => 'P001', 'appointment_id' => 'A001', 'visit_date' => '2026-10-20', 'diagnosis' => 'Υγιές']]);
    }
}
