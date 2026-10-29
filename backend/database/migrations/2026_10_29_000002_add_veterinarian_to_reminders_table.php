<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The vet a reminder is for, so the dashboard's notifications say whose
 * patient is due. Optional, as on an appointment.
 *
 * Unlike an appointment, a reminder is the pet's schedule rather than the
 * vet's diary: deleting a vet must not take a pet's vaccine date with it, so
 * the link is only cleared ('set null'). A link includes the user and the
 * database can't clear user_id (the row's own), so it carries its own copy of
 * it — veterinarian_user_id, which App\Support\Tenant keeps equal to user_id
 * (see Tenant::CLEARED_LINKS).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE `reminders`
            ADD `veterinarian_id` VARCHAR(30) NULL AFTER `patient_id`,
            ADD `veterinarian_user_id` BIGINT UNSIGNED NULL AFTER `veterinarian_id`');
        DB::statement('ALTER TABLE `reminders` ADD CONSTRAINT `reminders_veterinarian_id_foreign`
            FOREIGN KEY (`veterinarian_user_id`, `veterinarian_id`) REFERENCES `veterinarians` (`user_id`, `veterinarian_id`)
            ON DELETE SET NULL ON UPDATE CASCADE');
    }

    public function down(): void
    {
        Schema::table('reminders', function ($t) {
            $t->dropForeign('reminders_veterinarian_id_foreign');
            $t->dropColumn(['veterinarian_id', 'veterinarian_user_id']);
        });
    }
};
