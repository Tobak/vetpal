<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An owner's Greek VAT number (ΑΦΜ): 9 digits, one owner each. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('owners', function (Blueprint $table) {
            $table->string('vat_number', 9)->nullable()->unique()->after('phone');
        });
    }

    public function down(): void
    {
        Schema::table('owners', function (Blueprint $table) {
            $table->dropUnique(['vat_number']);
            $table->dropColumn('vat_number');
        });
    }
};
