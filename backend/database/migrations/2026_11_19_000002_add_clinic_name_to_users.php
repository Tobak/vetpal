<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the **practice** is called [330].
 *
 * `users.name` has been «your name or the clinic's» since there was one name
 * to have: it heads a prescription, so a practice typed its own there, and the
 * dashboard could greet nobody by it ([236] gave the reader `nickname` for
 * that). The chat [327] asked the question the other way round — a message is
 * signed by a **person**, and signing one «Δοκιμαστική Κλινική» is the same
 * fault read from the other end.
 *
 * So the practice says its own name, in a box of its own, and `users.name`
 * goes back to being whoever holds the account. Nullable, and **empty falls
 * back to `name`** (App\Models\User::clinicName): that is every account that
 * existed before this column, which typed the clinic's name where the only
 * box was — nothing is migrated and nothing reads differently until an owner
 * fills it in.
 *
 * On the clinic's row, with the letterhead it belongs to and read through
 * App\Models\User::clinicRow(), so a colleague invited into the clinic reads
 * and prints the clinic's name and not their own. Only the account holder may
 * write it (App\Http\Middleware\EnsureClinicOwner on PUT /user/practice).
 *
 * 100 characters, as `name` is validated to be. The table is named literally
 * for Larastan, as in every migration here (SKILLS §7).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('clinic_name', 100)->nullable()->after('nickname');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('clinic_name');
        });
    }
};
