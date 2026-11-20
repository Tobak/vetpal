<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The barcode on a material's pack (its GTIN), so that scanning the pack on a
 * new batch or in a visit names the material by itself (App\Support\Gs1,
 * StockService::scan). One material per barcode in a clinic: unique with the
 * clinic, and nullable, a material without one being the usual case.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('gtin', 14)->nullable()->after('unit');
            $table->unique(['user_id', 'gtin']);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'gtin']);
            $table->dropColumn('gtin');
        });
    }
};
