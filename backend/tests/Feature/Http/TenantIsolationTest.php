<?php

namespace Tests\Feature\Http;

use App\Models\User;
use App\Services\ExportService;
use App\Services\RecordService;
use App\Support\Registry;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Concerns\CreatesClinicRecords;
use Tests\Concerns\MakesUploads;
use Tests\TestCase;
use ZipArchive;

/**
 * Two clinics with the same codes (O001, P001, A001…): everything the API
 * shows, finds, changes or deletes for one user is theirs only. Alpha's
 * records all say "Alpha", Beta's "Beta" — so a leak shows as "Alpha" in
 * what Beta gets.
 */
class TenantIsolationTest extends TestCase
{
    use CreatesClinicRecords, MakesUploads, RefreshDatabase;

    private User $alpha;

    private User $beta;

    /** Alpha's file (an attachment ID is not per user). */
    private int $alphaFile;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        app()->setLocale('en');
        $this->seedClinic();
        $this->alpha = $this->user;
        $this->beta = $this->otherClinic('beta@example.com');
        Tenant::set(null);

        $this->clinic($this->alpha, 'Alpha');
        $this->clinic($this->beta, 'Beta');
        // Alpha has one owner more: O002 is a code only Alpha has.
        Tenant::act($this->alpha->id, fn () => app(RecordService::class)->create('owners', ['name' => 'Alpha Second']));
        $this->alphaFile = $this->actingAs($this->alpha)->post('/api/patients/P001/attachments',
            ['file' => $this->pdf('Alpha lab.pdf'), 'kind' => 'lab'], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $this->actingAs($this->beta)->post('/api/patients/P001/attachments',
            ['file' => $this->pdf('Beta lab.pdf'), 'kind' => 'lab'], ['Accept' => 'application/json'])->assertCreated();
    }

    protected function tearDown(): void
    {
        $this->tearDownUploads();
        parent::tearDown();
    }

    /** A whole clinic, saved as the app saves it (reminders make notifications, uses move stock): every code ends in 001. */
    private function clinic(User $user, string $name): void
    {
        Tenant::act($user->id, function () use ($name) {
            $records = app(RecordService::class);
            $today = now()->format('Y-m-d');
            $records->create('owners', ['name' => "$name Owner", 'phone' => '6900000001', 'vat_number' => '094019245']);
            $records->create('patients', ['owner_id' => 'O001', 'name' => "$name Pet", 'species_id' => 'S001', 'microchip' => '941000000000001']);
            $records->create('veterinarians', ['name' => "$name Vet", 'status' => 'active', 'license_number' => 'L-1']);
            // Each clinic is seeded with a «Room 1» of its own: a name of its own
            // is what makes the leak tests below say anything about rooms.
            $records->update('rooms', 'W001', ['name' => "$name Room"]);
            $records->create('appointments', ['patient_id' => 'P001', 'veterinarian_id' => 'V001', 'status' => 'scheduled',
                'start_time' => now()->addDay()->format('Y-m-d').' 10:00', 'reason' => "$name check-up"]);
            $records->create('clinical_history', ['patient_id' => 'P001', 'appointment_id' => 'A001', 'visit_date' => $today,
                'weight_kg' => '12.5', 'diagnosis' => "$name diagnosis"]);
            $records->create('reminders', ['patient_id' => 'P001', 'title' => "$name vaccine", 'start_date' => $today]);
            $records->create('medications', ['patient_id' => 'P001', 'record_id' => 'H001', 'drug' => "$name drug", 'start_date' => $today]);
            $records->create('products', ['name' => "$name Ketamine", 'category' => 'controlled', 'unit' => 'ml', 'stock' => 0, 'min_stock' => 20]); // 8 left: low
            $records->create('stock_batches', ['product_id' => 'M001', 'lot_number' => "$name-LOT", 'received_date' => $today,
                'expiry_date' => now()->addDays(10)->format('Y-m-d'), 'received_quantity' => 10]);
            $records->create('stock_usage', ['record_id' => 'H001', 'product_id' => 'M001', 'batch_id' => 'L001', 'quantity' => 2]);
        });
    }

    private function asBeta(): static
    {
        return $this->actingAs($this->beta);
    }

