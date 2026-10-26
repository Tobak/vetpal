<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The pet's weight at a visit, in kg with two decimals (12.50). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinical_history', function (Blueprint $t) {
            $t->decimal('weight_kg', 6, 2)->nullable()->after('visit_date');
        });
    }

    public function down(): void
    {
        Schema::table('clinical_history', function (Blueprint $t) {
            $t->dropColumn('weight_kg');
        });
    }
};
