<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Administrators are permanently on the trial plan: we run VetPal, we don't
 * subscribe to it, and the trial carries the features we need to support a
 * clinic (plans.txt: the trial has what Clinic has). They are not charged
 * either (App\Services\BillingService).
 *
 * The accounts that are already administrators are moved onto it here; from
 * now on App\Console\Commands\MakeAdmin puts them there as it makes them, and
 * App\Services\AccountService keeps them there.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('is_admin', true)->where('plan', '!=', 'trial')->update(['plan' => 'trial']);
    }

    public function down(): void
    {
        // Nothing: what plan an administrator was on before it became one is not
        // kept anywhere, and it was never charged for it.
    }
};
