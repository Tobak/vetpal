<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an owner has said about being written to: whether appointment and
 * reminder messages go to them at all (SMS and email, one answer), and
 * whether confirming their address invites them to the portal. Both 'yes'
 * by default, which is what every owner before these columns had.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('owners', function (Blueprint $table) {
            $table->enum('notify', ['yes', 'no'])->default('yes')->after('postal_code');
            $table->enum('portal_invite', ['yes', 'no'])->default('yes')->after('notify');
        });
    }

    public function down(): void
    {
        Schema::table('owners', function (Blueprint $table) {
            $table->dropColumn(['notify', 'portal_invite']);
        });
    }
};
