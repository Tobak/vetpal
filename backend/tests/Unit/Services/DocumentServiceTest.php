<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\DocumentRepository;
use App\Repositories\RecordRepository;
use App\Services\DocumentService;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class DocumentServiceTest extends TestCase
{
    private MockInterface&DocumentRepository $documents;

    private MockInterface&RecordRepository $records;

    protected function setUp(): void
    {
        parent::setUp();
        $this->documents = Mockery::mock(DocumentRepository::class);
        $this->records = Mockery::mock(RecordRepository::class);
    }

    private function service(): DocumentService
    {
        return new DocumentService($this->documents, $this->records);
    }

    /** A clinic with a letterhead on it, as App\Models\User::letterhead reads one. */
    private function clinic(): User
    {
        return (new User)->forceFill(['name' => 'Κτηνιατρείο Αθηνών', 'email' => 'vet@example.com',
            'address' => 'Λ. Αλεξάνδρας 12', 'town' => 'Αθήνα', 'postal_code' => '11473',
            'phone' => '2106543210', 'vat_number' => '123456789']);
    }

    public function test_a_statement_carries_the_owner_their_animals_and_the_letterhead(): void
    {
        $this->records->shouldReceive('find')->once()->with('owners', 'O001')->andReturn([
            'owner_id' => 'O001', 'name' => 'Μαρία Παπαδοπούλου', 'phone' => '6900000001',
            'address' => 'Ιθάκης 3', 'municipality' => 'Αθήνα', 'postal_code' => '11253',
            'landline' => null, 'email' => 'maria@example.com', 'vat_number' => '987654321',
            // On the row and no business of a sheet she signs.
            'user_id' => 7, 'email_confirmed_as' => 'maria@example.com', 'email_confirmed' => true,
        ]);
        $this->documents->shouldReceive('petsOf')->once()->with('O001')
            ->andReturn([['patient_id' => 'P001', 'name' => 'Λούνα', 'species' => 'Σκύλος']]);

        $sheet = $this->service()->consent('O001', $this->clinic());

        $this->assertSame(['owner_id', 'name', 'address', 'municipality', 'postal_code', 'phone', 'landline', 'email', 'vat_number'],
            array_keys($sheet['owner']));
        $this->assertSame('Λούνα', $sheet['patients'][0]['name']);
        $this->assertSame('Κτηνιατρείο Αθηνών', $sheet['practice']['name']);
        $this->assertSame('11473', $sheet['practice']['postal_code']);
    }

    public function test_an_owner_of_another_clinic_is_a_404(): void
    {
        $this->records->shouldReceive('find')->once()->with('owners', 'O999')->andReturn(null);

        $this->expectException(RecordException::class);
        $this->service()->consent('O999', $this->clinic());
    }

    public function test_a_history_names_every_part_and_hangs_the_medicines_off_their_prescriptions(): void
    {
        $this->documents->shouldReceive('patient')->once()->with('P001')
            ->andReturn((object) ['patient_id' => 'P001', 'name' => 'Λούνα', 'owner' => 'Μαρία Παπαδοπούλου']);
        $this->documents->shouldReceive('visits')->once()->with('P001', DocumentService::MAX_ROWS + 1)
            ->andReturn([['record_id' => 'H002', 'visit_date' => '2026-11-10'], ['record_id' => 'H001', 'visit_date' => '2026-10-01']]);
        $this->documents->shouldReceive('stays')->once()->with('P001', DocumentService::MAX_ROWS + 1)->andReturn([]);
        $this->documents->shouldReceive('medications')->once()->with('P001', DocumentService::MAX_ROWS + 1)->andReturn([]);
        $this->documents->shouldReceive('prescriptions')->once()->with('P001', DocumentService::MAX_ROWS + 1)
            ->andReturn([['prescription_id' => 'Q002'], ['prescription_id' => 'Q001']]);
        // One read for the medicines of every prescription on the sheet.
        $this->documents->shouldReceive('prescribedMedicines')->once()->with(['Q002', 'Q001'])->andReturn([
            ['item_id' => 'N001', 'prescription_id' => 'Q001', 'medicine' => 'Αμοξικιλλίνη'],
            ['item_id' => 'N002', 'prescription_id' => 'Q001', 'medicine' => 'Μελοξικάμη'],
        ]);

        $sheet = $this->service()->history('P001', $this->clinic());

        $this->assertSame('Λούνα', $sheet['patient']['name']);
        $this->assertSame(['H002', 'H001'], array_column($sheet['visits'], 'record_id'));
        // A prescription whose medicines have all been deleted keeps an empty
        // list: it was written, which is what the history records.
        $this->assertSame([], $sheet['prescriptions'][0]['medicines']);
        $this->assertSame(['Αμοξικιλλίνη', 'Μελοξικάμη'], array_column($sheet['prescriptions'][1]['medicines'], 'medicine'));
        $this->assertSame([], $sheet['cut']);
        $this->assertSame(DocumentService::MAX_ROWS, $sheet['limit']);
        $this->assertSame('Λ. Αλεξάνδρας 12', $sheet['practice']['address']);
    }

    public function test_a_part_with_more_rows_than_the_sheet_prints_is_cut_at_the_cap_and_says_so(): void
    {
        $many = array_map(fn (int $n) => ['record_id' => 'H'.$n, 'visit_date' => '2026-11-10'],
            range(1, DocumentService::MAX_ROWS + 1));
        $this->documents->shouldReceive('patient')->andReturn((object) ['patient_id' => 'P001']);
        $this->documents->shouldReceive('visits')->andReturn($many);
        $this->documents->shouldReceive('stays')->andReturn([]);
        $this->documents->shouldReceive('medications')->andReturn([]);
        $this->documents->shouldReceive('prescriptions')->andReturn([]);
        $this->documents->shouldReceive('prescribedMedicines')->with([])->andReturn([]);

        $sheet = $this->service()->history('P001', $this->clinic());

        $this->assertCount(DocumentService::MAX_ROWS, $sheet['visits']);
        // Newest first, so what is left off is the oldest — the last row read.
        $this->assertSame('H1', $sheet['visits'][0]['record_id']);
        $this->assertSame(['visits'], $sheet['cut']);
    }

    public function test_an_animal_of_another_clinic_is_a_404(): void
    {
        $this->documents->shouldReceive('patient')->once()->with('P999')->andReturn(null);

        $this->expectException(RecordException::class);
        $this->service()->history('P999', $this->clinic());
    }

    public function test_a_stay_report_carries_the_animal_and_the_checks_oldest_first(): void
    {
        $this->documents->shouldReceive('stay')->once()->with('Y001')
            ->andReturn((object) ['stay_id' => 'Y001', 'patient_id' => 'P001', 'patient_name' => 'Λούνα',
                'admitted_at' => '2026-11-10 03:20:00', 'status' => 'in', 'cage' => 'Κλουβί 3']);
        $this->documents->shouldReceive('patient')->once()->with('P001')
            ->andReturn((object) ['patient_id' => 'P001', 'name' => 'Λούνα', 'owner' => 'Μαρία Παπαδοπούλου']);
        // The repository reads them newest first; the sheet is read down its hours.
        $this->documents->shouldReceive('checks')->once()->with('Y001', DocumentService::MAX_ROWS + 1)
            ->andReturn([['sheet_id' => 'Z003', 'checked_at' => '2026-11-11 08:00:00'],
                ['sheet_id' => 'Z002', 'checked_at' => '2026-11-10 20:00:00'],
                ['sheet_id' => 'Z001', 'checked_at' => '2026-11-10 04:00:00']]);

        $report = $this->service()->stay('Y001', $this->clinic());

        $this->assertSame('Y001', $report['stay']['stay_id']);
        $this->assertSame('Μαρία Παπαδοπούλου', $report['patient']['owner']);
        $this->assertSame(['Z001', 'Z002', 'Z003'], array_column($report['checks'], 'sheet_id'));
        $this->assertSame([], $report['cut']);
        $this->assertSame(DocumentService::MAX_ROWS, $report['limit']);
        $this->assertSame('Κτηνιατρείο Αθηνών', $report['practice']['name']);
    }

    public function test_a_stay_whose_animal_was_deleted_asks_for_no_animal(): void
    {
        $this->documents->shouldReceive('stay')->once()->with('Y001')
            ->andReturn((object) ['stay_id' => 'Y001', 'patient_id' => null, 'patient_name' => 'Λούνα']);
        // Never asked for: a null code would read another clinic's nothing, and
        // the name the stay kept is what the report heads itself with [186].
        $this->documents->shouldReceive('patient')->never();
        $this->documents->shouldReceive('checks')->once()->andReturn([]);

        $report = $this->service()->stay('Y001', $this->clinic());

        $this->assertNull($report['patient']);
        $this->assertSame('Λούνα', $report['stay']['patient_name']);
        $this->assertSame([], $report['checks']);
    }

    public function test_a_stay_with_more_checks_than_the_sheet_prints_keeps_the_newest(): void
    {
        // Newest first, as the repository reads them: Z1 is this morning's.
        $many = array_map(fn (int $n) => ['sheet_id' => 'Z'.$n], range(1, DocumentService::MAX_ROWS + 1));
        $this->documents->shouldReceive('stay')->andReturn((object) ['stay_id' => 'Y001', 'patient_id' => null]);
        $this->documents->shouldReceive('checks')->andReturn($many);

        $report = $this->service()->stay('Y001', $this->clinic());

        $this->assertCount(DocumentService::MAX_ROWS, $report['checks']);
        $this->assertSame(['checks'], $report['cut']);
        // The oldest check is the one left off, and the list is still turned the
        // right way up: the last of it is the newest.
        $this->assertSame('Z'.DocumentService::MAX_ROWS, $report['checks'][0]['sheet_id']);
        $this->assertSame('Z1', $report['checks'][DocumentService::MAX_ROWS - 1]['sheet_id']);
    }

    public function test_a_stay_of_another_clinic_is_a_404(): void
    {
        $this->documents->shouldReceive('stay')->once()->with('Y999')->andReturn(null);

        $this->expectException(RecordException::class);
        $this->service()->stay('Y999', $this->clinic());
    }
}
