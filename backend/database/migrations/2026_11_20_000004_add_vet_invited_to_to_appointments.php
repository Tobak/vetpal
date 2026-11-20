<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **Who** an appointment's calendar invitation went to: the address and the
 * name, copied as it is sent (App\Services\VetInviteService). Once the
 * appointment is given to another vet, the one holding the event is no longer
 * the one on it, and their cancellation has to reach them all the same —
 * even if their card has changed or gone since.
 *
 * Appointments already sent get the address and name of the vet on them now,
 * which is who they were sent to: the vet could not be changed and told yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->string('vet_invited_to')->nullable()->after('vet_invited_at');
            $table->string('vet_invited_name')->nullable()->after('vet_invited_to');
        });

        DB::table('appointments as a')
            ->join('veterinarians as v', fn ($j) => $j->on('v.veterinarian_id', '=', 'a.veterinarian_id')->on('v.user_id', '=', 'a.user_id'))
            ->whereNotNull('a.vet_invited_at')
            ->update(['a.vet_invited_to' => DB::raw('v.email'), 'a.vet_invited_name' => DB::raw('v.name')]);
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropColumn(['vet_invited_to', 'vet_invited_name']);
        });
    }
};
