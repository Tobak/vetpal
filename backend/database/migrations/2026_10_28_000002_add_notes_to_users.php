<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What whoever runs VetPal wants to remember about an account — what was
 * agreed, who to call, why it has extra space. Written and read only in the
 * administration pages: the clinic never sees it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->text('notes')->nullable()->after('storage_limit');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('notes');
        });
    }
};
