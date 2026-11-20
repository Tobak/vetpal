<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the appointment's vet was last sent it as a calendar invitation
 * (App\Services\VetInviteService). Not a Registry field: set by sending,
 * never typed, as sms_sent_at and email_sent_at are for the owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dateTime('vet_invited_at')->nullable()->after('email_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropColumn('vet_invited_at');
        });
    }
};
