<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a clinic's people say to each other (App\Services\ChatService).
 *
 * A clinic stopped being one login when the invitations went in: an account
 * holder and the colleagues they invited share one set of records
 * (App\Services\ClinicUserService, App\Support\Tenant). This is the corridor
 * between them — the vet asking reception whether an owner rang back, the
 * nurse saying the 11:00 is running late.
 *
 * **It is not the record.** `clinical_history` is what the practice answers
 * for; nothing here is attached to a patient, shared with an owner or put in
 * an export. A corridor must not quietly become the chart.
 *
 * **One room per clinic, so the clinic is the room**: `user_id` is the
 * Tenant's own column and there is no `chat_rooms` table, which would be a
 * join onto a row that could only ever hold one value. Numbered as
 * `notifications` and `attachments` are, rather than by the Registry — this
 * is no clinic record and has no code.
 *
 * `author_name` beside `author_id` because **removing a colleague deletes
 * their user row** (ClinicUserService::remove): the link is cleared and what
 * was said goes on saying who said it. It is the Registry's own `keeps_name`
 * idea applied outside the Registry, and for the same reason — what happened
 * outlives whoever it was about. `author_id` is then only read to answer "is
 * this one mine".
 *
 * `users.chat_seen_id` is the other half: the newest message that person has
 * read. A column and not a `chat_reads` table, there being exactly one row
 * per person already — and the unread figure the navbar draws is then one
 * indexed COUNT over (user_id, id), which is the cost class
 * App\Http\Controllers\Api\NavCountController demands of anything on it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_messages', function (Blueprint $table) {
            $table->id();
            // The clinic, as every clinic table has it: the room itself.
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // Who wrote it. Cleared rather than cascaded: a colleague who leaves
            // takes their row with them and leaves what they said behind.
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            // …which is why the name is kept here as well, written when the
            // message is sent and never again.
            $table->string('author_name', 100);
            $table->string('body', 2000);
            $table->timestamp('created_at')->nullable();
            // The room read forwards, backwards and counted, all by (clinic, id):
            // the id rises with time, so it is the order and the paging both.
            $table->index(['user_id', 'id']);
        });

        Schema::table('users', function (Blueprint $table) {
            // The newest message this person has read; null is "nothing yet".
            $table->unsignedBigInteger('chat_seen_id')->nullable()->after('session_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('chat_seen_id');
        });
        Schema::dropIfExists('chat_messages');
    }
};
