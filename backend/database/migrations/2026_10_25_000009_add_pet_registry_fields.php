<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The rest of what the National Companion Animal Registry (pet.gov.gr)
 * records about an animal (law 4830/2021, art. 4 par. 3) and its owner's
 * contact details, so a vet has all of it at hand when registering there.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE `patients`
            ADD `breed_note` VARCHAR(255) NULL AFTER `breed_id`,
            ADD `mother_microchip` VARCHAR(30) NULL AFTER `passport_number`,
            ADD `sample_sent_on` DATE NULL AFTER `sterilized_on`,
            ADD `sample_code` VARCHAR(50) NULL AFTER `sample_sent_on`,
            ADD `rabies_vaccinated_on` DATE NULL AFTER `mother_microchip`,
            ADD `serious_disease` ENUM('rabies','leishmaniasis','other') NULL AFTER `rabies_vaccinated_on`,
            ADD `serious_disease_other` VARCHAR(100) NULL AFTER `serious_disease`,
            ADD `disease_tested_on` DATE NULL AFTER `serious_disease_other`,
            ADD `antibody_titer` VARCHAR(30) NULL AFTER `disease_tested_on`,
            ADD `hereditary_conditions` VARCHAR(255) NULL AFTER `antibody_titer`,
            ADD `mutilated` ENUM('yes','no') NULL AFTER `hereditary_conditions`,
            ADD `special_features` TEXT NULL AFTER `mutilated`,
            ADD `special_role` ENUM('breeding','assistance','working','therapy') NULL AFTER `special_features`,
            ADD `breeding_approval` VARCHAR(50) NULL AFTER `special_role`,
            ADD `died_on` DATE NULL AFTER `breeding_approval`");
        DB::statement('ALTER TABLE `owners`
            ADD `landline` VARCHAR(30) NULL AFTER `phone`,
            ADD `municipality` VARCHAR(100) NULL AFTER `address`,
            ADD `postal_code` VARCHAR(10) NULL AFTER `municipality`');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE `patients` DROP COLUMN `breed_note`, DROP COLUMN `mother_microchip`, DROP COLUMN `sample_sent_on`,
            DROP COLUMN `sample_code`, DROP COLUMN `rabies_vaccinated_on`, DROP COLUMN `serious_disease`, DROP COLUMN `serious_disease_other`,
            DROP COLUMN `disease_tested_on`, DROP COLUMN `antibody_titer`, DROP COLUMN `hereditary_conditions`, DROP COLUMN `mutilated`,
            DROP COLUMN `special_features`, DROP COLUMN `special_role`, DROP COLUMN `breeding_approval`, DROP COLUMN `died_on`');
        DB::statement('ALTER TABLE `owners` DROP COLUMN `landline`, DROP COLUMN `municipality`, DROP COLUMN `postal_code`');
    }
};
