<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * **That somebody here has told an owner** [333].
 *
 * A clinic's people share its records, so telling an owner is one of the acts
 * one person does and the others must see: reception sends the day's
 * reminders while a vet has the calendar open, and that vet's screen went on
 * offering «Send» for messages already gone — and a second message is not
 * taken back any more than the first was.
 *
 * Nothing of Laravel's broadcasting is installed and the server runs PHP under
 * mod_php, where a held connection holds an Apache worker (SKILLS §3), so the
 * other screens learn of it by **asking**. What they ask is the question every
 * page already asks on a slow timer — `GET /nav-counts` — and this column is
 * what makes that question cheap enough to carry the answer: one counter on
 * the clinic's own row, read by primary key, moved by every stamp
 * (App\Repositories\NotifyRepository::stamp). A page re-reads its own payload
 * when the number has moved, and asks for nothing at all while it has not.
 *
 * **A counter and not a stamp**: two messages sent inside one second must move
 * it, and `MAX(sms_sent_at, email_sent_at)` over two tables is not a figure a
 * timer may ask every open page for. It is only ever compared with itself, so
 * what it counts does not matter — a whole day sent at once moves it once per
 * row and that is as good as once.
 *
 * On the **clinic's** row (App\Models\User::clinicRow()), because what is
 * being said is «this practice told somebody», which is the same news for
 * everybody working there. The table is named literally for Larastan, as in
 * every migration here (SKILLS §7).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->unsignedInteger('told_count')->default(0)->after('chat_seen_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('told_count');
        });
    }
};
