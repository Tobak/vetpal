<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Blocks of extra space the clinic has bought (App\Services\StorageService::BLOCK_GB
 * each), which is what it is charged for on top of its plan.
 *
 * Kept apart from storage_limit on purpose: an administrator giving an account
 * more room — to help it out, to hold a migration, while something is sorted —
 * must not start charging it. Only the clinic choosing more space in its own
 * settings changes this.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->unsignedInteger('paid_blocks')->default(0)->after('storage_limit');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('paid_blocks');
        });
    }
};
