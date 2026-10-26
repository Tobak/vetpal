<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Clinic record IDs (primary keys and the foreign keys pointing at them) go
 * from VARCHAR(20) to VARCHAR(30). Laravel's own tables and the numeric
 * notifications.id are left alone. MySQL won't resize a column a foreign
 * key uses, so the keys are dropped and recreated with the same rules.
 */
return new class extends Migration
{
    /** table => [ID column => nullable] */
    private const COLUMNS = [
        'owners' => ['owner_id' => false],
        'species' => ['species_id' => false],
        'breeds' => ['breed_id' => false, 'species_id' => false],
        'patients' => ['patient_id' => false, 'owner_id' => false, 'species_id' => false, 'breed_id' => true],
        'veterinarians' => ['veterinarian_id' => false],
        'appointments' => ['appointment_id' => false, 'patient_id' => false, 'veterinarian_id' => true],
        'clinical_history' => ['record_id' => false, 'patient_id' => false, 'appointment_id' => true],
        'reminders' => ['reminder_id' => false, 'patient_id' => false],
        'notifications' => ['reminder_id' => false, 'patient_id' => false],
    ];

    /** [table, column, referenced table, on delete] — all cascade on update. */
    private const FOREIGN_KEYS = [
        ['breeds', 'species_id', 'species', 'restrict'],
        ['patients', 'owner_id', 'owners', 'restrict'],
        ['patients', 'species_id', 'species', 'restrict'],
        ['patients', 'breed_id', 'breeds', 'restrict'],
        ['appointments', 'patient_id', 'patients', 'restrict'],
        ['appointments', 'veterinarian_id', 'veterinarians', 'restrict'],
        ['clinical_history', 'patient_id', 'patients', 'restrict'],
        ['clinical_history', 'appointment_id', 'appointments', 'set null'],
        ['reminders', 'patient_id', 'patients', 'restrict'],
        ['notifications', 'reminder_id', 'reminders', 'cascade'],
        ['notifications', 'patient_id', 'patients', 'cascade'],
    ];

    public function up(): void
    {
        $this->resize(30);
    }

    public function down(): void
    {
        $this->resize(20);
    }

    private function resize(int $length): void
    {
        foreach (self::FOREIGN_KEYS as [$table, $column]) {
            Schema::table($table, fn (Blueprint $t) => $t->dropForeign([$column]));
        }
        foreach (self::COLUMNS as $table => $columns) {
            Schema::table($table, function (Blueprint $t) use ($columns, $length) {
                foreach ($columns as $column => $nullable) {
                    $t->string($column, $length)->nullable($nullable)->change();
                }
            });
        }
        foreach (self::FOREIGN_KEYS as [$table, $column, $references, $onDelete]) {
            Schema::table($table, fn (Blueprint $t) => $t->foreign($column)->references($column)->on($references)
                ->cascadeOnUpdate()->onDelete($onDelete));
        }
    }
};
