<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Διαβάστηκε και εντάξει»: a like on a message (App\Services\ChatService) [332].
 *
 * The thing a clinic's room is full of is messages nobody needs to answer —
 * the cage is free, the courier has come, the 11:00 is here. Answering «ναι»
 * to each of them is noise, and answering nothing leaves whoever wrote it not
 * knowing it was read. A like is the smallest thing that says *read, and
 * fine*, which is why it is one press and carries no words.
 *
 * **One row per person per message**, kept unique by the database rather than
 * by the app: the button is pressed twice by a slow network, a double tap or
 * two tabs, and `INSERT IGNORE` on that key makes all of them the one like
 * (App\Repositories\ChatRepository::like).
 *
 * **`person_name` beside `person_id`**, for the reason `chat_messages` keeps
 * `author_name` [327]: removing a colleague deletes their user row
 * (App\Services\ClinicUserService::remove), and a conversation goes on saying
 * who said — and who liked — what. The link is cleared, the name stays, and
 * the counter does not quietly drop by one under the people reading it.
 * `person_id` is then read for one thing only: whether a like is the reader's
 * own, which is what the press toggles.
 *
 * **It is the clinic's own table like the messages'**: `user_id` is the
 * Tenant's column, so a like is read and written by the same ordinary
 * `Tenant::table` queries as everything else in the room and no request ever
 * names a clinic. The index is (user_id, message_id), because the one read on
 * a timer is «the likes of the messages this browser is drawing» — a window
 * from the oldest it holds upwards — and the unique key serves the other read,
 * the likes of one message after a press.
 *
 * Unlike the quote a reply keeps [331], a like **cannot be copied onto the
 * message**: it is the one thing in this room that comes and goes, so it is
 * read rather than stored anywhere a read would have to trust.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_likes', function (Blueprint $table) {
            $table->id();
            // The clinic, as every clinic table has it: the room itself.
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // The message liked. It goes, this goes — a like is about a message
            // and is nothing without it.
            $table->foreignId('message_id')->constrained('chat_messages')->cascadeOnDelete();
            // Who liked it. Cleared rather than cascaded, with the name kept
            // beside it, exactly as a message's author is.
            $table->foreignId('person_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('person_name', 100);
            $table->timestamp('created_at')->nullable();
            // One like per person per message, and the key a press is answered by.
            $table->unique(['message_id', 'person_id']);
            // The likes of the window a dock is drawing, which is the read on
            // the timer: (clinic, message) and nothing else sorted on.
            $table->index(['user_id', 'message_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_likes');
    }
};
