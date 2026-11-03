<?php

namespace Tests\Feature\Services;

use App\Services\ExportService;
use App\Services\ImportService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;
use ZipArchive;

/** Everything exported at once, and the zip's files imported back. */
class ExportServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const TABLES = ['owners', 'patients', 'veterinarians', 'appointments', 'clinical_history', 'medications'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seedClinic();
        app()->setLocale('el');
    }

    /** Λούνα with an appointment, a visit (weighed) and a medication; a namesake Λούνα of another owner; a vet. */
    private function clinic(): void
    {
        $luna = $this->makePatient(['date_of_birth' => '2021-04-12', 'breed_id' => $this->breedId('Dog', 'Labrador')]);
        $nikos = $this->create('owners', ['name' => 'Νίκος Γεωργίου', 'phone' => '0030690000002', 'vat_number' => '094019245']);
        $this->create('patients', ['owner_id' => $nikos->owner_id, 'name' => 'Λούνα', 'species_id' => $this->speciesId('Cat')]);
        $vet = $this->create('veterinarians', ['name' => 'Άννα Κωνσταντίνου', 'status' => 'active']);
        $appointment = $this->create('appointments', ['patient_id' => $luna->patient_id, 'veterinarian_id' => $vet->veterinarian_id,
            'room_id' => $this->roomId(),
            'start_time' => '2026-09-30 15:30:00', 'end_time' => '2026-09-30 16:00:00', 'status' => 'completed', 'reason' => 'Έλεγχος']);
        $this->create('clinical_history', ['patient_id' => $luna->patient_id, 'appointment_id' => $appointment->appointment_id,
            'visit_date' => '2026-09-30', 'weight_kg' => '18.45', 'diagnosis' => 'Υγιής']);
        $this->create('clinical_history', ['patient_id' => $luna->patient_id, 'visit_date' => '2026-10-02', 'complaint' => 'Βήχας']);
        $this->create('medications', ['patient_id' => $luna->patient_id, 'drug' => 'Αμοξικιλλίνη', 'route' => 'oral', 'start_date' => '2026-10-02', 'end_date' => '2026-10-09']);
    }

    /** Columns a round trip can't bring back, and shouldn't: see snapshot(). */
    private const CONFIRMATION = ['email_confirmed_as', 'email_confirmed_at', 'email_token', 'email_token_for', 'email_token_at'];

    /**
     * Every exportable table's rows, for comparing before and after — without
     * whether an owner has confirmed their email address.
     *
     * The export carries the Registry's fields, and that is not one of them on
     * purpose: it is the owner's own answer, not something a clinic types, and
     * a column in a spreadsheet anybody can edit would make "confirmed" mean
     * nothing at all. So an export read back into an **empty** VetPal brings
     * the addresses without the answers, which is right — this clinic has been
     * told nothing yet. Read back onto the clinic's own records it changes
     * nothing either way, the address being the same one.
     * The test below says both outright.
     */
    private function snapshot(): array
    {
        $out = [];
        foreach (self::TABLES as $t) {
            $out[$t] = DB::table($t)->orderBy(DB::raw('1'))->get()
                ->map(fn ($r) => array_diff_key((array) $r, array_flip(self::CONFIRMATION)))->all();
        }

        return $out;
    }

    /** The zip's files: [name => local path]. */
    private function unzip(string $zipPath): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath));
        $dir = sys_get_temp_dir().'/vetpal-export-test-'.uniqid();
        $zip->extractTo($dir);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[$zip->getNameIndex($i)] = "$dir/".$zip->getNameIndex($i);
        }
        $zip->close();

        return $files;
    }

    /** Import every file as the import page would: its suggested list and matching. */
    private function importAll(array $files): array
    {
        $import = app(ImportService::class);
        $stats = [];
        foreach ($files as $name => $path) {
            $a = $import->analyze(new UploadedFile($path, $name, null, null, true));
            $r = $import->run($a['token'], $a['suggestion']['table'], $a['suggestion']['mapping']);
            $this->assertSame([], $r['errors'], $name);
            $stats[$a['suggestion']['table']] = $r['stats'];
        }

        return $stats;
    }

    public function test_one_file_per_list_in_import_order(): void
    {
        $this->clinic();
        $export = app(ExportService::class)->zip();
        $this->assertStringEndsWith('.zip', $export['name']);
        $files = $this->unzip($export['path']);

        $this->assertSame(['1 - Ιδιοκτήτες.xlsx', '2 - Ασθενείς.xlsx', '3 - Κτηνίατροι.xlsx', '4 - Ραντεβού.xlsx', '5 - Ιατρικό ιστορικό.xlsx', '6 - Φαρμακευτική αγωγή.xlsx'],
            array_keys($files));

        $visits = IOFactory::load($files['5 - Ιατρικό ιστορικό.xlsx'])->getActiveSheet()->toArray(null, true, false);
        $titles = $visits[0];
        $row = array_combine($titles, $visits[1]);
        $this->assertSame('2026-09-30', $row['Ημερομηνία επίσκεψης *']);
        $this->assertSame(18.45, $row['Βάρος (kg)']);
        $this->assertSame('Λούνα', $row['Ασθενής (όνομα) *']);
        $this->assertSame('Μαρία Παπαδοπούλου', $row['Ιδιοκτήτης (όνομα)']);
        $this->assertSame('2026-09-30 15:30', $row['Ραντεβού (όνομα)']);
        $this->assertNull(array_combine($titles, $visits[2])['Βάρος (kg)']); // not weighed: empty
        // Linked records by code first (import uses it), the name beside it to read.
        $this->assertLessThan(array_search('Ασθενής (όνομα) *', $titles), array_search('Ασθενής (κωδικός) *', $titles));

        $phone = IOFactory::load($files['1 - Ιδιοκτήτες.xlsx'])->getActiveSheet()->toArray()[2];
        $this->assertContains('0030690000002', $phone); // as text: the leading zeros stay
    }

    public function test_the_export_imports_back_unchanged_and_into_an_empty_vetpal(): void
    {
        $this->clinic();
        $before = $this->snapshot();
        $files = $this->unzip(app(ExportService::class)->zip()['path']);

        // Into the same VetPal: every row is found by its code and nothing changes.
        foreach ($this->importAll($files) as $table => $stats) {
            $this->assertSame(0, $stats['inserted'] + $stats['updated'] + $stats['failed'], $table);
        }
        $this->assertEquals($before, $this->snapshot());

        // Into an empty one: everything comes back with the same codes, namesakes on the right owner.
        foreach (array_reverse(self::TABLES) as $t) {
            DB::table($t)->delete();
        }
        $this->importAll($files);
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_the_zip_itself_imports_back(): void
    {
        $this->clinic();
        $before = $this->snapshot();
        $export = app(ExportService::class)->zip();
        foreach (array_reverse(self::TABLES) as $t) {
            DB::table($t)->delete();
        }

        $import = app(ImportService::class);
        $z = $import->analyzeZip(new UploadedFile($export['path'], $export['name'], null, null, true));
        $this->assertSame([[], 0, []], [$z['errors'], $z['skipped'], $z['empty']]);
        $this->assertSame(self::TABLES, array_map(fn ($a) => $a['suggestion']['table'], $z['files']));
        foreach ($z['files'] as $a) {
            $this->assertSame([], $import->run($a['token'], $a['suggestion']['table'], $a['suggestion']['mapping'])['errors'], $a['file']);
        }
        $this->assertEquals($before, $this->snapshot());
    }

    /**
     * What a round trip does to an owner's confirmed address, which the export
     * itself says nothing about (see snapshot()): read back onto the clinic's
     * own records it is left as it was — every row is found by its code and
     * the address hasn't changed — while into an empty VetPal the address
     * comes back and the answer doesn't, nobody having confirmed anything to
     * that one.
     */
    public function test_a_confirmed_address_survives_a_round_trip_but_not_an_empty_vetpal(): void
    {
        $this->clinic(); // makePatient's owner has confirmed hers
        $maria = fn (string $column) => Tenant::table('owners')->where('name', 'Μαρία Παπαδοπούλου')->value($column);
        // Each read into its own variable: two identical calls are one value to PHPStan.
        $atFirst = $maria('email_confirmed_as');
        $this->assertSame('maria@example.com', $atFirst);
        $files = $this->unzip(app(ExportService::class)->zip()['path']);

        $this->importAll($files);
        $afterReadingItBack = $maria('email_confirmed_as');
        $this->assertSame('maria@example.com', $afterReadingItBack);

        foreach (array_reverse(self::TABLES) as $t) {
            DB::table($t)->delete();
        }
        $this->importAll($files);

        $address = $maria('email');
        $intoAnEmptyOne = $maria('email_confirmed_as');
        $this->assertSame('maria@example.com', $address);
        $this->assertNull($intoAnEmptyOne);
    }

    public function test_an_empty_vetpal_exports_the_column_titles_only(): void
    {
        $files = $this->unzip(app(ExportService::class)->zip()['path']);
        $this->assertCount(6, $files);
        $rows = IOFactory::load($files['2 - Ασθενείς.xlsx'])->getActiveSheet()->toArray();
        $this->assertContains('Όνομα *', $rows[0]);
        $this->assertSame([], array_filter(array_merge(...array_slice($rows, 1)), fn ($v) => $v !== null));
    }
}
