<?php

namespace Tests\Feature\Services;

use App\Services\AttachmentService;
use App\Services\AttachmentSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesClinicRecords;
use Tests\Concerns\MakesUploads;
use Tests\TestCase;

/** Real files and real rows: uploaded locally, synced to the bucket, then served from it. */
class AttachmentSyncServiceTest extends TestCase
{
    use CreatesClinicRecords, MakesUploads, RefreshDatabase;

    protected function tearDown(): void
    {
        $this->tearDownUploads();
        parent::tearDown();
    }

    public function test_the_files_of_every_clinic_move_over_and_are_then_served_from_the_bucket(): void
    {
        Storage::fake('local');
        Storage::fake('s3');
        $this->seedClinic();
        $patient = $this->makePatient();
        $service = app(AttachmentService::class);
        $lab = $service->upload($patient->patient_id, $this->pdf(), 'lab', 'Αιματολογική');
        $service->setPhoto($patient->patient_id, $this->png(40, 30));

        $results = iterator_to_array(app(AttachmentSyncService::class)->copy('local', 's3', verify: true));
        $this->assertCount(2, $results);
        $this->assertSame(['copied', 'copied'], array_column($results, 'result'));
        foreach ($results as $r) {
            $this->assertSame(Storage::disk('local')->get($r['path']), Storage::disk('s3')->get($r['path']));
        }

        // Nothing to copy a second time, and the rows never changed: the same
        // paths work on either disk, so the switch is one line of config.
        $this->assertSame(['already there', 'already there'],
            array_column(iterator_to_array(app(AttachmentSyncService::class)->copy('local', 's3')), 'result'));

        config(['filesystems.attachments' => 's3']);
        Storage::disk('local')->deleteDirectory('attachments');
        $file = $this->api()->get("/api/attachments/{$lab['id']}/file");
        $file->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame(Storage::disk('s3')->get($service->file((int) $lab['id'])['path']), $file->streamedContent());
        $this->api()->get("/api/patients/$patient->patient_id/photo")->assertOk()->assertHeader('content-type', 'image/jpeg');
    }

    public function test_a_clinic_s_own_pages_keep_working_while_the_files_are_only_on_s3(): void
    {
        Storage::fake('local');
        Storage::fake('s3');
        config(['filesystems.attachments' => 's3']);
        $this->seedClinic();
        $patient = $this->makePatient();
        $uploaded = $this->api()->post("/api/patients/$patient->patient_id/attachments",
            ['file' => $this->pdf('Ακτινογραφία.pdf'), 'kind' => 'lab'])->assertCreated()->json('data');

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertCount(1, Storage::disk('s3')->allFiles());
        $this->api()->getJson("/api/patients/$patient->patient_id/attachments")->assertOk()
            ->assertJsonPath('data.0.id', $uploaded['id']);

        $this->api()->delete("/api/attachments/{$uploaded['id']}")->assertOk();
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }
}
