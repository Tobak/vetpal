<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How much room an account's files may take. NULL means "whatever the plan
 * comes with" (App\Services\StorageService::PLAN_GB); a number is that one
 * account's own allowance in bytes, set by an administrator — so a clinic
 * that needs more space doesn't have to change plan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->unsignedBigInteger('storage_limit')->nullable()->after('plan');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('storage_limit');
        });
    }
};
