<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * **A forum per language** [335]. The forum [334] was one room for every
 * practice, and its practices do not share a language: a Greek board with
 * Italian posts threaded through it is read by nobody whole. So every post
 * now belongs to one of the app's languages (App\Http\Middleware\SetLocale's
 * `LOCALES`), and a reader sees the posts of the language their page is in —
 * the language selector at the top right is the switch, and there is no
 * second one.
 *
 * On the **post** only: a reply is in its post's language by being under it,
 * and a vote has no language. Existing posts (there are none outside a
 * developer's database) are put in Greek, the language every practice on
 * VetPal so far reads.
 *
 * The two list indexes gain the language in front, since every list is now
 * asked for one language's posts of one board.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forum_posts', function (Blueprint $t) {
            $t->string('lang', 2)->default('el')->after('board');
            $t->dropIndex(['board', 'last_activity_at']);
            $t->dropIndex(['board', 'votes_count']);
            $t->index(['lang', 'board', 'last_activity_at']);
            $t->index(['lang', 'board', 'votes_count']);
        });
    }

    public function down(): void
    {
        Schema::table('forum_posts', function (Blueprint $t) {
            $t->dropIndex(['lang', 'board', 'last_activity_at']);
            $t->dropIndex(['lang', 'board', 'votes_count']);
            $t->index(['board', 'last_activity_at']);
            $t->index(['board', 'votes_count']);
            $t->dropColumn('lang');
        });
    }
};
