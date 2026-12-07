<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **The quick start, put away** (App\Services\QuickStartService): the card
 * on a new clinic's dashboard that walks its account holder through the
 * first things to set up, until they hide it.
 *
 * Every account there is today is **hidden** from the start: they have been
 * working in VetPal already, and a checklist appearing over a practice's
 * morning would be news about nothing. Only accounts opened from here on see
 * it. The person's own row, like `chat_seen_id`, and not mass assignable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('quick_start_hidden')->default(false)->after('told_count');
        });
        DB::table('users')->update(['quick_start_hidden' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('quick_start_hidden');
        });
    }
};
