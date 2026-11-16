<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An animal's owner asking the clinic for an appointment, from the owners'
 * portal (App\Services\AppointmentRequestService).
 *
 * It is **not** an appointment and must never be mistaken for one: it carries
 * no hour, is on no calendar, and is in no count of what is coming. VetPal
 * cannot honestly offer an hour — the clinic hours are one constant for every
 * practice (the Registry's appointments.start_time 'hours', 08:00–20:00),
 * there are no opening days, no holidays, no vet schedules and no stored
 * length, and a room booked twice over is warned about rather than refused —
 * so the owner asks for a **day and a part of the day** and the clinic books
 * the hour. `appointment_id` is the booking it became, written by the accept
 * flow alone (the Registry calls it readonly).
 *
 * This is the one row the portal may create, and the reason the portal's
 * read-only rule is restated rather than broken: an owner may ask, and
 * nothing of what the clinic *did* is ever written from out there.
 *
 * In the shape every clinic table has: keyed (user_id, code), every link
 * including the user, and a {column}_user_id beside each link the database
 * only clears (App\Support\Tenant::CLEARED_LINKS) with a {column}_name beside
 * that, where the name of a deleted record is kept (the Registry's
 * 'keeps_name') — a request outlives the pet it was about, exactly as an
 * appointment does. No CHECK constraints: MySQL refuses one on a column a
 * foreign key clears.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointment_requests', function (Blueprint $t) {
            $t->string('request_id', 30);
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The animal it is for: cleared, never cascaded, and the name kept.
            $t->string('patient_id', 30)->nullable();
            $t->unsignedBigInteger('patient_user_id')->nullable();
            $t->string('patient_name', 300)->nullable();
            // The day the owner would like, and a second choice if they gave one.
            $t->date('preferred_date');
            $t->date('second_date')->nullable();
            // The hours of the clinic's own day, in the words an owner can answer
            // in. App\Services\AppointmentRequestService::PARTS holds the hours
            // each one means, worked out from the Registry so the two cannot drift.
            $t->enum('part_of_day', ['morning', 'midday', 'evening', 'any'])->default('any');
            $t->enum('urgency', ['asap', 'this_week', 'whenever'])->default('whenever');
            $t->string('reason', 255)->nullable();
            $t->enum('status', ['pending', 'booked', 'declined', 'withdrawn'])->default('pending');
            // The appointment the clinic made of it, once it has. Cleared if that
            // appointment is ever deleted, which leaves the request saying it was
            // booked and no longer saying what as.
            $t->string('appointment_id', 30)->nullable();
            $t->unsignedBigInteger('appointment_user_id')->nullable();
            // The clinic's own words about it, never shown to the owner.
            $t->text('note')->nullable();
            // Not fields: when the owner asked, and when the clinic answered.
            // The stamps' own shape, as appointments.email_sent_at is.
            $t->dateTime('requested_at')->nullable();
            $t->dateTime('answered_at')->nullable();
            $t->primary(['user_id', 'request_id']);
            // The clinic's work queue: the pending ones, soonest first.
            $t->index(['user_id', 'status', 'preferred_date']);
            $t->index(['user_id', 'patient_id']);
            $t->foreign(['patient_user_id', 'patient_id'], 'appointment_requests_patient_id_foreign')
                ->references(['user_id', 'patient_id'])->on('patients')->cascadeOnUpdate()->nullOnDelete();
            $t->foreign(['appointment_user_id', 'appointment_id'], 'appointment_requests_appointment_id_foreign')
                ->references(['user_id', 'appointment_id'])->on('appointments')->cascadeOnUpdate()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_requests');
    }
};
