<?php

namespace Tests\Feature\Services;

use App\Services\AttachmentService;
use App\Services\RecordService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesClinicRecords;
use Tests\Concerns\MakesUploads;
use Tests\TestCase;

class AttachmentServiceTest extends TestCase
{
    use CreatesClinicRecords, MakesUploads, RefreshDatabase;

    protected function tearDown(): void
    {
        $this->tearDownUploads();
        parent::tearDown();
    }

    public function test_files_belong_to_the_patient_and_optionally_a_visit(): void
    {
        Storage::fake('local');
        $this->seedClinic();
        $patient = $this->makePatient();
        $visit = $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => '2026-10-20']);
        $service = app(AttachmentService::class);

        $lab = $service->upload($patient->patient_id, $this->pdf(), 'lab', 'Αιματολογική', '2026-10-20', $visit->record_id);
        $letter = $service->upload($patient->patient_id, $this->png(10, 10, 'letter.png'), 'letter', '', '2026-10-21');
        $service->setPhoto($patient->patient_id, $this->png());

        $all = $service->list($patient->patient_id);
        $this->assertSame([$letter['id'], $lab['id']], array_column($all, 'id')); // newest document first, no photo
        $this->assertSame('2026-10-20', $all[1]['visit_date']);
        $this->assertArrayNotHasKey('path', $all[0]);
        $this->assertSame([$lab['id']], array_column($service->list($patient->patient_id, $visit->record_id), 'id'));
        $this->assertNotNull($service->photoId($patient->patient_id));
        $this->assertCount(3, Storage::disk('local')->allFiles('attachments'));

        // Deleting the visit keeps its file on the patient; deleting the patient deletes its files, stored ones too.
        app(RecordService::class)->delete('clinical_history', $visit->record_id);
        $this->assertNull(DB::table('attachments')->where('id', $lab['id'])->value('record_id'));
        app(RecordService::class)->delete('patients', $patient->patient_id);
        $this->assertSame(0, DB::table('attachments')->count());
        $this->assertSame([], Storage::disk('local')->allFiles('attachments'));
    }
}
