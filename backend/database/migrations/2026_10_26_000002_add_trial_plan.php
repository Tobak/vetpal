<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** A "Trial" plan beside Basic, Clinic and Pro, set by administrators (new accounts still start on Basic). */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE `users` MODIFY `plan` ENUM('trial','basic','clinic','pro') NOT NULL DEFAULT 'basic'");
    }

    public function down(): void
    {
        DB::table('users')->where('plan', 'trial')->update(['plan' => 'basic']);
        DB::statement("ALTER TABLE `users` MODIFY `plan` ENUM('basic','clinic','pro') NOT NULL DEFAULT 'basic'");
    }
};
