<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deleting a vet must not take the clinic's appointments with it. The link
 * was the one cascade pointing at a person rather than at a record's parent
 * (2026_10_24_000001), so a vet leaving the practice deleted their whole
 * diary — the visits billed against those appointments with it — where what
 * is wanted is the appointment standing, without a vet, exactly as a
 * reminder's vet already did (2026_10_29_000002) and a room does.
 *
 * So the link is only cleared ('set null'), and since the database can't
 * clear user_id (the row's own), the appointment carries a copy of it —
 * veterinarian_user_id, which the database clears with the link and
 * App\Support\Tenant keeps equal to user_id (Tenant::CLEARED_LINKS). The
 * rows already here get that copy from their own user. No CHECK keeping the
 * two equal: MySQL refuses one on a column a foreign key clears (error
 * 3823), as 2026_10_26_000004 found.
 *
 * The old link's index goes with it: it was (user_id, veterinarian_id) and
 * the new one is (veterinarian_user_id, veterinarian_id), and the two would
 * otherwise want the same name.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Literal table name: Larastan reads the migrations for a model's
        // columns, and a raw ALTER leaves it blind to this one.
        Schema::table('appointments', function (Blueprint $t) {
            $t->unsignedBigInteger('veterinarian_user_id')->nullable()->after('veterinarian_id'); // cleared with veterinarian_id
        });
        DB::table('appointments')->whereNotNull('veterinarian_id')->update(['veterinarian_user_id' => DB::raw('user_id')]);

        Schema::table('appointments', fn (Blueprint $t) => $t->dropForeign('appointments_veterinarian_id_foreign'));
        Schema::table('appointments', fn (Blueprint $t) => $t->dropIndex('appointments_veterinarian_id_foreign'));
        Schema::table('appointments', function (Blueprint $t) {
            $t->foreign(['veterinarian_user_id', 'veterinarian_id'], 'appointments_veterinarian_id_foreign')
                ->references(['user_id', 'veterinarian_id'])->on('veterinarians')->cascadeOnUpdate()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('appointments', fn (Blueprint $t) => $t->dropForeign('appointments_veterinarian_id_foreign'));
        Schema::table('appointments', fn (Blueprint $t) => $t->dropIndex('appointments_veterinarian_id_foreign'));
        Schema::table('appointments', fn (Blueprint $t) => $t->dropColumn('veterinarian_user_id'));
        // Back to the cascade: an appointment whose vet has been deleted since
        // has no vet to point at, and its link is already clear.
        Schema::table('appointments', function (Blueprint $t) {
            $t->foreign(['user_id', 'veterinarian_id'], 'appointments_veterinarian_id_foreign')
                ->references(['user_id', 'veterinarian_id'])->on('veterinarians')->cascadeOnUpdate()->cascadeOnDelete();
        });
    }
};
