<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One table of payments, not one per thing sold.
 *
 * `sms_orders` arrived with the payment page and held packages of SMS alone.
 * Space is now bought the same way — picked on the settings page, paid for at
 * the same page, and only then added — so the table becomes `orders` and each
 * row says which kind it is. Two kinds of purchase sharing one lifecycle is
 * the point: "paying is one conditional UPDATE" lives in one place and can't
 * drift apart (App\Services\OrderService).
 *
 * What a row is for lives in the columns of its kind: `sms` for a package,
 * and for space `gb` (the room the clinic asked for, which is also its
 * allowance) with `blocks` (what it is charged for, and what the price was
 * worked out from). Both are nullable because a row is one kind or the other,
 * and no CHECK constraint says so: MySQL and MariaDB have to take the same
 * schema (SKILLS §2), so the rule is PHP's.
 *
 * `price_cents` is still what was quoted and still never read by billing. A
 * period's space is reconstructed from the account's log like every other
 * rate, and the up-front payment is that same money paid early — the rest of
 * the period the space is taken on in — never a second charge beside it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::rename('sms_orders', 'orders');
        Schema::table('orders', function (Blueprint $table) {
            $table->string('kind', 10)->default('sms')->after('user_id');
            $table->decimal('gb', 10, 2)->nullable()->after('sms');
            $table->unsignedInteger('blocks')->nullable()->after('gb');
            // A space order carries no number of messages.
            $table->unsignedInteger('sms')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Rows of the kind the old table had no columns for go first: there is
        // nowhere to put them back to.
        DB::table('orders')->where('kind', 'space')->delete();
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['kind', 'gb', 'blocks']);
            $table->unsignedInteger('sms')->nullable(false)->change();
        });
        Schema::rename('orders', 'sms_orders');
    }
};
