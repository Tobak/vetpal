<?php

namespace Tests\Feature\Database;

use App\Support\Registry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** database/migrations: record IDs and the links to them are VARCHAR(30), with their foreign keys intact. */
class RecordIdColumnsTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_every_record_id_and_link_is_varchar_30(): void
    {
        foreach (Registry::TABLES as $table => $m) {
            foreach ($m['fields'] as $column => $f) {
                if ($column === $m['pk'] || $f['type'] === 'fk') {
                    $this->assertSame('varchar(30)', Schema::getColumnType($table, $column, true), "$table.$column");
                }
            }
        }
        $this->assertSame('varchar(30)', Schema::getColumnType('notifications', 'reminder_id', true));
        $this->assertSame('varchar(30)', Schema::getColumnType('notifications', 'patient_id', true));
    }

    public function test_foreign_keys_cascade_on_update_and_delete(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $long = str_repeat('P', 30);
        DB::table('patients')->where('patient_id', $patient->patient_id)->update(['patient_id' => $long]); // cascades on update
        $this->assertSame(1, DB::table('patients')->where('patient_id', $long)->count());

        DB::table('owners')->where('owner_id', $patient->owner_id)->delete(); // cascades on delete
        $this->assertSame(0, DB::table('patients')->count());
    }
}
