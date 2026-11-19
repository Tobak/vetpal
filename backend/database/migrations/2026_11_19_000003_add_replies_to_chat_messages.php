<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Answering one message in particular (App\Services\ChatService) [331].
 *
 * A room with one conversation in it needs nothing: the message above is what
 * the message below is about. A clinic's room has four people in it and three
 * things going on at once — the 11:00 running late, the cage that is free, the
 * courier — and «ναι, εντάξει» three messages down answers whichever of them
 * the reader guesses. So a message may name the one it answers, and is drawn
 * with a line of it over its own.
 *
 * **The quote is kept on the reply and not joined to.** `reply_to_author` and
 * `reply_to_excerpt` are a copy of the message being answered, written once
 * when the reply is sent:
 *
 * - The room is read on a **timer** by every open dock (`?after=`, three
 *   seconds while it is lively). The three reads are one indexed query each on
 *   (user_id, id) and that is what makes the poll affordable; a self-join for
 *   a line of text that never changes would be paid for on every tick of every
 *   dock for ever.
 * - **A message can be neither edited nor deleted** [327], so unlike every
 *   other copy of a value this one cannot go stale. It is the `author_name`
 *   thought again, and the Registry's `keeps_name` before it: what happened
 *   outlives whatever it was about.
 *
 * `reply_to_id` is kept beside them as a **bookmark** and nothing else: the
 * dock scrolls to that message where it is already drawn, and the quote is
 * read off the reply itself whether it is or not. No foreign key, for the same
 * reason there is no join — the column is never read as a link, and a
 * self-referencing key under the cascade that `users` already has over this
 * table is exactly the shape MySQL and MariaDB are documented to differ on
 * (§2: one schema both engines accept). Nothing can be orphaned by it either:
 * a clinic's messages are deleted together with the clinic or not at all.
 *
 * Which room the quoted message is in is settled **before** any of this is
 * written: `ChatRepository::find` looks it up through App\Support\Tenant, so a
 * reply can only ever quote the practice's own, and an id that is not one is
 * sent as an ordinary message (`ChatService::quote`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            // The message this one answers: a bookmark for the dock to scroll
            // to, null in a message that answers nothing in particular.
            $table->unsignedBigInteger('reply_to_id')->nullable()->after('author_name');
            // And the copy of it the reply is drawn with. 100 as `author_name`
            // is; the excerpt is `ChatService::QUOTE_LENGTH` characters and an
            // ellipsis, with room to spare.
            $table->string('reply_to_author', 100)->nullable()->after('reply_to_id');
            $table->string('reply_to_excerpt', 200)->nullable()->after('reply_to_author');
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropColumn(['reply_to_id', 'reply_to_author', 'reply_to_excerpt']);
        });
    }
};
