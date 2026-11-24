<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A material the owners may order from the portal
 * (App\Services\ProductOrderService): whether it is offered there, and what
 * it is sold at.
 *
 * On the material itself and not on a shop table of its own, because the
 * bag of food on the shelf is **one** count of stock: a second table would
 * count it twice, and the two counts would drift. `price` is what an owner
 * pays, VAT included, as a service's price is; the cost the clinic paid is
 * the batch's and is never shown to anybody outside it.
 *
 * Which materials may be offered at all is the validator's rule
 * (App\Services\StockService::rowErrors): nothing a prescription is needed
 * for — no medicine, vaccine or controlled drug, nothing antimicrobial.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->enum('portal', ['no', 'yes'])->default('no')->after('min_stock');
            $t->decimal('price', 10, 2)->nullable()->after('portal');
            $t->unsignedTinyInteger('vat_rate')->default(24)->after('price');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->dropColumn(['portal', 'price', 'vat_rate']);
        });
    }
};
