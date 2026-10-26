<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Services\ImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** A clinic switching from another program: its clients CSV, then its pets in Excel. */
class ImportServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private ImportService $import;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seedClinic();
        app()->setLocale('en');
        $this->import = app(ImportService::class);
    }

    private function upload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function clientsCsv(): UploadedFile
    {
        return $this->upload('clients.csv', iconv('UTF-8', 'CP1253',
            "Κωδικός;Ονοματεπώνυμο;Κινητό;Α.Φ.Μ.\n"
            ."K1;Μαρία Παπαδοπούλου;+30 690 000 0001;094019245\n"
            ."K2;Νίκος Γεωργίου;6977 111 222;\n"
            ."K3;;6900000003;123456789\n"));
    }

    /** A zip of [entry name => content]. */
    private function zip(string $name, array $entries): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($entries as $entry => $content) {
            $content === null ? $zip->addEmptyDir($entry) : $zip->addFromString($entry, $content);
        }
        $zip->close();

        return new UploadedFile($path, $name, null, null, true);
    }

    public function test_a_zip_is_read_file_by_file_folders_through_other_files_passed_over(): void
    {
        $z = $this->import->analyzeZip($this->zip('old program.zip', [
            'export/' => null,
            'export/clients.csv' => "Name;Phone\nΜαρία Παπαδοπούλου;6900000001\n",
            'export/vets/' => null,
            'export/vets/vets.csv' => "Name;Phone;License number\nΔρ. Α;2310555101;ΘΕΣ-1\n",
            'export/broken.xlsx' => 'not a spreadsheet',
            'export/medications.csv' => "Drug;Dose\n",
            'export/readme.pdf' => '%PDF',
            'export/~$clients.xlsx' => 'lock',
            '__MACOSX/export/._clients.csv' => 'mac',
        ]));
        $this->assertSame(['clients.csv' => 'owners', 'vets.csv' => 'veterinarians'],
            array_column(array_map(fn ($a) => [$a['file'], $a['suggestion']['table']], $z['files']), 1, 0));
        $this->assertSame(3, $z['skipped']); // the PDF, Excel's lock file, the Mac's copy
        $this->assertSame(['medications.csv'], $z['empty']); // titles only: nothing to import, not an error
        $this->assertCount(1, $z['errors']);
        $this->assertStringStartsWith('broken.xlsx: ', $z['errors'][0]);

        // Each file then imports as usual.
        $a = $z['files'][0];
        $this->assertSame(1, $this->import->run($a['token'], 'owners', $a['suggestion']['mapping'])['stats']['inserted']);
    }

    public function test_a_zip_that_is_not_one_or_holds_nothing_to_import_is_refused(): void
    {
        foreach ([
            [$this->upload('clients.zip', 'not a zip'), 'clients.zip: not a zip file that can be read'],
            [$this->zip('photos.zip', ['a.jpg' => 'x']), 'photos.zip: the zip has no CSV or Excel files.'],
        ] as [$file, $message]) {
            try {
                $this->import->analyzeZip($file);
                $this->fail($message);
            } catch (RecordException $e) {
                $this->assertSame([$message], $e->errors);
            }
        }
    }

    public function test_clients_then_pets_by_owner_name_with_codes_kept_and_a_remembered_matching(): void
    {
        $a = $this->import->analyze($this->clientsCsv());
        $this->assertSame(['owners', 3], [$a['suggestion']['table'], $a['rows']]);
        $this->assertSame(['Μαρία Παπαδοπούλου', 'Νίκος Γεωργίου'], $a['columns'][1]['samples']);

        $r = $this->import->run($a['token'], 'owners', $a['suggestion']['mapping'], 'OldVet — clients');
        $this->assertSame(['inserted' => 2, 'updated' => 0, 'unchanged' => 0, 'failed' => 1], $r['stats']);
        $this->assertSame(1, $r['errors_total']);
        $this->assertStringStartsWith('Line 4: ', $r['errors'][0]); // K3: no name, bad VAT number
        $this->assertStringContainsString('The field «Name» is required', $r['errors'][0]);
        $this->assertDatabaseHas('owners', ['owner_id' => 'K1', 'phone' => '306900000001', 'vat_number' => '094019245']);

        // Pets in Excel: owner by name, species / breed by name, a European date.
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([
            ['Pet name', 'Species', 'Breed', 'Sex', 'Date of birth', 'Owner'],
            ['Λούνα', 'Σκύλος', 'Labrador', 'Θηλυκό', '12/04/2021', 'Μαρία Παπαδοπούλου'],
            ['Τομ', 'Cat', '', 'Male', ExcelDate::PHPToExcel(new \DateTime('2020-01-31')), 'νικος γεωργιου'], // any case / accents
            ['Ρεξ', 'Dog', '', 'Male', '', 'Κανένας'],
        ]);
        $book->getActiveSheet()->getStyle('E3')->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        (new Xlsx($book))->save($path);
        $p = $this->import->analyze(new UploadedFile($path, 'pets.xlsx', null, null, true));
        $this->assertSame('patients', $p['suggestion']['table']);
        $r = $this->import->run($p['token'], 'patients', $p['suggestion']['mapping']);
        $this->assertSame(['inserted' => 2, 'updated' => 0, 'unchanged' => 0, 'failed' => 1], $r['stats']);
        $this->assertSame(["Line 4: Unknown owner 'Κανένας'"], $r['errors']);
        $luna = DB::table('patients')->where('name', 'Λούνα')->first();
        $this->assertSame(['K1', '2021-04-12', 'Female', $this->breedId('Dog', 'Labrador')], [$luna->owner_id, $luna->date_of_birth, $luna->sex, $luna->breed_id]);
        $this->assertSame(['K2', '2020-01-31'], [DB::table('patients')->where('name', 'Τομ')->value('owner_id'), DB::table('patients')->where('name', 'Τομ')->value('date_of_birth')]);

        // The same clients file again: the remembered matching is suggested; existing codes update, nothing doubles.
        $again = $this->import->analyze($this->clientsCsv());
        $this->assertSame(['owners', 'OldVet — clients'], [$again['suggestion']['table'], $again['suggestion']['saved']]);
        $r = $this->import->run($again['token'], 'owners', $again['suggestion']['mapping']);
        $this->assertSame(['inserted' => 0, 'updated' => 0, 'unchanged' => 2, 'failed' => 1], $r['stats']);
        $this->assertDatabaseCount('owners', 2);
    }

    public function test_bad_requests_are_refused(): void
    {
        $a = $this->import->analyze($this->clientsCsv());
        foreach ([
            fn () => $this->import->run($a['token'], 'stock_batches', ['Κωδικός' => 'batch_id']),
            fn () => $this->import->run($a['token'], 'owners', []),
            fn () => $this->import->run($a['token'], 'owners', ['Κωδικός' => 'name', 'Ονοματεπώνυμο' => 'name']),
            fn () => $this->import->run($a['token'], 'owners', ['Κωδικός' => 'is_admin']),
            fn () => $this->import->run('../../.env', 'owners', ['Κωδικός' => 'owner_id']),
            fn () => $this->import->analyze($this->upload('script.php', '<?php echo 1;')),
        ] as $i => $call) {
            try {
                $call();
                $this->fail("case $i should be refused");
            } catch (RecordException $e) {
                $this->assertContains($e->status, [404, 422], "case $i");
            }
        }
        $this->assertDatabaseCount('owners', 0);
    }

    public function test_the_uploaded_file_is_gone_after_the_import(): void
    {
        $a = $this->import->analyze($this->clientsCsv());
        $this->assertCount(1, Storage::disk('local')->files('imports'));
        $this->import->run($a['token'], 'owners', $a['suggestion']['mapping']);
        $this->assertSame([], Storage::disk('local')->files('imports'));
        $this->expectExceptionObject(new RecordException(['The uploaded file has expired: upload it again.'], 404));
        $this->import->run($a['token'], 'owners', $a['suggestion']['mapping']);
    }

    /** Analyse a CSV and import it with the suggested matching. */
    private function importCsv(string $name, string $content, string $table): array
    {
        $a = $this->import->analyze($this->upload($name, $content));
        $this->assertSame($table, $a['suggestion']['table']);

        return $this->import->run($a['token'], $table, $a['suggestion']['mapping']);
    }

    public function test_a_code_that_is_another_records_in_vetpal_overwrites_nothing(): void
    {
        $eleni = $this->create('owners', ['name' => 'Ελένη Μαυρίδου', 'phone' => '306944123456']);
        $r = $this->importCsv('clients.csv', "Code;Name;Phone\n{$eleni->owner_id};Γιώργος Σταθόπουλος;6977654321\n{$eleni->owner_id};ελενη μαυριδου;6944000000\n", 'owners');

        $this->assertSame(['inserted' => 0, 'updated' => 1, 'unchanged' => 0, 'failed' => 1], $r['stats']);
        $this->assertSame(["Line 2: Code {$eleni->owner_id} is already used in VetPal for «Ελένη Μαυρίδου»: leave the code column out, or fix the code."], $r['errors']);
        $this->assertDatabaseHas('owners', ['owner_id' => $eleni->owner_id, 'name' => 'ελενη μαυριδου', 'phone' => '6944000000']); // the same person: updated
        $this->assertDatabaseMissing('owners', ['name' => 'Γιώργος Σταθόπουλος']);
    }

    public function test_the_same_file_without_codes_twice_adds_nothing_the_second_time(): void
    {
        $clients = "Name;Phone;VAT\nΕλένη Μαυρίδου;+30 6944 123456;\nΚώστας Νέος;;EL094019245\n";
        $pets = "Pet name;Species;Owner\nΜπόμπος;Dog;Ελένη Μαυρίδου\nΖιζή;Cat;Κώστας Νέος\n";
        $this->assertSame(2, $this->importCsv('clients.csv', $clients, 'owners')['stats']['inserted']);
        $this->assertSame(2, $this->importCsv('pets.csv', $pets, 'patients')['stats']['inserted']);

        $this->assertSame(['inserted' => 0, 'updated' => 0, 'unchanged' => 2, 'failed' => 0], $this->importCsv('clients.csv', $clients, 'owners')['stats']);
        $this->assertSame(['inserted' => 0, 'updated' => 0, 'unchanged' => 2, 'failed' => 0], $this->importCsv('pets.csv', $pets, 'patients')['stats']);
        $this->assertSame(2, DB::table('owners')->count());

        // A namesake with other contact details is someone else.
        $this->assertSame(1, $this->importCsv('clients.csv', "Name;Phone\nΕλένη Μαυρίδου;6900000009\n", 'owners')['stats']['inserted']);
        $this->assertSame(3, DB::table('owners')->count());
    }

    public function test_the_example_files_import_in_order_without_an_error_in_greek_and_english(): void
    {
        foreach (['el', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach (ImportService::TABLES as $table) {
                $t = $this->import->template($table, true);
                $path = tempnam(sys_get_temp_dir(), 'ex').'.xlsx';
                (new Xlsx($t['spreadsheet']))->save($path);
                $a = $this->import->analyze(new UploadedFile($path, $t['name'], null, null, true));
                $this->assertSame($table, $a['suggestion']['table'], "$locale $table");
                $r = $this->import->run($a['token'], $table, $a['suggestion']['mapping']);
                $this->assertSame([], $r['errors'], "$locale $table");
                $this->assertGreaterThan(0, $r['stats']['inserted'], "$locale $table");
            }
        }
        $this->assertDatabaseHas('owners', ['name' => 'Ελένη Μαυρίδου', 'vat_number' => '094019245', 'phone' => '6944123456']);
        $this->assertDatabaseHas('patients', ['name' => 'Bobby', 'microchip' => '826000024680135', 'sterilized' => 'yes',
            'sterilized_on' => '2022-03-15', 'color' => 'Yellow', 'passport_number' => 'GB52-0012345']);
        $this->assertDatabaseHas('patients', ['name' => 'Ρόκυ', 'sterilized' => 'no']); // «Όχι» in the Greek file
        $this->assertSame(6, DB::table('appointments')->where('status', 'scheduled')->count());
        $this->assertSame(4, DB::table('medications')->count());
    }

    public function test_namesake_pets_told_apart_by_their_owner(): void
    {
        $this->makePatient(); // Λούνα of Μαρία Παπαδοπούλου
        $nikos = $this->create('owners', ['name' => 'Νίκος Γεωργίου']);
        $this->create('patients', ['owner_id' => $nikos->owner_id, 'name' => 'Λούνα', 'species_id' => $this->speciesId('Cat')]);

        $a = $this->import->analyze($this->upload('appointments.csv',
            "Patient;Owner;Date;Status\nΛούνα;Νίκος Γεωργίου;21/10/2026 10:00;Scheduled\nΛούνα;;22/10/2026 10:00;Scheduled\nΛούνα;Κανένας;23/10/2026 10:00;Scheduled\n"));
        $this->assertSame('appointments', $a['suggestion']['table']);
        $this->assertSame(['patient_id:name', 'patient_id:with'], [$a['suggestion']['mapping']['Patient'], $a['suggestion']['mapping']['Owner']]);

        $r = $this->import->run($a['token'], 'appointments', $a['suggestion']['mapping']);
        $this->assertSame(['inserted' => 1, 'updated' => 0, 'unchanged' => 0, 'failed' => 2], $r['stats']);
        $this->assertSame([
            'Line 3: «Λούνα» matches more than one patients: add a column with the owner or use the code',
            "Line 4: Unknown patient 'Λούνα — Κανένας'",
        ], $r['errors']);
        $this->assertSame($nikos->owner_id, DB::table('patients')->where('patient_id', DB::table('appointments')->value('patient_id'))->value('owner_id'));
    }
}
