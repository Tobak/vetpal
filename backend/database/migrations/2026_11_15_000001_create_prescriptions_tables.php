<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Veterinary prescriptions (κτηνιατρική συνταγή) and the medicines on them.
 *
 * A written prescription is what the law asks for whenever a
 * prescription-only medicine is **supplied** rather than given by the vet on
 * the spot — Reg. (EU) 2019/6 art. 34 (every antimicrobial is one) and art.
 * 105, which also says what it must carry and how long it is good for: five
 * days for an antimicrobial, three weeks otherwise. The state's own platform
 * (ΚΥΑ 407523/2024) is for food-producing animals alone and lets no software
 * near it, so for a small-animal clinic this document is the clinic's own to
 * write and to keep — five years at least. Nothing here talks to gov.gr; for
 * a food animal the prescription is issued there and only its code is written
 * down here (`state_code`), exactly as a pet's registry details are copied
 * rather than sent (shared/pet-gov-summary.ts).
 *
 * `valid_until` is a rollup the app keeps from the medicines, as
 * ledger_entries.paid_amount is kept from the payments
 * (App\Services\PrescriptionService): the law sets it, not the clinic, so the
 * Registry calls it readonly and nothing types into it.
 *
 * In the shape every clinic table has: keyed (user_id, code), every link
 * including the user, and a {column}_user_id beside each link the database
 * only clears (App\Support\Tenant::CLEARED_LINKS) with a {column}_name beside
 * that, where the name of a deleted record is kept (the Registry's
 * 'keeps_name'). What was prescribed outlives the pet, the vet and the visit
 * it was written at, and still says what it was about — the rule [186] drew
 * for visits and charges. No CHECK constraints: MySQL refuses one on a column
 * a foreign key clears.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prescriptions', function (Blueprint $t) {
            $t->string('prescription_id', 30);
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The animal, its vet and the visit it was written at: cleared, never cascaded.
            $t->string('patient_id', 30)->nullable();
            $t->unsignedBigInteger('patient_user_id')->nullable();
            $t->string('patient_name', 300)->nullable();
            $t->string('veterinarian_id', 30)->nullable();
            $t->unsignedBigInteger('veterinarian_user_id')->nullable();
            $t->string('veterinarian_name', 300)->nullable();
            $t->string('record_id', 30)->nullable();
            $t->unsignedBigInteger('record_user_id')->nullable();
            $t->string('record_name', 300)->nullable();
            $t->date('issued_on');
            // Worked out from the medicines, never typed (see the note above).
            $t->date('valid_until')->nullable();
            // Prescribed under the cascade (Reg. 2019/6 art. 112–114): the
            // document has to say so, so the sheet prints the statement.
            $t->enum('cascade_use', ['no', 'yes'])->default('no');
            // The code of the prescription issued on gov.gr, for a food animal.
            $t->string('state_code', 60)->nullable();
            $t->text('notes')->nullable();
            $t->primary(['user_id', 'prescription_id']);
            $t->index(['user_id', 'issued_on']);
            $t->foreign(['patient_user_id', 'patient_id'], 'prescriptions_patient_id_foreign')
                ->references(['user_id', 'patient_id'])->on('patients')->cascadeOnUpdate()->nullOnDelete();
            $t->foreign(['veterinarian_user_id', 'veterinarian_id'], 'prescriptions_veterinarian_id_foreign')
                ->references(['user_id', 'veterinarian_id'])->on('veterinarians')->cascadeOnUpdate()->nullOnDelete();
            $t->foreign(['record_user_id', 'record_id'], 'prescriptions_record_id_foreign')
                ->references(['user_id', 'record_id'])->on('clinical_history')->cascadeOnUpdate()->nullOnDelete();
        });

        Schema::create('prescription_items', function (Blueprint $t) {
            $t->string('item_id', 30);
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            // A line belongs to its prescription and goes with it, as a charge
            // goes with its visit: on its own it is not a thing a clinic keeps.
            $t->string('prescription_id', 30);
            // The material it came off the shelf as, if the clinic stocks it:
            // the line keeps its own name and strength either way, so a
            // prescription still reads once the material has been tidied away.
            $t->string('product_id', 30)->nullable();
            $t->unsignedBigInteger('product_user_id')->nullable();
            $t->string('product_name', 300)->nullable();
            $t->string('medicine', 150);
            $t->string('form', 100)->nullable();     // tablets, suspension, injection…
            $t->string('strength', 100)->nullable(); // 250 mg, 50 mg/ml…
            $t->string('quantity', 100)->nullable(); // "2 boxes of 20 tablets": words, not a number
            $t->string('dose', 100)->nullable();
            $t->string('frequency', 100)->nullable();
            $t->enum('route', ['oral', 'injection', 'topical', 'eye', 'ear', 'other'])->nullable();
            $t->unsignedSmallInteger('days')->nullable();
            // What makes the whole prescription good for five days instead of
            // three weeks. Copied from the material when one is chosen, and
            // typed for a medicine the clinic does not stock.
            $t->enum('antimicrobial', ['no', 'yes'])->default('no');
            $t->string('withdrawal_period', 100)->nullable(); // food-producing species only
            $t->string('warnings', 255)->nullable();
            // Ticked: saving the prescription also writes this line into what
            // the animal takes at home (App\Services\PrescriptionService).
            $t->enum('add_to_medications', ['no', 'yes'])->default('no');
            // The medication that tick made, so a second save makes no second
            // one. Cleared when the medication is deleted, and the tick then
            // makes another the next time the prescription is saved.
            $t->string('medication_id', 30)->nullable();
            $t->unsignedBigInteger('medication_user_id')->nullable();
            $t->text('notes')->nullable();
            $t->primary(['user_id', 'item_id']);
            $t->index(['user_id', 'prescription_id']);
            $t->foreign(['user_id', 'prescription_id'], 'prescription_items_prescription_id_foreign')
                ->references(['user_id', 'prescription_id'])->on('prescriptions')->cascadeOnUpdate()->cascadeOnDelete();
            $t->foreign(['product_user_id', 'product_id'], 'prescription_items_product_id_foreign')
                ->references(['user_id', 'product_id'])->on('products')->cascadeOnUpdate()->nullOnDelete();
            $t->foreign(['medication_user_id', 'medication_id'], 'prescription_items_medication_id_foreign')
                ->references(['user_id', 'medication_id'])->on('medications')->cascadeOnUpdate()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prescription_items');
        Schema::dropIfExists('prescriptions');
    }
};
