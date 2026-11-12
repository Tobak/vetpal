<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Four tables stop being deleted by anything but their own delete:
 * `appointments`, `clinical_history`, `charges` and `stock_usage` — what the
 * clinic did, and what it charged and used doing it. Deleting a pet took all
 * of it with the pet, so tidying the records away destroyed the practice's
 * own history of a day and the money behind it; now the links are only
 * cleared ('set null') and each row **keeps the name** of what it pointed at,
 * so a visit still reads «Λούνα — Μαρία Παπαδοπούλου» and a use of a material
 * still reads «LOT-7 — Αμοξικιλλίνη» once the pet or the lot has gone.
 *
 * Each cleared link therefore gains two columns beside it:
 *
 *  - `{thing}_user_id`, because a link includes the user and the database
 *    can't clear user_id (the row's own) — App\Support\Tenant keeps it equal
 *    to user_id (Tenant::CLEARED_LINKS), exactly as room_id's copy is kept;
 *  - `{thing}_name`, where the name is written the moment the linked record is
 *    deleted (App\Services\RecordService::keepNames, the Registry's
 *    'keeps_name'), varchar(300) because a pet's name carries its owner's.
 *
 * Links already cleared (a vet, a room, a visit's appointment, a lot, a
 * service) gain the name column alone. `appointments.patient_id`,
 * `clinical_history.patient_id`, `stock_usage.record_id` and
 * `stock_usage.product_id` become nullable while the Registry still calls
 * those fields required, as `appointments.room_id` has been since
 * 2026_11_02_000001: a form, a drag and an import always write one, and only
 * deleting the linked record can leave a row without it.
 *
 * No CHECK keeps a user copy equal to user_id: MySQL refuses one on a column
 * a foreign key clears (error 3823), as 2026_10_26_000004 found.
 */
