<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The third thing a clinic buys: its plan (App\Services\OrderService).
 *
 * `orders` already held a package of SMS and space on top of the plan, each
 * row saying which kind it is and carrying the columns of that kind. A plan
 * change adds `plan` — the plan being bought — and reuses the two space
 * columns beside it, because a downgrade may have to take space on in the same
 * purchase: the clinic's files have to fit in the plan it is moving to, and
 * `blocks` is what that costs (`gb` the room it leaves, for the page to show).
 *
 * Nullable, like `sms`, `gb` and `blocks`, and no CHECK constraint says which
 * kind needs which: one schema has to install on MySQL 8 as well as MariaDB
 * (SKILLS §2), so the rule is PHP's.
 *
 * `price_cents` keeps its meaning — what was quoted, never read by billing. A
 * plan order's figure is the whole of the new charging period that the payment
 * starts, which App\Services\BillingService::planUpFront works out afresh and
 * periods() then reconstructs from the account's log like every other rate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('plan', 10)->nullable()->after('kind');
        });
    }

    public function down(): void
    {
        // Rows of a kind the column is what describes go first: there is nothing
        // left to say what they were for (as the space rows of 000004).
        DB::table('orders')->where('kind', 'plan')->delete();
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('plan');
        });
    }
};
