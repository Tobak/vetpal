<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * **What one of VetPal's own people wrote is signed by the role** [339], not
 * by the account's name.
 *
 * The forum is four forums now [335], and the platform's administrator writes
 * in all of them — its welcome is in every one [338] — while the account is
 * called «Διαχειριστής». So the English, Spanish and Italian forums read a
 * Greek word over the «VetPal» pill. A role can be translated where a name
 * cannot: `App\Services\ForumService` now signs `staff` rows with
 * `STAFF_NAME` («Administrator», English, as a board's name is) and the
 * browser draws it through its dictionaries.
 *
 * This brings the rows written before that rule under it. Only `staff` rows
 * are touched; nobody else's name changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('forum_posts')->where('staff', true)->update(['author_name' => 'Administrator']);
        DB::table('forum_replies')->where('staff', true)->update(['author_name' => 'Administrator']);
    }

    public function down(): void
    {
        // The account names these rows carried are not kept anywhere to put back.
    }
};
