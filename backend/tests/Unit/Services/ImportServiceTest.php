<?php

namespace Tests\Unit\Services;

use App\Repositories\ImportRepository;
use App\Repositories\RecordRepository;
use App\Services\ImportService;
use App\Services\RecordService;
use Mockery;
use Tests\TestCase;

/** Matching suggestions and value conversions, without a database. */
class ImportServiceTest extends TestCase
{
    private function service(array $saved = []): ImportService
    {
        $imports = Mockery::mock(ImportRepository::class);
        $imports->shouldReceive('mappingsFor')->andReturn($saved);

        return new ImportService($imports, Mockery::mock(RecordRepository::class), Mockery::mock(RecordService::class));
    }

    /** Same column → field pairs, in any order. */
    private function assertSameMapping(array $expected, array $actual): void
    {
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    public function test_recognises_another_programs_client_columns(): void
    {
        app()->setLocale('el');
        $s = $this->service()->suggest(['Κωδικός', 'Ονοματεπώνυμο', 'Κινητό', 'E-mail', 'Α.Φ.Μ.', 'Διεύθυνση', 'Υπόλοιπο']);
        $this->assertSame('owners', $s['table']);
        $this->assertSameMapping(['Κωδικός' => 'owner_id', 'Ονοματεπώνυμο' => 'name', 'Κινητό' => 'phone', 'E-mail' => 'email', 'Α.Φ.Μ.' => 'vat_number', 'Διεύθυνση' => 'address'], $s['mapping']);
        $this->assertNull($s['saved']);
    }

    public function test_recognises_a_pets_list_with_its_owners_name(): void
    {
        $s = $this->service()->suggest(['Pet name', 'Species', 'Breed', 'Sex', 'Date of birth', 'Microchip', 'Owner']);
        $this->assertSame('patients', $s['table']);
        $this->assertSameMapping(['Pet name' => 'name', 'Species' => 'species_id:name', 'Breed' => 'breed_id:name', 'Sex' => 'sex',
            'Date of birth' => 'date_of_birth', 'Microchip' => 'microchip', 'Owner' => 'owner_id:name'], $s['mapping']);
    }

    public function test_the_file_name_tells_the_table_when_columns_dont(): void
    {
        $this->assertSame('owners', $this->service()->suggest(['Name', 'Phone'], 'clients.csv')['table']);
        $this->assertSame('veterinarians', $this->service()->suggest(['Name', 'Phone'], 'Κτηνίατροι 2026.xlsx')['table']);
        $this->assertSame('patients', $this->service()->suggest(['Name', 'Phone'], 'ζώα.xls')['table']);
    }

    public function test_a_remembered_matching_wins(): void
    {
        $s = $this->service(['patients' => ['name' => 'VetSoft — ζώα', 'mapping' => ['A' => 'name', 'Gone' => 'sex']]])->suggest(['A', 'B']);
        $this->assertSame(['table' => 'patients', 'mapping' => ['A' => 'name'], 'saved' => 'VetSoft — ζώα'], $s);
    }

    public function test_dates_as_other_programs_write_them(): void
    {
        foreach (['21/10/2026' => '2026-10-21', '1.2.2026' => '2026-02-01', '21-10-26' => '2026-10-21', '05/03/98' => '1998-03-05',
            '2026-10-21' => '2026-10-21', '31/02/2026' => '31/02/2026', 'soon' => 'soon'] as $in => $out) {
            $this->assertSame($out, ImportService::isoDate($in, false), $in);
        }
        $this->assertSame('2026-10-21 09:30', ImportService::isoDate('21/10/2026 9:30', true));
        $this->assertSame('2026-10-21 00:00', ImportService::isoDate('21/10/2026', true));
    }

    public function test_fold_ignores_case_accents_and_punctuation(): void
    {
        $this->assertSame('αφμ', ImportService::fold('Α.Φ.Μ.'));
        $this->assertSame('ονοματεπωνυμο πελατη', ImportService::fold('ΟΝΟΜΑΤΕΠΩΝΥΜΟ  Πελάτη:'));
        $this->assertSame('e mail', ImportService::fold('E-Mail'));
    }

    public function test_targets_offer_linked_records_by_name_and_by_code(): void
    {
        app()->setLocale('en');
        $targets = array_column($this->service()->targets('patients'), null, 'key');
        $this->assertSame(['label' => 'Owner (name)', 'required' => true], array_intersect_key($targets['owner_id:name'], ['label' => 1, 'required' => 1]));
        $this->assertSame('Owner (code)', $targets['owner_id']['label']);
        $this->assertFalse($targets['patient_id']['required']); // new records get a code
    }

    /**
     * A field that fills itself in is still offered — a clinic with several rooms
     * may well have the column — but a file without one is missing nothing.
     */
    public function test_a_room_is_offered_but_never_asked_for(): void
    {
        app()->setLocale('en');
        $targets = array_column($this->service()->targets('appointments'), null, 'key');

        $this->assertSame('Room (name)', $targets['room_id:name']['label']);
        $this->assertFalse($targets['room_id:name']['required']);
        $this->assertFalse($targets['room_id']['required']);
        // Beside one that really is required, so the two are told apart here.
        $this->assertTrue($targets['patient_id:name']['required']);
    }
}
