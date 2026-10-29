<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An owner's email address is only written to once the owner has said it is
 * theirs — they follow a one-time link we send them, and until then nothing
 * of the clinic's goes to that address (App\Support\Notifiable).
 *
 * What is kept is the address that was confirmed (email_confirmed_as), not a
 * yes/no: whether the email in the row is confirmed is then simply whether it
 * is still that same address, so **any** way of changing it — the form, an
 * import, a merge — makes it unconfirmed by itself, with no flag anybody can
 * forget to clear. Writing a confirmed address back makes it confirmed again,
 * which is right: that address did confirm.
 *
 * The pending link is kept the same way: only the hash of its token
 * (email_token — the token itself travels in the message and is stored
 * nowhere), with the address it was sent to (email_token_for) and when
 * (email_token_at). A link confirms the address it was sent to and no other,
 * so one sent before the clinic changed the email can't confirm the new one.
 *
 * None of these are Registry fields: nothing types them into a form. They are
 * written by App\Services\OwnerEmailService alone and listed in
 * RegistryTest::APP_COLUMNS beside the notified-at stamps.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('owners', function (Blueprint $t) {
            $t->string('email_confirmed_as')->nullable()->after('email');
            $t->timestamp('email_confirmed_at')->nullable()->after('email_confirmed_as');
            // Unique, because the link is all the request carries: codes repeat between
            // clinics (O001 is every clinic's first owner), so nothing else can find the row.
            $t->string('email_token', 64)->nullable()->after('email_confirmed_at');
            $t->string('email_token_for')->nullable()->after('email_token');
            $t->timestamp('email_token_at')->nullable()->after('email_token_for');
            $t->unique('email_token');
        });
    }

    public function down(): void
    {
        Schema::table('owners', function (Blueprint $t) {
            $t->dropUnique(['email_token']);
            $t->dropColumn(['email_confirmed_as', 'email_confirmed_at', 'email_token', 'email_token_for', 'email_token_at']);
        });
    }
};