    public function test_every_list_record_and_dropdown_is_the_users_own(): void
    {
        foreach (array_keys(Registry::TABLES) as $table) {
            $list = $this->asBeta()->getJson("/api/records/$table?limit=100")->assertOk();
            $this->assertStringNotContainsString('Alpha', $list->getContent(), "list of $table");
            $this->assertSame(Tenant::act($this->beta->id, fn () => DB::table($table)->where('user_id', $this->beta->id)->count()), $list->json('total'), $table);
            $this->assertStringNotContainsString('Alpha', $this->asBeta()->getJson("/api/records/$table/options")->assertOk()->getContent(), "options of $table");
        }
        // The same code, each user's own record.
        $this->asBeta()->getJson('/api/records/patients/P001')->assertOk()->assertJsonPath('data.name', 'Beta Pet')
            ->assertJsonPath('labels.owner_id.O001', 'Beta Owner')->assertJsonMissingPath('data.user_id');
        $this->actingAs($this->alpha)->getJson('/api/records/patients/P001')->assertOk()->assertJsonPath('data.name', 'Alpha Pet');
        $this->asBeta()->getJson('/api/records/owners/O002')->assertNotFound();
        $this->asBeta()->getJson('/api/records/owners/next-id')->assertOk()->assertJsonPath('id', 'O002');
    }

    public function test_search_finds_nothing_of_the_others(): void
    {
        foreach (['owners', 'patients', 'clinical_history', 'appointments', 'medications'] as $table) {
            $this->asBeta()->getJson("/api/records/$table?q=Alpha")->assertOk()->assertJsonPath('total', 0); // also by owner or patient name
        }
        $this->asBeta()->getJson('/api/records/clinical_history?q=Beta+Owner')->assertOk()->assertJsonPath('total', 1);
    }

    public function test_dashboard_calendar_register_and_counts_are_the_users_own(): void
    {
        $dashboard = $this->asBeta()->getJson('/api/dashboard')->assertOk();
        $this->assertStringNotContainsString('Alpha', $dashboard->getContent());
        $dashboard->assertJsonPath('counts.owners', 1)->assertJsonPath('notifications.0.title', 'Beta vaccine')
            ->assertJsonPath('upcoming.0.patient', 'Beta Pet')->assertJsonPath('stock.low.0.name', 'Beta Ketamine')
            ->assertJsonPath('stock.expiring.0.lot_number', 'Beta-LOT');

        $calendar = $this->asBeta()->getJson('/api/calendar?week='.now()->addDay()->format('Y-m-d'))->assertOk();
        $this->assertStringNotContainsString('Alpha', $calendar->getContent());
        $calendar->assertJsonCount(1, 'appointments');

        $range = '?from='.now()->subDay()->format('Y-m-d').'&to='.now()->addDay()->format('Y-m-d');
        $register = $this->asBeta()->getJson("/api/stock/register$range")->assertOk();
        $this->assertStringNotContainsString('Alpha', $register->getContent());
        $register->assertJsonCount(2, 'entries'); // Beta's batch received and Beta's use
    }

    public function test_files_of_others_cant_be_seen_or_deleted(): void
    {
        $list = $this->asBeta()->getJson('/api/patients/P001/attachments')->assertOk();
        $this->assertSame(['Beta lab'], array_column($list->json('data'), 'title'));

        $this->asBeta()->get("/api/attachments/$this->alphaFile/file")->assertNotFound();
        $this->asBeta()->deleteJson("/api/attachments/$this->alphaFile")->assertNotFound();
        $this->actingAs($this->alpha)->get("/api/attachments/$this->alphaFile/file")->assertOk();
    }

    public function test_changes_and_deletes_touch_only_the_users_records(): void
    {
        $this->asBeta()->putJson('/api/records/patients/P001', ['owner_id' => 'O001', 'name' => 'Beta Renamed', 'species_id' => 'S001'])->assertOk();
        $this->asBeta()->deleteJson('/api/records/owners/O001')->assertOk(); // with Beta's pet and its records

        Tenant::act($this->alpha->id, function () {
            $this->assertSame('Alpha Pet', DB::table('patients')->where('user_id', $this->alpha->id)->value('name'));
            foreach (['owners' => 2, 'patients' => 1, 'appointments' => 1, 'clinical_history' => 1, 'notifications' => 1, 'stock_usage' => 1, 'attachments' => 1] as $table => $n) {
                $this->assertSame($n, DB::table($table)->where('user_id', $this->alpha->id)->count(), "Alpha's $table");
            }
        });
        $this->assertSame(0, DB::table('patients')->where('user_id', $this->beta->id)->count());
        // Stock moves only for the user's own material (Alpha's use took 2 from Alpha's lot).
        $this->assertSame(8, DB::table('stock_batches')->where('user_id', $this->alpha->id)->value('quantity'));
    }

