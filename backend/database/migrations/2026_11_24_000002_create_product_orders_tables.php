<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An owner ordering materials from the portal, to collect and pay for at the
 * clinic (App\Services\ProductOrderService).
 *
 * Like an appointment request it is an **ask** and not a sale: nothing moves
 * when it is written. The stock comes off and the income goes into the books
 * when the clinic hands it over (`collected`), and not before — a declined or
 * withdrawn order has touched nothing.
 *
 * It is the owner's, not one animal's: food and a lead are bought for a
 * household. So it hangs off the owner, cleared (never cascaded) if that row
 * is deleted, with the name kept — an order outlives the client, as the money
 * it became does.
 *
 * The lines are **copies**: the material's name, unit, price and VAT as they
 * were when the owner pressed the button, so a price changed tomorrow does
 * not change what somebody was told they would pay. The link to the material
 * is only cleared. They are not a Registry table: nobody types one, they are
 * read and written with their order alone.
 *
 * No CHECK constraints: MySQL refuses one on a column a foreign key clears.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_orders', function (Blueprint $t) {
            $t->string('order_id', 30);
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('owner_id', 30)->nullable();
            $t->unsignedBigInteger('owner_user_id')->nullable();
            $t->string('owner_name', 300)->nullable();
            $t->enum('status', ['pending', 'ready', 'collected', 'declined', 'withdrawn'])->default('pending');
            // What the owner wrote with it, one line; the clinic's own words are `note`.
            $t->string('message', 255)->nullable();
            $t->decimal('total', 10, 2)->default(0);
            // The entry in the books it became, once collected. Cleared if that
            // entry is ever deleted.
            $t->string('entry_id', 30)->nullable();
            $t->unsignedBigInteger('entry_user_id')->nullable();
            $t->text('note')->nullable();
            $t->dateTime('ordered_at')->nullable();
            $t->dateTime('ready_at')->nullable();
            $t->dateTime('answered_at')->nullable();
            $t->primary(['user_id', 'order_id']);
            // The clinic's queue, and the badge's COUNT over it.
            $t->index(['user_id', 'status', 'ordered_at']);
            $t->index(['user_id', 'owner_id']);
            $t->foreign(['owner_user_id', 'owner_id'], 'product_orders_owner_id_foreign')
                ->references(['user_id', 'owner_id'])->on('owners')->cascadeOnUpdate()->nullOnDelete();
            $t->foreign(['entry_user_id', 'entry_id'], 'product_orders_entry_id_foreign')
                ->references(['user_id', 'entry_id'])->on('ledger_entries')->cascadeOnUpdate()->nullOnDelete();
        });

        Schema::create('product_order_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('order_id', 30);
            $t->string('product_id', 30)->nullable();
            $t->unsignedBigInteger('product_user_id')->nullable();
            $t->string('product_name', 300);
            $t->string('unit', 255)->nullable();
            $t->unsignedInteger('quantity');
            $t->decimal('price', 10, 2);
            $t->unsignedTinyInteger('vat_rate')->default(0);
            $t->index(['user_id', 'order_id']);
            $t->foreign(['user_id', 'order_id'], 'product_order_lines_order_id_foreign')
                ->references(['user_id', 'order_id'])->on('product_orders')->cascadeOnUpdate()->cascadeOnDelete();
            $t->foreign(['product_user_id', 'product_id'], 'product_order_lines_product_id_foreign')
                ->references(['user_id', 'product_id'])->on('products')->cascadeOnUpdate()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_order_lines');
        Schema::dropIfExists('product_orders');
    }
};
