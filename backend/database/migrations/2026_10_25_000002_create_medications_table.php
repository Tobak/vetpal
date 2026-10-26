<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A patient's medications: what the animal takes at home (dose, how often,
 * how, from when until when; no end date = ongoing), optionally tied to the
 * visit that started it. Unlike stock_usage it doesn't touch the stock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('medications', function (Blueprint $t) {
            $t->string('medication_id', 30)->primary();
            $t->string('patient_id', 30);
            $t->string('record_id', 30)->nullable();               // the visit that started it
            $t->string('drug', 150);
            $t->string('dose', 100)->nullable();                    // 0.5 ml, ½ tablet…
            $t->string('frequency', 100)->nullable();               // twice a day…
            $t->enum('route', ['oral', 'injection', 'topical', 'eye', 'ear', 'other'])->nullable();
            $t->date('start_date');
            $t->date('end_date')->nullable();                       // empty: ongoing
            $t->text('notes')->nullable();
            $t->index(['patient_id', 'end_date']);
            $t->foreign('patient_id')->references('patient_id')->on('patients')->cascadeOnUpdate()->cascadeOnDelete();
            // A deleted visit leaves the medication on the patient.
            $t->foreign('record_id')->references('record_id')->on('clinical_history')->cascadeOnUpdate()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('medications');
    }
};
