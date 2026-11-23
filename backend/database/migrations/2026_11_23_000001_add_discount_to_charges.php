<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A discount on a billed line, as a percentage of its price × quantity. Kept
 * on the line, not on the bill: a clinic takes 10% off the vaccine and not the
 * consultation, and the VAT of a line is worked out from what the line comes
 * to (AccountingRepository::chargeTotals). 0 for every line already billed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('charges', function (Blueprint $table) {
            $table->unsignedTinyInteger('discount')->default(0)->after('price');
        });
    }

    public function down(): void
    {
        Schema::table('charges', function (Blueprint $table) {
            $table->dropColumn('discount');
        });
    }
};
