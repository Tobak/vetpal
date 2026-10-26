<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recurring reminders for a pet, and the dated notifications generated from
 * them (App\Services\NotificationService). Notifications are kept after
 * their date, so the dashboard can show any past day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reminders', function (Blueprint $t) {
            $t->string('reminder_id', 20)->primary();
            $t->string('patient_id', 20);
            $t->string('title', 150);
            $t->text('notes')->nullable();
            $t->date('start_date');                                  // first notification
            $t->unsignedSmallInteger('every_days')->default(0);      // repeat interval: days + months + years
            $t->unsignedSmallInteger('every_months')->default(0);    // (all 0 = a one-time notification)
            $t->unsignedTinyInteger('every_years')->default(0);
            $t->date('until_date')->nullable();                      // last possible date (at most 50 years on)
            $t->foreign('patient_id')->references('patient_id')->on('patients')->cascadeOnUpdate()->restrictOnDelete();
        });

        Schema::create('notifications', function (Blueprint $t) {
            $t->id();
            $t->string('reminder_id', 20);
            $t->string('patient_id', 20);
            $t->date('due_date');
            $t->unique(['reminder_id', 'due_date']);
            $t->index('due_date');
            $t->foreign('reminder_id')->references('reminder_id')->on('reminders')->cascadeOnUpdate()->cascadeOnDelete();
            $t->foreign('patient_id')->references('patient_id')->on('patients')->cascadeOnUpdate()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('reminders');
    }
};
