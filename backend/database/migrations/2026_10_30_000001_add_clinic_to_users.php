<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who a user works for. Until now a clinic was a login and a login was a
 * clinic (App\Support\Tenant): every clinic table is keyed by (user_id, code),
 * so the account holder's id *is* the clinic. A practice with three vets had
 * one password between them.
 *
 * clinic_id makes room for the others. NULL — which every row here is, and
 * every clinic ever will be — means "this user is a clinic of their own, and
 * the records are theirs". A sub-user invited to join one carries the owner's
 * id, and App\Http\Middleware\UseTenant hands that to the tenant instead of
 * their own, so they read and write the clinic's records and nothing else.
 *
 * It points at users rather than at a clinics table because there is no such
 * table: making one would mean rewriting the composite primary and foreign
 * keys of fifteen tables for a name.
 *
 * ON DELETE CASCADE: a clinic that goes takes its people with it, as it
 * already takes its records. The other way round costs the clinic nothing —
 * a sub-user owns no rows (they are all the owner's), and the one column
 * that names them, attachments.uploaded_by, is nullOnDelete, so a removed
 * colleague's uploads stay where they are, merely unattributed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('clinic_id')->nullable()->after('id')
                ->constrained('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['clinic_id']);
            $table->dropColumn('clinic_id');
        });
    }
};
