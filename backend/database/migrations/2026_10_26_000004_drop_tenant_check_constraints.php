<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Drop the CHECK constraints that kept a link's copy of the user equal to
 * the row's own user (clinical_history.appointment_user_id and the like,
 * added by 2026_10_25_000005_give_each_user_their_own_clinic).
 *
 * MySQL refuses a CHECK on a column that a foreign key clears or cascades
 * (error 3823), so a database created on MySQL could never have them, and a
 * dump taken from MariaDB could not be restored onto MySQL: the four tables
 * were silently skipped. One schema on every engine is worth more than the
 * constraint — App\Support\Tenant sets the copy, and the link's own foreign
 * key still refuses a record of another user.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ($this->checks() as $check) {
            DB::statement("ALTER TABLE `$check->t` DROP CONSTRAINT `$check->c`");
        }
    }

    /** Not put back: MySQL cannot hold these, and that is why they go. */
    public function down(): void {}

    /**
     * The clinic CHECK constraints this database still has — none on MySQL.
     * Only ours: MariaDB keeps a CHECK of its own for every json column.
     */
    private function checks(): array
    {
        return DB::select("SELECT TABLE_NAME AS t, CONSTRAINT_NAME AS c FROM information_schema.TABLE_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'CHECK'
              AND CONSTRAINT_NAME LIKE '%\_user\_id\_check'");
    }
};
