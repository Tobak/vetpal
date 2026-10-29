<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the owner has been told about an appointment, and about one
 * occurrence of a reminder — by SMS and by email, each on its own.
 *
 * A timestamp rather than a yes/no: it says the same thing (told, or not
 * told) and also when, which is what the clinic needs to see before sending
 * the same thing twice. Sending again overwrites it, so what is kept is
 * always the last time the owner heard from us through that channel.
 *
 * Set only by App\Services\NotifyService (the buttons on the calendar and the
 * dashboard) — never by the record forms: they are not Registry fields, so
 * the generic CRUD neither shows nor writes them.
 *
 * A reminder's occurrences are regenerated whenever the reminder is saved
 * (App\Repositories\NotificationRepository::replaceForReminder), which keeps
 * these stamps by due date: an occurrence still on the same day was still
 * notified on that day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $t) {
            $t->timestamp('sms_sent_at')->nullable()->after('veterinarian_id');
            $t->timestamp('email_sent_at')->nullable()->after('sms_sent_at');
        });
        Schema::table('notifications', function (Blueprint $t) {
            $t->timestamp('sms_sent_at')->nullable()->after('due_date');
            $t->timestamp('email_sent_at')->nullable()->after('sms_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $t) {
            $t->dropColumn(['sms_sent_at', 'email_sent_at']);
        });
        Schema::table('notifications', function (Blueprint $t) {
            $t->dropColumn(['sms_sent_at', 'email_sent_at']);
        });
    }
};
