<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deleting a record deletes what belongs to it: an owner their pets, a pet
 * its appointments, history, reminders and files, a species its breeds and
 * patients, a breed its patients, a vet their appointments. (Notifications
 * already went with their reminder.) Two links only point at another record
 * and stay "set null": a history entry's appointment, a file's visit.
 * The stored files of deleted attachments are removed by the app
 * (App\Listeners\RemoveAttachmentFiles).
 */
return new class extends Migration
{
    /** [table, column, referenced table] — all cascade on update too. */
    private const LINKS = [
        ['breeds', 'species_id', 'species'],
        ['patients', 'owner_id', 'owners'],
        ['patients', 'species_id', 'species'],
        ['patients', 'breed_id', 'breeds'],
        ['appointments', 'patient_id', 'patients'],
        ['appointments', 'veterinarian_id', 'veterinarians'],
        ['clinical_history', 'patient_id', 'patients'],
        ['reminders', 'patient_id', 'patients'],
        ['attachments', 'patient_id', 'patients'],
    ];

    public function up(): void
    {
        $this->relink('cascade');
    }

    public function down(): void
    {
        $this->relink('restrict');
    }

    private function relink(string $onDelete): void
    {
        foreach (self::LINKS as [$table, $column, $references]) {
            Schema::table($table, function (Blueprint $t) use ($column, $references, $onDelete) {
                $t->dropForeign([$column]);
                $t->foreign($column)->references($column)->on($references)->cascadeOnUpdate()->onDelete($onDelete);
            });
        }
    }
};
