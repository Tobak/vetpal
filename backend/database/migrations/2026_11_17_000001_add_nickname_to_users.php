<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What to call the reader. `users.name` is «your name or the clinic's» and is
 * as often a practice's as a person's («Δοκιμαστική Κλινική»), so it is the
 * one name the app can print on a letterhead and the one name it cannot greet
 * anybody by — the dashboard has been saying «Καλημέρα, Δοκιμαστική Κλινική»
 * since [228], and greeting by the first word of such a name is a name cut in
 * half rather than a first name, which is why that was never done.
 *
 * So the reader says it themselves, in a box of their own: «Μαρία». Short
 * (50 characters is a first name, not a letterhead) and nullable — empty is
 * the normal state and the greeting falls back to the name above it.
 *
 * On the **signed-in** row and not the clinic's, unlike the practice's
 * details beside it: the plan, the letterhead and the people belong to the
 * account the clinic hangs off, but what to call whoever is reading is theirs
 * alone, and every colleague invited into the clinic has their own.
 *
 * The table is named literally for Larastan, as in every migration here
 * (SKILLS §7).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('nickname', 50)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('nickname');
        });
    }
};
