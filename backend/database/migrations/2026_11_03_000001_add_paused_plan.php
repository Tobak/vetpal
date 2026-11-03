<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A fifth plan: "paused" (App\Services\PlanService).
 *
 * A clinic that stops working for a while keeps every record and pays no plan
 * at all — only for the room its files take, in the same blocks extra space is
 * sold in. It is a plan and not a flag of its own precisely so that everything
 * around a plan goes on working untouched: the purchase, the payment page, the
 * charging period a plan change starts, the account's log and the bills read
 * back out of it.
 *
 * Priced €0 and carrying 0 GB of its own (App\Services\StorageService), so a
 * paused account's allowance is the blocks it holds and nothing more.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Written as a Blueprint and not as a DB::statement, unlike the trial's
        // own migration: Larastan reads a model's column types out of the
        // migrations, and a raw ALTER leaves it believing `plan` is still the
        // three values of 2026_10_26_000001 — so every comparison with 'paused'
        // (or 'trial') reads to it as impossible (SKILLS §7).
        Schema::table('users', function (Blueprint $table) {
            $table->enum('plan', ['trial', 'basic', 'clinic', 'pro', 'paused'])->default('basic')->change();
        });
    }

    public function down(): void
    {
        // A paused account has to be on something the column still allows; Basic
        // is what the enum itself falls back to (and what the trial's own
        // migration does). Its blocks and its log are left alone: they are the
        // record of what it paid, and nothing here can know what it was before.
        DB::table('users')->where('plan', 'paused')->update(['plan' => 'basic']);
        Schema::table('users', function (Blueprint $table) {
            $table->enum('plan', ['trial', 'basic', 'clinic', 'pro'])->default('basic')->change();
        });
    }
};
