<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SMS to the animals' owners (appointment reminders, a vaccination due, "the
 * results are in"). They are not part of any plan: the clinic orders them in
 * packages, pays only for what it orders, and what it doesn't send never
 * expires (plans.txt, «SMS ΚΑΤΑ ΠΑΡΑΓΓΕΛΙΑ»).
 *
 * Two counters, each only ever counted forward:
 *   sms_credits — every SMS the account has been given, ordered or not
 *   sms_used    — every SMS it has sent
 * What it has left is the one less the other. They are kept apart so that a
 * message sent never has to be read, worked out and written back: it is
 * `sms_used = sms_used + 1` in one statement (App\Repositories\SmsRepository),
 * so two going out at the same moment can't lose a count, and giving the
 * account more never rewrites what it has already sent.
 *
 * The clinic sees what it has left (App\Services\SmsService::settings); how
 * many it has sent in all is for the administration pages.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->unsignedInteger('sms_credits')->default(0)->after('paid_blocks');
            $t->unsignedInteger('sms_used')->default(0)->after('sms_credits');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn(['sms_credits', 'sms_used']);
        });
    }
};
