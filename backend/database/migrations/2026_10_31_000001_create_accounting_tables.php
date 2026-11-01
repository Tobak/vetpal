<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The clinic's own books (Έσοδα/Έξοδα): a price list of services, the charges
 * a visit or an appointment ran up, one ledger entry per bill or expense, and
 * the payments against it. What a batch cost is a column on the batch, since
 * it is what the supplier's invoice said about that delivery.
 *
 * Amounts are decimal(10,2) and always positive: the direction is the entry's
 * 'kind' (income or expense), because App\Services\RecordService accepts no
 * minus sign in a decimal field. paid_amount and status are rollups the app
 * keeps from the payments (App\Services\LedgerService), as products.stock is
 * kept from batches and uses.
 *
 * These are the first clinic tables born multi-tenant: they are created in the
 * shape 2026_10_25_000005_give_each_user_their_own_clinic left the others in —
 * keyed (user_id, code), every link including the user, and a {column}_user_id
 * beside each link the database only clears (see App\Support\Tenant). No CHECK
 * constraints: MySQL refuses one on a column a foreign key clears.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('services', function (Blueprint $t) {
            $t->string('service_id', 30);
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('name', 150);
            $t->decimal('price', 10, 2);
            $t->unsignedTinyInteger('vat_rate')->default(24); // percent included in the price
            $t->text('notes')->nullable();
            $t->primary(['user_id', 'service_id']);
        });

        Schema::create('charges', function (Blueprint $t) {
            $t->string('charge_id', 30);
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('record_id', 30)->nullable();      // the visit it was charged on…
            $t->string('appointment_id', 30)->nullable(); // …or the appointment (exactly one)
            $t->string('service_id', 30)->nullable();     // the price-list line it came from
            $t->unsignedBigInteger('service_user_id')->nullable(); // cleared with service_id
            $t->string('description', 255);               // copied, so a deleted service leaves the history standing
            $t->integer('quantity')->default(1);
            $t->decimal('price', 10, 2);                  // copied from the service, then editable
            $t->unsignedTinyInteger('vat_rate')->default(0);
            $t->text('notes')->nullable();
            $t->primary(['user_id', 'charge_id']);
            // The line belongs to its visit or appointment and goes with it.
            $t->foreign(['user_id', 'record_id'], 'charges_record_id_foreign')
                ->references(['user_id', 'record_id'])->on('clinical_history')->cascadeOnUpdate()->cascadeOnDelete();
            $t->foreign(['user_id', 'appointment_id'], 'charges_appointment_id_foreign')
                ->references(['user_id', 'appointment_id'])->on('appointments')->cascadeOnUpdate()->cascadeOnDelete();
            // A line taken off the price list keeps its own description and price.
            $t->foreign(['service_user_id', 'service_id'], 'charges_service_id_foreign')
                ->references(['user_id', 'service_id'])->on('services')->cascadeOnUpdate()->nullOnDelete();
        });

        Schema::create('ledger_entries', function (Blueprint $t) {
            $t->string('entry_id', 30);
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->enum('kind', ['income', 'expense']);
            $t->date('entry_date');
            $t->enum('category', ['services', 'products', 'income_other',
                'materials', 'rent', 'salaries', 'utilities', 'equipment', 'tax', 'expense_other']);
            $t->string('description', 255);
            $t->decimal('amount', 10, 2);                  // gross, the VAT included
            $t->decimal('vat_amount', 10, 2)->default(0);
            $t->decimal('paid_amount', 10, 2)->default(0); // the sum of its payments
            $t->enum('status', ['unpaid', 'partly', 'paid']);
            $t->string('owner_id', 30)->nullable();        // who owes it
            $t->unsignedBigInteger('owner_user_id')->nullable();
            $t->string('record_id', 30)->nullable();       // the visit it was billed for…
            $t->unsignedBigInteger('record_user_id')->nullable();
            $t->string('appointment_id', 30)->nullable();  // …or the appointment…
            $t->unsignedBigInteger('appointment_user_id')->nullable();
            $t->string('batch_id', 30)->nullable();        // …or the delivery it paid for
            $t->unsignedBigInteger('batch_user_id')->nullable();
            $t->text('notes')->nullable();
            $t->primary(['user_id', 'entry_id']);
            $t->index(['user_id', 'entry_date']);
            $t->index(['user_id', 'status']);
            // Deleting an owner must not change last year's turnover, so this is the one
            // link in the app that does not take its records with it: the entry stays,
            // its description still reads, and it drops off the debtors report because
            // there is nobody left to chase.
            $t->foreign(['owner_user_id', 'owner_id'], 'ledger_entries_owner_id_foreign')
                ->references(['user_id', 'owner_id'])->on('owners')->cascadeOnUpdate()->nullOnDelete();
            // The money outlives a deleted visit, appointment or batch: only the link goes.
            $t->foreign(['record_user_id', 'record_id'], 'ledger_entries_record_id_foreign')
                ->references(['user_id', 'record_id'])->on('clinical_history')->cascadeOnUpdate()->nullOnDelete();
            $t->foreign(['appointment_user_id', 'appointment_id'], 'ledger_entries_appointment_id_foreign')
                ->references(['user_id', 'appointment_id'])->on('appointments')->cascadeOnUpdate()->nullOnDelete();
            $t->foreign(['batch_user_id', 'batch_id'], 'ledger_entries_batch_id_foreign')
                ->references(['user_id', 'batch_id'])->on('stock_batches')->cascadeOnUpdate()->nullOnDelete();
        });

        Schema::create('payments', function (Blueprint $t) {
            $t->string('payment_id', 30);
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('entry_id', 30);
            $t->date('paid_on');
            $t->decimal('amount', 10, 2);
            // 'write_off' closes a balance nobody will ever pay: it settles the entry and
            // belongs in no cash total, which is what writing a debt off actually is.
            $t->enum('method', ['cash', 'card', 'bank', 'write_off', 'other']);
            $t->text('notes')->nullable();
            $t->primary(['user_id', 'payment_id']);
            $t->index(['user_id', 'paid_on']);
            $t->foreign(['user_id', 'entry_id'], 'payments_entry_id_foreign')
                ->references(['user_id', 'entry_id'])->on('ledger_entries')->cascadeOnUpdate()->cascadeOnDelete();
        });

        // What the delivery cost, from the supplier's invoice: it becomes an expense.
        Schema::table('stock_batches', function (Blueprint $t) {
            $t->decimal('total_cost', 10, 2)->nullable()->after('quantity');
        });
    }

    public function down(): void
    {
        Schema::table('stock_batches', function (Blueprint $t) {
            $t->dropColumn('total_cost');
        });
        Schema::dropIfExists('payments');
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('charges');
        Schema::dropIfExists('services');
    }
};
