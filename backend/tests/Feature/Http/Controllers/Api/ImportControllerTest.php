<?php

namespace Tests\Feature\Http\Controllers\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** /api/import/analyze and /api/import/run over HTTP. */
class ImportControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seedClinic();
    }

    private function csv(string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($path, $content);

        return new UploadedFile($path, 'vets.csv', null, null, true);
    }

    /** Where a file download's file is on disk. */
    private function downloadPath(TestResponse $response): string
    {
        $this->assertInstanceOf(BinaryFileResponse::class, $file = $response->baseResponse);

        return $file->getFile()->getPathname();
    }

    public function test_analyze_then_run(): void
    {
        $a = $this->api()->post('/api/import/analyze', ['file' => $this->csv("Name,Phone,License number\nΔρ. Α,2310555101,ΘΕΣ-1\n")], ['Accept' => 'application/json', 'X-Locale' => 'el'])
            ->assertOk()->assertJsonPath('suggestion.table', 'veterinarians')->assertJsonPath('rows', 1)
            ->assertJsonPath('tables.0.name', 'owners')->assertJsonPath('tables.0.label', 'Ιδιοκτήτες')->json();

        $this->api()->postJson('/api/import/run', ['token' => $a['token'], 'table' => 'veterinarians', 'mapping' => $a['suggestion']['mapping'] + ['Status' => '']])
            ->assertOk()->assertJsonPath('stats.failed', 1); // a vet needs a status: reported, not imported
        $this->assertDatabaseCount('veterinarians', 0);
    }

    public function test_a_filled_in_template_matches_back_by_itself(): void
    {
        $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου']);
        $response = $this->api()->get('/api/import/template/patients?lang=el')->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString(rawurlencode('Ασθενείς').'.xlsx', (string) $response->headers->get('Content-Disposition'));

        $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $book = IOFactory::load($path);
        $sheet = $book->getActiveSheet();
        $columns = $sheet->toArray()[0];
        $this->assertContains('Ιδιοκτήτης (όνομα) *', $columns);
        $sheet->fromArray(array_map(fn ($c) => ['Όνομα *' => 'Ρεξ', 'Ιδιοκτήτης (όνομα) *' => 'Μαρία Παπαδοπούλου', 'Είδος (όνομα) *' => 'Σκύλος', 'Φύλο' => 'Αρσενικό'][$c] ?? null, $columns), null, 'A2');
        (new Xlsx($book))->save($path);

        $a = $this->api()->post('/api/import/analyze', ['file' => new UploadedFile($path, 'Ασθενείς.xlsx', null, null, true)], ['Accept' => 'application/json', 'X-Locale' => 'en'])
            ->assertOk()->assertJsonPath('suggestion.table', 'patients')->json();
        $this->assertCount(count($columns), $a['suggestion']['mapping']); // every column, in another language too

        $this->api()->postJson('/api/import/run', ['token' => $a['token'], 'table' => 'patients', 'mapping' => $a['suggestion']['mapping']])
            ->assertOk()->assertJsonPath('stats.inserted', 1);
        $this->assertDatabaseHas('patients', ['name' => 'Ρεξ', 'sex' => 'Male']);
    }

    public function test_needs_a_login_and_a_spreadsheet(): void
    {
        $this->get('/api/import/template/owners', ['Accept' => 'application/json'])->assertUnauthorized();
        $this->postJson('/api/import/run', [])->assertUnauthorized();
        $this->api()->get('/api/import/template/stock_batches', ['Accept' => 'application/json'])->assertNotFound();
        $this->api()->post('/api/import/analyze', ['file' => UploadedFile::fake()->create('x.pdf', 1)], ['Accept' => 'application/json'])->assertStatus(422);
        $this->api()->postJson('/api/import/run', ['token' => 'nope', 'table' => 'owners', 'mapping' => ['a' => 'name']])->assertNotFound();
    }

    public function test_export_downloads_a_zip_in_the_chosen_language(): void
    {
        $this->makePatient();
        $response = $this->api()->get('/api/export?lang=el')->assertOk()->assertHeader('Content-Type', 'application/zip');
        $this->assertStringContainsString(rawurlencode('Εξαγωγή '.date('Y-m-d').'.zip'), (string) $response->headers->get('Content-Disposition'));

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($this->downloadPath($response)));
        $this->assertSame('2 - Ασθενείς.xlsx', $zip->getNameIndex(1));
        $zip->close();
    }

    public function test_export_and_zip_upload_need_a_login(): void
    {
        $this->getJson('/api/export')->assertUnauthorized();
        $this->postJson('/api/import/analyze-zip')->assertUnauthorized();
    }

    public function test_the_exported_zip_uploads_as_it_is(): void
    {
        $this->makePatient();
        $download = $this->downloadPath($this->api()->get('/api/export?lang=el')->assertOk());
        $upload = new UploadedFile($download, 'VetPal - Εξαγωγή.zip', null, null, true);

        // Owners and patients to import; the lists with nothing in them passed over, not reported as errors.
        $this->api()->post('/api/import/analyze-zip', ['file' => $upload], ['Accept' => 'application/json', 'X-Locale' => 'el'])
            ->assertOk()->assertJsonCount(2, 'files')->assertJsonPath('files.1.file', '2 - Ασθενείς.xlsx')
            ->assertJsonPath('files.1.suggestion.table', 'patients')->assertJsonPath('files.1.rows', 1)->assertJsonPath('errors', [])
            ->assertJsonPath('empty', ['3 - Κτηνίατροι.xlsx', '4 - Ραντεβού.xlsx', '5 - Ιατρικό ιστορικό.xlsx', '6 - Φαρμακευτική αγωγή.xlsx']);
    }
}
