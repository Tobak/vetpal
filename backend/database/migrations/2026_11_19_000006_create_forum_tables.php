<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * **Where VetPal's clinics talk to each other** [334]: a forum across every
 * account of the site, and the list of what they want built next.
 *
 * The chat [327] is one practice's corridor. This is the other thing: a place
 * where a practice in Thessaloniki can ask how one in Limassol prints a
 * prescription, and where an idea is written down once and **voted up**
 * instead of being sent to us forty times in forty words.
 *
 * **None of the three tables has a `user_id`**, and that is the whole of what
 * makes them different from everything else in this schema: a clinic table is
 * keyed (user_id, code) and read through `App\Support\Tenant`, and these are
 * read by everybody. They are therefore in no Registry entry, nothing of them
 * is in `/api/meta`, the import or the export, and nothing in them points at
 * a clinic's record — a post is words, a name and a practice's name.
 *
 * **The boards are not a table.** There are five and they are fixed
 * (App\Services\ForumService::BOARDS), so `board` is a slug the service
 * checks against that list: a `forum_boards` table would want a seeder run on
 * every deploy and a screen to manage it, for a list that is changed by
 * writing one line.
 *
 * **Who wrote it is copied onto the row** — `author_name`, `clinic_name` —
 * beside the link, exactly as a chat message keeps its author's: removing a
 * colleague deletes their user row, a practice may rename itself, and what
 * was said goes on saying who said it. It is also what keeps every read here
 * off `users` altogether. `staff` marks what an administrator wrote, which is
 * signed «VetPal» and has no practice to name.
 *
 * `replies_count`, `votes_count` and `last_activity_at` are **kept** and not
 * counted per read, because they are what the two lists are sorted by: a
 * board by what was last touched (a reply lifts its post, as every forum
 * does) and the ideas by their votes. Each is moved in the same transaction
 * as the row it counts (App\Repositories\ForumRepository).
 *
 * **One vote per person per post is the database's rule** — unique
 * (post_id, person_id), written with INSERT IGNORE — as a chat like is [332],
 * so a double press, a slow network and two tabs are the one vote. A vote
 * outlives the account that gave it (`nullOnDelete`): an idea forty practices
 * asked for is not asked for by thirty-nine because one of them left.
 *
 * No CHECK constraints (SKILLS §2): the lengths and the board are the
 * service's to hold.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forum_posts', function (Blueprint $table) {
            $table->id();
            // One of ForumService::BOARDS' keys; never anything a request
            // named that the service did not find there first.
            $table->string('board', 30);
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('author_name', 100);
            $table->string('clinic_name', 100);
            $table->boolean('staff')->default(false);
            $table->string('title', 150);
            $table->text('body');
            $table->unsignedInteger('replies_count')->default(0);
            $table->unsignedInteger('votes_count')->default(0);
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('created_at')->nullable();
            // The two lists: a board by what was last touched, the ideas by votes.
            $table->index(['board', 'last_activity_at']);
            $table->index(['board', 'votes_count']);
        });

        Schema::create('forum_replies', function (Blueprint $table) {
            $table->id();
            // The post answered. It goes, its replies go.
            $table->foreignId('post_id')->constrained('forum_posts')->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('author_name', 100);
            $table->string('clinic_name', 100);
            $table->boolean('staff')->default(false);
            $table->text('body');
            $table->timestamp('created_at')->nullable();
            $table->index(['post_id', 'id']);
        });

        Schema::create('forum_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained('forum_posts')->cascadeOnDelete();
            // Cleared and not cascaded: the vote stands when the account goes.
            $table->foreignId('person_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['post_id', 'person_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forum_votes');
        Schema::dropIfExists('forum_replies');
        Schema::dropIfExists('forum_posts');
    }
};
