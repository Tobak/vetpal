<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What the National Companion Animal Registry (pet.gov.gr) also asks for
 * when a vet registers an animal: the date it was sterilized, its colour
 * and its pet passport number (unique within a clinic, like the microchip).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE `patients`
            ADD `sterilized_on` DATE NULL AFTER `sterilized`,
            ADD `color` VARCHAR(50) NULL AFTER `date_of_birth`,
            ADD `passport_number` VARCHAR(30) NULL AFTER `microchip`,
            ADD UNIQUE `patients_passport_number_unique` (`user_id`, `passport_number`)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE `patients` DROP INDEX `patients_passport_number_unique`,
            DROP COLUMN `sterilized_on`, DROP COLUMN `color`, DROP COLUMN `passport_number`');
    }
};