    public function test_links_to_the_others_records_are_refused(): void
    {
        // O002 is a code only Alpha has.
        $this->asBeta()->postJson('/api/records/patients', ['owner_id' => 'O002', 'name' => 'Stray', 'species_id' => 'S001'])->assertUnprocessable();
        $this->assertSame(0, DB::table('patients')->where('name', 'Stray')->count());
    }

    public function test_unique_values_are_unique_per_user(): void
    {
        // Both clinics have the ΑΦΜ 094019245, the microchip 941000000000001 and the licence L-1; within one clinic, still unique.
        $this->asBeta()->postJson('/api/records/owners', ['name' => 'Beta Twin', 'vat_number' => '094019245'])->assertUnprocessable();
        $this->asBeta()->postJson('/api/records/species', ['name' => 'Σκύλος'])->assertUnprocessable();
    }

    public function test_export_holds_only_the_users_records(): void
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Tenant::act($this->beta->id, fn () => app(ExportService::class)->zip())['path']));
        $dir = sys_get_temp_dir().'/vetpal-tenant-export-'.uniqid();
        $zip->extractTo($dir);
        $text = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $text .= json_encode(IOFactory::load("$dir/".$zip->getNameIndex($i))->getActiveSheet()->toArray(), JSON_UNESCAPED_UNICODE);
        }
        $zip->close();
        $this->assertStringContainsString('Beta Owner', $text);
        $this->assertStringNotContainsString('Alpha', $text);
    }

    public function test_an_upload_to_import_is_the_uploaders_only(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($path, "Name;Phone\nGamma;6900000009\n");
        $token = $this->actingAs($this->alpha)->post('/api/import/analyze', ['file' => new UploadedFile($path, 'clients.csv', null, null, true)],
            ['Accept' => 'application/json'])->assertOk()->json('token');

        $this->asBeta()->postJson('/api/import/run', ['token' => $token, 'table' => 'owners', 'mapping' => ['Name' => 'name']])->assertNotFound();
        $this->actingAs($this->alpha)->postJson('/api/import/run', ['token' => $token, 'table' => 'owners', 'mapping' => ['Name' => 'name']])
            ->assertOk()->assertJsonPath('stats.inserted', 1);
        $this->assertSame([$this->alpha->id], DB::table('owners')->where('name', 'Gamma')->pluck('user_id')->all());
    }

    public function test_merging_species_changes_only_the_users_list(): void
    {
        // Beta merges Cat (S002) into Dog (S001): Alpha's Cat and its breeds stay.
        $this->asBeta()->postJson('/api/merge/species/S002', ['into' => 'S001'])->assertOk();
        $this->assertSame(0, DB::table('species')->where('user_id', $this->beta->id)->where('species_id', 'S002')->count());
        $this->assertSame(1, DB::table('species')->where('user_id', $this->alpha->id)->where('species_id', 'S002')->count());
        $this->assertSame(46, DB::table('breeds')->where('user_id', $this->alpha->id)->count());
    }

    public function test_deleting_a_user_deletes_their_clinic_only(): void
    {
        $this->beta->delete();
        foreach (['owners', 'patients', 'species', 'breeds', 'notifications', 'attachments'] as $table) {
            $this->assertSame(0, DB::table($table)->where('user_id', $this->beta->id)->count(), $table);
            $this->assertGreaterThan(0, DB::table($table)->where('user_id', $this->alpha->id)->count(), $table);
        }
    }

    public function test_without_a_user_nothing_is_read(): void
    {
        $this->expectException(\LogicException::class);
        app(RecordService::class)->list('owners', ['q' => '', 'filters' => [], 'sort' => 'name', 'dir' => 'asc'], 0, 10);
    }
}
