<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The session a person signed in on last [285] — one column, written at every
 * sign-in, read only while the site is set to **one login per account**
 * (App\Http\Middleware\EnsureSingleSession, the admin panel's own switch).
 *
 * A stamp on the row and not a count of the `sessions` table: whoever signs in
 * last is the one holding the account, which is a single value and so cannot
 * disagree with itself, and it is the only way the device that is being put
 * out can be **told why**. Deleting the other sessions rows — what a password
 * change does (App\Repositories\UserRepository::endOtherSessions) — leaves the
 * other device anonymous on its next request, with nothing to say beyond «your
 * session has ended».
 *
 * Nullable, and null means «nothing to compare»: every session open when this
 * shipped goes on working until its owner signs in again.
 *
 * The table is named literally for Larastan, as in every migration here
 * (SKILLS §7).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('session_id')->nullable()->after('remember_token');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('session_id');
        });
    }
};
