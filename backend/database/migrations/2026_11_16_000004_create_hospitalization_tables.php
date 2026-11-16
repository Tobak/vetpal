<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An animal kept in the clinic: the stay, the cages it happens in, and the
 * monitoring sheet written during it (App\Services\HospitalizationService).
 *
 * Everything else VetPal records happens at a **moment** — an appointment, a
 * visit, a prescription — and nothing said that an animal is in the building
 * right now, which is the one question a ward is read with every hour. A stay
 * is that: open while the animal is in, closed when it goes home.
 *
 * It carries **no money and no stock**: a stay names the visit it belongs to
 * (`record_id`), and the charges, the materials used and the bill are read
 * there, exactly as they always were. One episode, one bill, and not a second
 * parent for every line of the books.
 *
 * In the shape every clinic table has: keyed (user_id, code), every link
 * including the user, and a {column}_user_id beside each link the database
 * only clears (App\Support\Tenant::CLEARED_LINKS) with a {column}_name beside
 * that, where the name of a deleted record is kept (the Registry's
 * 'keeps_name') — a stay is a record of what the clinic did and outlives the
 * pet, the vet, the cage and the visit it was about [186]. The sheet's own
 * link is the exception and **cascades**: a line of it is part of the stay,
 * as a prescription's medicines are part of the prescription.
 *
 * No CHECK constraints: MySQL refuses one on a column a foreign key clears.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Where a hospitalized animal is kept. A reference list of the clinic's
        // own, like the consultation rooms — but with no 'keep_first' and
        // nothing falling back to the first one: a stay's cage is optional, so
        // a practice that never names its cages still works and none is seeded.
        Schema::create('cages', function (Blueprint $t) {
            $t->string('cage_id', 30);
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->enum('kind', ['cage', 'box', 'incubator', 'oxygen', 'isolation'])->default('cage');
            $t->text('notes')->nullable();
            $t->primary(['user_id', 'cage_id']);
            $t->index(['user_id', 'name']);
        });

        Schema::create('hospitalizations', function (Blueprint $t) {
            $t->string('stay_id', 30);
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The animal, the vet looking after it, the cage it is in and the
            // visit the stay belongs to: all four cleared, never cascaded, and
            // the name of each kept.
            $t->string('patient_id', 30)->nullable();
            $t->unsignedBigInteger('patient_user_id')->nullable();
            $t->string('patient_name', 300)->nullable();
            $t->string('veterinarian_id', 30)->nullable();
            $t->unsignedBigInteger('veterinarian_user_id')->nullable();
            $t->string('veterinarian_name', 300)->nullable();
            $t->string('cage_id', 30)->nullable();
            $t->unsignedBigInteger('cage_user_id')->nullable();
            $t->string('cage_name', 300)->nullable();
            $t->string('record_id', 30)->nullable();
            $t->unsignedBigInteger('record_user_id')->nullable();
            $t->string('record_name', 300)->nullable();
            // An animal comes in at any hour of the day or night, so the form
            // offers all twenty-four (the Registry gives this field no 'hours').
            $t->dateTime('admitted_at');
            $t->string('reason', 255);
            $t->date('expected_discharge')->nullable();
            // The standing orders for the ward: what to give, how often, fasting.
            $t->text('instructions')->nullable();
            // 'in' is what makes a stay **open**: the board, the cage warning and
            // the one-stay-per-animal rule all turn on this column, which is why
            // it leads the index below.
            $t->enum('status', ['in', 'discharged', 'died', 'referred'])->default('in');
            $t->dateTime('discharged_at')->nullable();
            $t->text('discharge_notes')->nullable();
            $t->text('notes')->nullable();
            $t->primary(['user_id', 'stay_id']);
            // The board: who is in, oldest admission first.
            $t->index(['user_id', 'status', 'admitted_at']);
            $t->index(['user_id', 'patient_id']);
            $t->index(['user_id', 'cage_id']);
            $t->foreign(['patient_user_id', 'patient_id'], 'hospitalizations_patient_id_foreign')
                ->references(['user_id', 'patient_id'])->on('patients')->cascadeOnUpdate()->nullOnDelete();
            $t->foreign(['veterinarian_user_id', 'veterinarian_id'], 'hospitalizations_veterinarian_id_foreign')
                ->references(['user_id', 'veterinarian_id'])->on('veterinarians')->cascadeOnUpdate()->nullOnDelete();
            $t->foreign(['cage_user_id', 'cage_id'], 'hospitalizations_cage_id_foreign')
                ->references(['user_id', 'cage_id'])->on('cages')->cascadeOnUpdate()->nullOnDelete();
            $t->foreign(['record_user_id', 'record_id'], 'hospitalizations_record_id_foreign')
                ->references(['user_id', 'record_id'])->on('clinical_history')->cascadeOnUpdate()->nullOnDelete();
        });

        // The monitoring sheet: one line per check, several a day.
        Schema::create('hospital_entries', function (Blueprint $t) {
            $t->string('sheet_id', 30);
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Part of the stay and gone with it, as a prescription's medicines are.
            $t->string('stay_id', 30);
            // Who wrote the line: cleared if they leave the practice, the name kept.
            $t->string('veterinarian_id', 30)->nullable();
            $t->unsignedBigInteger('veterinarian_user_id')->nullable();
            $t->string('veterinarian_name', 300)->nullable();
            $t->dateTime('checked_at');
            // 38,5 °C: one decimal is how a temperature is written and read.
            $t->decimal('temperature_c', 4, 1)->nullable();
            $t->unsignedSmallInteger('pulse_bpm')->nullable();
            $t->unsignedSmallInteger('respiration_bpm')->nullable();
            $t->decimal('weight_kg', 10, 2)->nullable();
            $t->enum('food', ['none', 'little', 'half', 'all'])->nullable();
            $t->enum('urine', ['none', 'normal', 'abnormal'])->nullable();
            $t->enum('faeces', ['none', 'normal', 'soft', 'diarrhoea', 'blood'])->nullable();
            // The dose as the ward wrote it. Free text on purpose: a drug given
            // here moves no stock and reaches no register — those are recorded
            // on the stay's visit, where every other material already is.
            $t->string('given', 255)->nullable();
            $t->text('notes')->nullable();
            $t->primary(['user_id', 'sheet_id']);
            // The sheet of one stay, read down its own times.
            $t->index(['user_id', 'stay_id', 'checked_at']);
            $t->foreign(['user_id', 'stay_id'], 'hospital_entries_stay_id_foreign')
                ->references(['user_id', 'stay_id'])->on('hospitalizations')->cascadeOnUpdate()->cascadeOnDelete();
            $t->foreign(['veterinarian_user_id', 'veterinarian_id'], 'hospital_entries_veterinarian_id_foreign')
                ->references(['user_id', 'veterinarian_id'])->on('veterinarians')->cascadeOnUpdate()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hospital_entries');
        Schema::dropIfExists('hospitalizations');
        Schema::dropIfExists('cages');
    }
};
