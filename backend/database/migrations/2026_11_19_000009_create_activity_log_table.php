<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * **What a clinic's people did, and who did it** [342].
 *
 * A practice is several people in the same records (`users.clinic_id`,
 * App\Support\Tenant), and nothing told one of them what the others had done:
 * who booked that appointment, who deleted an owner, whether reception had
 * already told the owner by SMS. Every meaningful act is now a row here,
 * written by App\Listeners\LogActivity, and read by everybody in the practice
 * in a panel beside the chat (App\Services\ActivityService).
 *
 * **The clinic's table**, keyed `user_id` as every clinic table is and listed
 * in `Tenant::OTHER_TABLES` beside the chat's, so every read and write is an
 * ordinary `Tenant::table` query and no request ever names a clinic. In no
 * Registry entry, `/api/meta`, export or import: it is about the records and
 * is none of them.
 *
 * **Names are copied, not joined**, for the reason the chat keeps its
 * author's [327]: removing a colleague deletes their user row, and a record
 * deleted is the commonest thing in here to be gone. `person_name` and
 * `subject_name` are written once, as the act happens, and the link beside
 * each is only a link — cleared with its target (`person_id`), or a code that
 * may name nothing any more (`subject_id`, no foreign key: half of what is
 * logged is a deletion).
 *
 * `support` marks what a VetPal administrator did while viewing the account
 * from the panel, which is signed «VetPal» and not with the clinic's name.
 *
 * Read by (clinic, id) — the panel's live poll and the unseen count — and by
 * (clinic, created_at) — a day, and the 90 days it is kept for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('person_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('person_name', 100);
            $table->boolean('support')->default(false);
            $table->string('action', 30);
            $table->string('subject_table', 40)->nullable();
            $table->string('subject_id', 30)->nullable();
            $table->string('subject_name', 200)->nullable();
            $table->string('detail', 200)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['user_id', 'id']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            // The newest entry this person has seen; null is "nothing yet".
            $table->unsignedBigInteger('activity_seen_id')->nullable()->after('told_count');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('activity_seen_id');
        });
        Schema::dropIfExists('activity_log');
    }
};
