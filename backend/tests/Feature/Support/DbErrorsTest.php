<?php

namespace Tests\Feature\Support;

use App\Support\DbErrors;
use App\Support\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** Real MySQL errors, raised by the schema's constraints, become readable messages. */
class DbErrorsTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        app()->setLocale('en');
    }

    private function messageFor(callable $query): string
    {
        try {
            $query();
        } catch (QueryException $e) {
            return DbErrors::message($e);
        }
        $this->fail('expected a database error');
    }

    public function test_deleting_a_referenced_record(): void
    {
        // Every link now cascades, so MySQL's 1451 can't happen here: the message is checked on a simulated one.
        $pdo = new \PDOException('Cannot delete or update a parent row');
        $pdo->errorInfo = ['23000', 1451, 'Cannot delete or update a parent row: a foreign key constraint fails'];
        $e = new QueryException('mysql', 'delete from owners', [], $pdo);
        $this->assertTrue(DbErrors::isReferenced($e));
        $this->assertSame('This record is referenced by other records and cannot be deleted/changed.', DbErrors::message($e));
    }

    public function test_linking_to_a_missing_record(): void
    {
        $this->assertSame('Referenced record does not exist (owner_id).', $this->messageFor(
            fn () => DB::table('patients')->insert(['user_id' => $this->user->id, 'patient_id' => 'P900', 'owner_id' => 'O404', 'name' => 'X', 'species_id' => $this->speciesId('Dog')])));
    }

    public function test_linking_to_another_users_record(): void
    {
        $theirs = Tenant::act($this->otherClinic()->id, fn () => $this->makePatient());
        $mine = $this->makePatient();
        // Their owner's code exists — but not for this user.
        $this->assertSame('Referenced record does not exist (owner_id).', $this->messageFor(
            fn () => DB::table('patients')->insert(['user_id' => $this->user->id, 'patient_id' => 'P900', 'owner_id' => 'O002', 'name' => 'X', 'species_id' => $this->speciesId('Dog')])));
        $this->assertSame('O001', $theirs->owner_id);
        $this->assertSame('O001', $mine->owner_id); // every user numbers from O001
        // A link that is only cleared carries its user: it can't be someone else's either.
        $this->assertSame('Referenced record does not exist (appointment_id).', $this->messageFor(
            fn () => DB::table('clinical_history')->insert(['user_id' => $this->user->id, 'record_id' => 'H900', 'patient_id' => 'P001',
                'visit_date' => '2026-10-01', 'appointment_id' => 'A001', 'appointment_user_id' => $this->user->id + 1])));
    }

    public function test_duplicate_unique_value(): void
    {
        $this->makePatient(['microchip' => 'GR1']);
        $this->assertSame('Duplicate value: Microchip must be unique.', $this->messageFor(fn () => $this->makePatient(['microchip' => 'GR1'])));
    }

    public function test_too_long_value(): void
    {
        $this->assertSame('A value is too long for its field.', $this->messageFor(
            fn () => DB::table('owners')->insert(['user_id' => $this->user->id, 'owner_id' => 'O900', 'name' => str_repeat('x', 300)])));
    }
}