return new class extends Migration
{
    /**
     * The links that stop cascading: [table, column, linked table, linked key].
     * Their foreign key is replaced by one on ({thing}_user_id, column) that
     * the database can clear, and the old link's index — on (user_id, column)
     * — goes with it, the two wanting the same name.
     */
    private const FREED = [
        ['appointments', 'patient_id', 'patients', 'patient_id'],
        ['clinical_history', 'patient_id', 'patients', 'patient_id'],
        ['charges', 'record_id', 'clinical_history', 'record_id'],
        ['charges', 'appointment_id', 'appointments', 'appointment_id'],
        ['stock_usage', 'record_id', 'clinical_history', 'record_id'],
        ['stock_usage', 'product_id', 'products', 'product_id'],
    ];

    /** Columns that have to allow null before their link can be cleared: [table => columns]. */
    private const NULLABLE = [
        'appointments' => ['patient_id'],
        'clinical_history' => ['patient_id'],
        'stock_usage' => ['record_id', 'product_id'],
    ];

    public function up(): void
    {
        foreach (self::FREED as [$table, $column]) {
            $this->dropLink($table, $column);
        }

        // Literal table names: Larastan reads the migrations for a model's
        // columns, and a loop or a raw ALTER leaves it blind to these.
        Schema::table('appointments', function (Blueprint $t) {
            $t->unsignedBigInteger('patient_user_id')->nullable()->after('patient_id'); // cleared with patient_id
            $t->string('patient_name', 300)->nullable()->after('patient_user_id');      // kept when the pet is deleted
            $t->string('veterinarian_name', 300)->nullable()->after('veterinarian_user_id');
            $t->string('room_name', 300)->nullable()->after('room_user_id');
            $t->string('patient_id', 30)->nullable()->change();
        });
        Schema::table('clinical_history', function (Blueprint $t) {
            $t->unsignedBigInteger('patient_user_id')->nullable()->after('patient_id');
            $t->string('patient_name', 300)->nullable()->after('patient_user_id');
            $t->string('appointment_name', 300)->nullable()->after('appointment_user_id');
            $t->string('patient_id', 30)->nullable()->change();
        });
        Schema::table('charges', function (Blueprint $t) {
            $t->unsignedBigInteger('record_user_id')->nullable()->after('record_id');
            $t->string('record_name', 300)->nullable()->after('record_user_id');
            $t->unsignedBigInteger('appointment_user_id')->nullable()->after('appointment_id');
            $t->string('appointment_name', 300)->nullable()->after('appointment_user_id');
            $t->string('service_name', 300)->nullable()->after('service_user_id');
        });
        Schema::table('stock_usage', function (Blueprint $t) {
            $t->unsignedBigInteger('record_user_id')->nullable()->after('record_id');
            $t->string('record_name', 300)->nullable()->after('record_user_id');
            $t->unsignedBigInteger('product_user_id')->nullable()->after('product_id');
            $t->string('product_name', 300)->nullable()->after('product_user_id');
            $t->string('batch_name', 300)->nullable()->after('batch_user_id');
            $t->string('record_id', 30)->nullable()->change();
            $t->string('product_id', 30)->nullable()->change();
        });

        // The rows already here: each cleared link's copy of the user is its own
        // row's user, wherever the link is set.
        foreach (self::FREED as [$table, $column]) {
            DB::table($table)->whereNotNull($column)->update([self::userCopy($column) => DB::raw('user_id')]);
        }
        foreach (self::FREED as [$table, $column, $linked, $key]) {
            $this->link($table, $column, $linked, $key, 'null');
        }
    }

    public function down(): void
    {
        foreach (self::FREED as [$table, $column]) {
            $this->dropLink($table, $column);
        }

        Schema::table('appointments', fn (Blueprint $t) => $t->dropColumn(['patient_user_id', 'patient_name', 'veterinarian_name', 'room_name']));
        Schema::table('clinical_history', fn (Blueprint $t) => $t->dropColumn(['patient_user_id', 'patient_name', 'appointment_name']));
        Schema::table('charges', fn (Blueprint $t) => $t->dropColumn(['record_user_id', 'record_name', 'appointment_user_id', 'appointment_name', 'service_name']));
        Schema::table('stock_usage', fn (Blueprint $t) => $t->dropColumn(['record_user_id', 'record_name', 'product_user_id', 'product_name', 'batch_name']));

        // A row whose parent has been deleted since has nothing to point at and
        // cannot be made to: it is deleted here, which is what the cascade this
        // puts back would have done to it in the first place.
        foreach (self::NULLABLE as $table => $columns) {
            foreach ($columns as $column) {
                DB::table($table)->whereNull($column)->delete();
            }
        }
        Schema::table('appointments', fn (Blueprint $t) => $t->string('patient_id', 30)->nullable(false)->change());
        Schema::table('clinical_history', fn (Blueprint $t) => $t->string('patient_id', 30)->nullable(false)->change());
        Schema::table('stock_usage', function (Blueprint $t) {
            $t->string('record_id', 30)->nullable(false)->change();
            $t->string('product_id', 30)->nullable(false)->change();
        });

        foreach (self::FREED as [$table, $column, $linked, $key]) {
            $this->link($table, $column, $linked, $key, 'cascade');
        }
    }

    /** patient_id → patient_user_id, the copy of the user the database can clear. */
    private static function userCopy(string $column): string
    {
        return preg_replace('/_id$/', '', $column).'_user_id';
    }

    /** Drop a link and the index it left behind under the same name. */
    private function dropLink(string $table, string $column): void
    {
        $name = "{$table}_{$column}_foreign";
        Schema::table($table, fn (Blueprint $t) => $t->dropForeign($name));
        Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
    }

    /** The link again: cleared by the database (on its own copy of the user), or cascading (on user_id). */
    private function link(string $table, string $column, string $linked, string $key, string $onDelete): void
    {
        $local = $onDelete === 'null' ? [self::userCopy($column), $column] : ['user_id', $column];
        Schema::table($table, function (Blueprint $t) use ($local, $table, $column, $linked, $key, $onDelete) {
            $foreign = $t->foreign($local, "{$table}_{$column}_foreign")->references(['user_id', $key])->on($linked)->cascadeOnUpdate();
            if ($onDelete === 'null') {
                $foreign->nullOnDelete();
            } else {
                $foreign->cascadeOnDelete();
            }
        });
    }
};
