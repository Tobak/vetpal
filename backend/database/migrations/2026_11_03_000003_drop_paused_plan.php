<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The "paused" plan out again: pausing a subscription is gone from VetPal, and
 * what is left is leaving it (App\Services\SubscriptionService), which needs no
 * plan of its own.
 *
 * Any account still on it goes to Basic, which is what the column itself falls
 * back to. Its blocks and its log are left alone: they are the record of what
 * it paid, and nothing here can know what it was on before.
 *
 * Written as a Blueprint and not as a raw ALTER for the reason
 * 2026_11_03_000001 was: Larastan reads a model's column types out of the
 * migrations, and a raw statement would leave it believing `paused` is still
 * one of them (SKILLS §7).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('plan', 'paused')->update(['plan' => 'basic']);
        Schema::table('users', function (Blueprint $table) {
            $table->enum('plan', ['trial', 'basic', 'clinic', 'pro'])->default('basic')->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('plan', ['trial', 'basic', 'clinic', 'pro', 'paused'])->default('basic')->change();
        });
    }
};
