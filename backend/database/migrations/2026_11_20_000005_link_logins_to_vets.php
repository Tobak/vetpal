<?php

use App\Support\Registry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which of the clinic's vets a login is (App\Services\ClinicUserService [441]).
 *
 * `users.veterinarian_id` is the vet card a person signs in as. No foreign
 * key: a vet is keyed (user_id, veterinarian_id) by its clinic, and the
 * account holder's clinic_id is NULL, so there is no pair of columns on
 * `users` to point with. The link is read as nothing wherever the vet has
 * gone, checked as it is read.
 *
 * `clinic_invitations.veterinarian_id` is the vet an invitation was sent
 * from the card of, carried onto the account the link makes.
 *
 * No CHECK constraints (SKILLS §2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('veterinarian_id', Registry::ID_LENGTH)->nullable()->after('clinic_id');
        });
        Schema::table('clinic_invitations', function (Blueprint $table) {
            $table->string('veterinarian_id', Registry::ID_LENGTH)->nullable()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('veterinarian_id');
        });
        Schema::table('clinic_invitations', function (Blueprint $table) {
            $table->dropColumn('veterinarian_id');
        });
    }
};
