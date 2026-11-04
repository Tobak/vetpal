<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A file a vet has chosen to show the animal's owner in the portal
 * (App\Services\PortalService): the clinic ticks it on the patient's card and
 * it appears on the pet's page, and only then.
 *
 * It is a date and not a flag, so a row says when it was shared and by whom —
 * the same shape as the "told the owner" stamps (appointments.email_sent_at).
 * NULL means not shared, which is what every file already in the records is:
 * nothing becomes visible to an owner by this migration running.
 *
 * shared_by is the real person who shared it, like uploaded_by, and is cleared
 * rather than cascaded: a colleague who has left the clinic doesn't unshare
 * what they shared.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            $table->timestamp('shared_at')->nullable()->after('uploaded_by');
            $table->foreignId('shared_by')->nullable()->after('shared_at')->constrained('users')->nullOnDelete();
            // The portal lists one patient's shared files.
            $table->index(['patient_id', 'shared_at']);
        });
    }

    public function down(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            $table->dropIndex(['patient_id', 'shared_at']);
            $table->dropConstrainedForeignId('shared_by');
            $table->dropColumn('shared_at');
        });
    }
};
