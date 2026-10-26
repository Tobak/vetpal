<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Materials management: products (vaccines, medicines, consumables…) with
 * their stock and the minimum that raises a dashboard alert; their batches
 * (lot number, expiry date, how many are left); and what each visit used.
 * Saving a batch or a use moves the stock (App\Services\StockService).
 * Stock columns are signed so an adjustment below zero is clamped by the
 * app (GREATEST(…, 0)) instead of failing as an unsigned overflow.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $t) {
            $t->string('product_id', 30)->primary();
            $t->string('name', 150);
            $t->enum('category', ['vaccine', 'medicine', 'controlled', 'consumable', 'food', 'other']);
            $t->string('unit', 30)->nullable();                     // doses, ml, tablets…
            $t->integer('stock')->default(0);
            $t->integer('min_stock')->default(0);                   // 0: no low-stock alert
            $t->text('notes')->nullable();
        });

        Schema::create('stock_batches', function (Blueprint $t) {
            $t->string('batch_id', 30)->primary();
            $t->string('product_id', 30);
            $t->string('lot_number', 60);
            $t->date('expiry_date')->nullable();
            $t->date('received_date')->nullable();
            $t->integer('received_quantity');
            $t->integer('quantity')->nullable();                    // left in stock; empty on create = all received
            $t->text('notes')->nullable();
            $t->index('expiry_date');
            $t->foreign('product_id')->references('product_id')->on('products')->cascadeOnUpdate()->cascadeOnDelete();
        });

        Schema::create('stock_usage', function (Blueprint $t) {
            $t->string('usage_id', 30)->primary();
            $t->string('record_id', 30);                            // the visit
            $t->string('product_id', 30);
            $t->string('batch_id', 30)->nullable();                 // the lot used, if tracked
            $t->integer('quantity');
            $t->text('notes')->nullable();
            $t->foreign('record_id')->references('record_id')->on('clinical_history')->cascadeOnUpdate()->cascadeOnDelete();
            $t->foreign('product_id')->references('product_id')->on('products')->cascadeOnUpdate()->cascadeOnDelete();
            // A deleted (discarded) batch keeps the visit's record of the use.
            $t->foreign('batch_id')->references('batch_id')->on('stock_batches')->cascadeOnUpdate()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_usage');
        Schema::dropIfExists('stock_batches');
        Schema::dropIfExists('products');
    }
};
