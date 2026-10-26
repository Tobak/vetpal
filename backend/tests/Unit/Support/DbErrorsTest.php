<?php

namespace Tests\Unit\Support;

use App\Support\DbErrors;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use PDOException;
use Tests\TestCase;

class DbErrorsTest extends TestCase
{
    /** A QueryException as MySQL would raise it, with its driver error code and message. */
    private function queryException(int $code, string $message): QueryException
    {
        $pdo = new PDOException($message);
        $pdo->errorInfo = ['HY000', $code, $message];

        return new QueryException('mysql', 'select 1', [], $pdo);
    }

    public function test_known_mysql_errors_get_readable_messages(): void
    {
        app()->setLocale('en');
        $this->assertSame('This record is referenced by other records and cannot be deleted/changed.',
            DbErrors::message($this->queryException(1451, 'Cannot delete or update a parent row')));
        $this->assertSame('Referenced record does not exist (owner_id).',
            DbErrors::message($this->queryException(1452, 'a foreign key constraint fails (... FOREIGN KEY (`owner_id`) REFERENCES ...)')));
        // The field is named by its label, not by the database's index name.
        $this->assertSame('Duplicate value: Microchip must be unique.',
            DbErrors::message($this->queryException(1062, "Duplicate entry 'GR1' for key 'patients.patients_microchip_unique'")));
        $this->assertSame('Duplicate value: License Number must be unique.',
            DbErrors::message($this->queryException(1062, "Duplicate entry 'K1' for key 'veterinarians_license_number_unique'")));
        $this->assertSame('Duplicate value: odd index must be unique.',
            DbErrors::message($this->queryException(1062, "Duplicate entry 'x' for key 'odd_index_unique'")));
        $this->assertSame('A value is too long for its field.', DbErrors::message($this->queryException(1406, 'Data too long')));
        $this->assertSame('A required value is missing.', DbErrors::message($this->queryException(1048, "Column 'name' cannot be null")));
        $this->assertSame('A value has an invalid format.', DbErrors::message($this->queryException(1292, 'Incorrect date value')));
    }

    public function test_messages_follow_the_locale(): void
    {
        app()->setLocale('el');
        $this->assertSame('Η εγγραφή χρησιμοποιείται από άλλες εγγραφές και δεν μπορεί να διαγραφεί ή να αλλάξει.',
            DbErrors::message($this->queryException(1451, 'x')));
        $this->assertSame('Διπλή τιμή: το πεδίο Μικροτσίπ πρέπει να είναι μοναδικό.',
            DbErrors::message($this->queryException(1062, "Duplicate entry 'GR1' for key 'patients.patients_microchip_unique'")));
    }

    public function test_unknown_errors_are_logged_and_stay_generic(): void
    {
        app()->setLocale('en');
        Log::shouldReceive('error')->once()->withArgs(fn ($msg) => str_contains($msg, 'secret internal detail'));
        $this->assertSame('A database error occurred. Please try again.',
            DbErrors::message($this->queryException(2006, 'secret internal detail')));
    }

    public function test_is_referenced_detects_only_the_foreign_key_block(): void
    {
        $this->assertTrue(DbErrors::isReferenced($this->queryException(1451, 'x')));
        $this->assertFalse(DbErrors::isReferenced($this->queryException(1452, 'x')));
        $this->assertFalse(DbErrors::isReferenced($this->queryException(1062, 'x')));
    }
}
