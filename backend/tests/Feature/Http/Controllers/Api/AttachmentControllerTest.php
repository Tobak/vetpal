<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Services\AttachmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesClinicRecords;
use Tests\Concerns\MakesDicom;
use Tests\Concerns\MakesUploads;
use Tests\TestCase;

/** /api/patients/{id}/attachments, /api/attachments/{id}, /api/patients/{id}/photo over HTTP. */
class AttachmentControllerTest extends TestCase
{
    use CreatesClinicRecords, MakesDicom, MakesUploads, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seedClinic();
        app()->setLocale('en');
    }

    protected function tearDown(): void
    {
        $this->tearDownUploads();
        parent::tearDown();
    }

    /**
     * ?only=photo — what the photo block on a patient's card asks for: the
     * photo, where it came from and the upload limits, and **not** the files.
     * It used to read the whole list to find one id, which on an animal with
     * a few X-rays behind it was a hundred kilobytes for a thumbnail.
     */
    public function test_only_photo_leaves_the_files_out(): void
    {
        $patient = $this->makePatient();
        $this->api()->post("/api/patients/$patient->patient_id/attachments",
            ['file' => $this->pdf('Ούρα.pdf'), 'kind' => 'lab'], ['Accept' => 'application/json'])->assertCreated();

        $this->api()->getJson("/api/patients/$patient->patient_id/attachments")->assertOk()->assertJsonCount(1, 'data');

        $this->api()->getJson("/api/patients/$patient->patient_id/attachments?only=photo")->assertOk()
            ->assertJsonPath('data', [])
            // Everything the photo block itself reads is still there.
            ->assertJsonPath('photo', null)
            ->assertJsonStructure(['photo', 'photo_source', 'kinds', 'max_mb', 'dicom_max_mb']);
    }

    public function test_upload_list_view_and_delete_a_file(): void
    {
        $patient = $this->makePatient();
        $id = $this->api()->post("/api/patients/$patient->patient_id/attachments",
            ['file' => $this->pdf('Ούρα 20-10.pdf'), 'kind' => 'lab', 'document_date' => '2026-10-20'], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('message', 'File «Ούρα 20-10.pdf» attached.')
            ->assertJsonPath('data.title', 'Ούρα 20-10')->assertJsonMissingPath('data.path')->json('data.id');

        $this->api()->getJson("/api/patients/$patient->patient_id/attachments")->assertOk()
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('photo', null)->assertJsonPath('max_mb', 20)
            ->assertJsonPath('kinds.lab', 'Lab result');

        $this->api()->get("/api/attachments/$id/file")->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'immutable, max-age=31536000, private') // a file's ID never changes content
            ->assertHeader('Content-Disposition', "inline; filename=\"Oura 20-10.pdf\"; filename*=utf-8''%CE%9F%CF%8D%CF%81%CE%B1%2020-10.pdf");

        $this->api()->get("/api/attachments/$id/file?download=1")->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', "attachment; filename=\"Oura 20-10.pdf\"; filename*=utf-8''%CE%9F%CF%8D%CF%81%CE%B1%2020-10.pdf");

        $this->api()->deleteJson("/api/attachments/$id")->assertOk()->assertJsonPath('message', 'File deleted.');
        $this->api()->get("/api/attachments/$id/file")->assertNotFound();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_photo_set_shown_replaced_and_removed(): void
    {
        $patient = $this->makePatient();
        $url = "/api/patients/$patient->patient_id/photo";
        $this->api()->get($url)->assertNotFound();
        $first = $this->api()->post($url, ['file' => $this->png()], ['Accept' => 'application/json'])->assertOk()->json('data.id');
        $this->api()->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Cache-Control', 'no-store, private'); // whichever photo is current
        $this->api()->get("$url?v=$first")->assertOk()->assertHeader('Cache-Control', 'immutable, max-age=31536000, private');
        $second = $this->api()->post($url, ['file' => $this->png(400, 400)], ['Accept' => 'application/json'])->assertOk()->json('data.id');
        $this->assertNotSame($first, $second);
        $this->api()->getJson("/api/patients/$patient->patient_id/attachments")->assertJsonPath('photo', $second)->assertJsonCount(0, 'data');
        $this->assertCount(1, Storage::disk('local')->allFiles('attachments'));

        $this->api()->deleteJson($url)->assertOk()->assertJsonPath('message', 'Photo removed.');
        $this->api()->deleteJson($url)->assertNotFound();
    }

    public function test_bad_uploads_are_refused_with_reasons(): void
    {
        $patient = $this->makePatient();
        $this->api()->post("/api/patients/$patient->patient_id/attachments", ['kind' => 'lab'], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.0', 'Choose a file to upload.');
        $this->api()->post("/api/patients/$patient->patient_id/attachments", ['file' => $this->upload('x.exe', 'MZ...'), 'kind' => 'lab'], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.0', 'x.exe: only PDF, JPEG, PNG, WebP or DICOM files can be attached');
        $this->api()->post('/api/patients/P404/attachments', ['file' => $this->pdf(), 'kind' => 'lab'], ['Accept' => 'application/json'])->assertNotFound();
        $this->api()->post("/api/patients/$patient->patient_id/attachments", ['file' => $this->pdf(), 'kind' => 'lab'],
            ['Accept' => 'application/json', 'X-Locale' => 'es'])->assertCreated()->assertJsonPath('message', 'Archivo «lab.pdf» adjuntado.');
    }

    public function test_dicom_images_are_grouped_by_study_titled_dated_and_deleted_together(): void
    {
        $patient = $this->makePatient();
        $url = "/api/patients/$patient->patient_id/attachments";
        foreach ([2, 1] as $n) { // an export folder's files: no extension, any order
            $this->api()->post($url, ['file' => $this->upload("IM00000$n", $this->dicom(['instance_number' => (string) $n])), 'kind' => 'lab'],
                ['Accept' => 'application/json'])->assertCreated()
                ->assertJsonPath('data.kind', 'imaging')->assertJsonPath('data.mime', 'application/dicom')
                ->assertJsonPath('data.title', 'X-ray · THORAX')->assertJsonPath('data.document_date', '2026-10-20')
                ->assertJsonPath('data.study_uid', '1.2.826.0.1.3680043.2.1125.1')->assertJsonPath('data.instance_number', $n);
        }
        $list = $this->api()->getJson($url)->assertOk()->assertJsonPath('dicom_max_mb', min(100, intdiv(AttachmentService::uploadLimit(), 1048576)));
        $id = $list->json('data.0.id');
        $this->api()->get("/api/attachments/$id/file")->assertOk()->assertHeader('Content-Type', 'application/dicom');

        $this->api()->post($url, ['file' => $this->upload('DICOMDIR', $this->dicom(['sop_class' => '1.2.840.10008.1.3.10']))], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.0', "DICOMDIR: this is the disc's index (DICOMDIR), not an image: choose the image files");

        $this->api()->deleteJson("/api/patients/$patient->patient_id/studies/1.2.826.0.1.3680043.2.1125.1")->assertOk()->assertJsonPath('message', '2 files deleted.');
        $this->api()->deleteJson("/api/patients/$patient->patient_id/studies/1.2.826.0.1.3680043.2.1125.1")->assertNotFound();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /**
     * A clinic that has filled its space can still read everything it has:
     * only new uploads are refused, and nothing of the refused file is kept.
     */
    public function test_uploads_stop_when_the_clinic_has_filled_its_space(): void
    {
        $patient = $this->makePatient();
        $this->user->storage_limit = 0; // no room at all
        $this->user->save();

        $response = $this->api()->post("/api/patients/$patient->patient_id/attachments",
            ['file' => $this->pdf('Ούρα.pdf'), 'kind' => 'lab'], ['Accept' => 'application/json'])->assertStatus(413);
        $this->assertStringContainsString('No room left for more files', (string) $response->json('message'));
        $this->assertSame(0, DB::table('attachments')->where('user_id', $this->user->id)->count());
        $this->assertSame([], Storage::disk('local')->files('attachments'));

        // Reading the clinic's files is never refused for lack of room.
        $this->api()->getJson("/api/patients/$patient->patient_id/attachments")->assertOk();

        // Given room, the same upload goes through.
        $this->user->storage_limit = null;
        $this->user->save();
        $this->api()->post("/api/patients/$patient->patient_id/attachments",
            ['file' => $this->pdf('Ούρα.pdf'), 'kind' => 'lab'], ['Accept' => 'application/json'])->assertCreated();
    }

    /**
     * A file belongs to the clinic that holds it and to nobody else: every one
     * of these routes finds its row through App\Support\Tenant, so another
     * clinic's id is not a row it can see — a 404 like any other unknown one,
     * which says nothing about whether the file exists.
     *
     * The owners' half of the same rule — a file reaches an owner only by the
     * tick that shares it, and only that animal's owner — is pinned in
     * PortalControllerTest.
     */
    public function test_another_clinic_reaches_none_of_this_clinics_files(): void
    {
        $patient = $this->makePatient();
        $id = $this->api()->postJson("/api/patients/$patient->patient_id/attachments",
            ['file' => $this->pdf(), 'kind' => 'lab'])->assertCreated()->json('data.id');
        $this->api()->post("/api/patients/$patient->patient_id/photo", ['file' => $this->png()], ['Accept' => 'application/json'])->assertOk();

        $other = $this->otherClinic();
        $this->apiAs($other)->get("/api/attachments/$id/file")->assertNotFound();
        $this->apiAs($other)->get("/api/attachments/$id/file?download=1")->assertNotFound();
        $this->apiAs($other)->getJson("/api/patients/$patient->patient_id/attachments")->assertNotFound();
        $this->apiAs($other)->get("/api/patients/$patient->patient_id/photo")->assertNotFound();
        $this->apiAs($other)->post("/api/patients/$patient->patient_id/attachments",
            ['file' => $this->pdf(), 'kind' => 'lab'], ['Accept' => 'application/json'])->assertNotFound();
        $this->apiAs($other)->postJson("/api/patients/$patient->patient_id/attachments/share",
            ['ids' => [$id], 'shared' => true])->assertNotFound();
        $this->apiAs($other)->deleteJson("/api/attachments/$id")->assertNotFound();
        $this->apiAs($other)->deleteJson("/api/patients/$patient->patient_id/studies/1.2.840.1")->assertNotFound();
        $this->apiAs($other)->deleteJson("/api/patients/$patient->patient_id/photo")->assertNotFound();

        // Nothing was deleted, and nothing was put in anybody's portal.
        $this->api()->get("/api/attachments/$id/file")->assertOk();
        $this->assertNull(DB::table('attachments')->where('id', $id)->value('shared_at'));
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    /** A colleague invited into the clinic reads its files: they work in it (App\Http\Middleware\UseTenant). */
    public function test_a_colleague_of_the_clinic_reads_its_files(): void
    {
        $patient = $this->makePatient();
        $id = $this->api()->postJson("/api/patients/$patient->patient_id/attachments",
            ['file' => $this->pdf(), 'kind' => 'lab'])->assertCreated()->json('data.id');

        $this->apiAs($this->subUser())->get("/api/attachments/$id/file")->assertOk();
    }

    /**
     * Sharing is asked for on one patient's card, so every id has to be that
     * patient's: another of the clinic's animals is another owner's business,
     * and one stray id refuses the lot rather than sharing the rest.
     */
    public function test_another_patients_file_cannot_be_shared_from_this_card(): void
    {
        $mine = $this->makePatient();
        $theirs = $this->makePatient(['name' => 'Ρεξ']);
        $ours = $this->api()->postJson("/api/patients/$mine->patient_id/attachments",
            ['file' => $this->pdf(), 'kind' => 'lab'])->assertCreated()->json('data.id');
        $other = $this->api()->postJson("/api/patients/$theirs->patient_id/attachments",
            ['file' => $this->pdf(), 'kind' => 'lab'])->assertCreated()->json('data.id');

        $this->api()->postJson("/api/patients/$mine->patient_id/attachments/share",
            ['ids' => [$ours, $other], 'shared' => true])->assertNotFound();
        $this->assertNull(DB::table('attachments')->where('id', $ours)->value('shared_at'));
        $this->assertNull(DB::table('attachments')->where('id', $other)->value('shared_at'));
    }

    public function test_everything_needs_a_login_even_without_asking_for_json(): void
    {
        $patient = $this->makePatient();
        $this->get('/api/attachments/1/file')->assertUnauthorized(); // a link opened in a new tab
        $this->get("/api/patients/$patient->patient_id/photo")->assertUnauthorized();
        $this->post("/api/patients/$patient->patient_id/attachments", ['file' => $this->pdf()])->assertUnauthorized();
    }
}
