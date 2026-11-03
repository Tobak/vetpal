<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a clinic's subscription ends (App\Services\SubscriptionService).
 *
 * The clinic cancels from its own settings and the subscription runs to the
 * end of the charging period it had already paid for: this is that instant —
 * the moment after the last day it works — and NULL for a clinic that has not
 * cancelled.
 *
 * It is a date and not a state because nothing in VetPal runs on a schedule:
 * whether the subscription is over is READ from it (the lock, the bills, the
 * page), never applied to the row by a job. The same column is what the grace
 * period is counted from before the records are deleted
 * (vetpal:purge-ended), and buying a plan clears it — coming back is a new
 * subscription.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('ends_at')->nullable()->after('plan');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('ends_at');
        });
    }
};
