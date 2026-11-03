<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The clinic's consultation rooms, and the room an appointment is booked into.
 *
 * Born multi-tenant like the accounting tables: keyed (user_id, room_id), the
 * link including the user, so the database itself refuses an appointment in
 * another clinic's room. Deleting a room must not take a day's appointments
 * with it, so the link is only cleared ('set null') — and since the database
 * can't clear user_id (the row's own), the appointment carries a copy of it,
 * room_user_id, which the database clears with the link and App\Support\Tenant
 * keeps equal to user_id (Tenant::CLEARED_LINKS). No CHECK constraint: MySQL
 * refuses one on a column a foreign key clears (error 3823), which is why the
 * tenant checks were dropped in 2026_10_26_000004.
 *
 * appointments.room_id is nullable because a cleared link has to be, while the
 * Registry calls the field required: a form, a drag and an import always write
 * one (an empty box takes the clinic's first room — 'default_first'), and only
 * deleting a room can leave an appointment without one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rooms', function (Blueprint $t) {
            $t->string('room_id', 30);
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('name', 150);
            $t->text('notes')->nullable();
            $t->primary(['user_id', 'room_id']);
        });

        // Literal table name: Larastan reads the migrations for a model's
        // columns, and a loop or a raw ALTER leaves it blind to these two.
        Schema::table('appointments', function (Blueprint $t) {
            $t->string('room_id', 30)->nullable()->after('veterinarian_id');
            $t->unsignedBigInteger('room_user_id')->nullable()->after('room_id'); // cleared with room_id
        });

        Schema::table('appointments', function (Blueprint $t) {
            $t->foreign(['room_user_id', 'room_id'], 'appointments_room_id_foreign')
                ->references(['user_id', 'room_id'])->on('rooms')->cascadeOnUpdate()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $t) {
            $t->dropForeign('appointments_room_id_foreign');
            $t->dropColumn(['room_id', 'room_user_id']);
        });
        Schema::dropIfExists('rooms');
    }
};
