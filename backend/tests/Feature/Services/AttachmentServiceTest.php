<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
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

    /* ------------------------------- sharing a file with the animal's owner */

    public function test_sharing_a_file_and_stopping_again(): void
    {
        Storage::fake('local');
        $this->seedClinic();
        app()->setLocale('en');
        $patient = $this->makePatient();
        $service = app(AttachmentService::class);
        $lab = $service->upload($patient->patient_id, $this->pdf(), 'lab', 'Αιματολογική');

        $this->assertNull($lab['shared_at'], 'a file is nobody\'s but the clinic\'s until it says otherwise');

        $this->assertSame(1, $service->share($patient->patient_id, [$lab['id']], true, (int) $this->user->id));
        $row = DB::table('attachments')->where('id', $lab['id'])->first();
        $this->assertNotNull($row->shared_at);
        $this->assertSame((int) $this->user->id, (int) $row->shared_by);

        $this->assertSame(1, $service->share($patient->patient_id, [$lab['id']], false, (int) $this->user->id));
        $row = DB::table('attachments')->where('id', $lab['id'])->first();
        $this->assertNull($row->shared_at);
        $this->assertNull($row->shared_by);
    }

    /** A DICOM study is many rows and one line of the list: it is shared in one go. */
    public function test_a_whole_study_is_shared_at_once(): void
    {
        Storage::fake('local');
        $this->seedClinic();
        app()->setLocale('en');
        $patient = $this->makePatient();
        $service = app(AttachmentService::class);
        $ids = [$service->upload($patient->patient_id, $this->pdf('a.pdf'), 'imaging')['id'],
            $service->upload($patient->patient_id, $this->pdf('b.pdf'), 'imaging')['id']];

        $this->assertSame(2, $service->share($patient->patient_id, $ids, true, (int) $this->user->id));
    }

    public function test_a_file_of_another_patient_is_refused_and_nothing_is_shared(): void
    {
        Storage::fake('local');
        $this->seedClinic();
        app()->setLocale('en');
        $mine = $this->makePatient();
        $neighbour = $this->create('owners', ['name' => 'Γείτονας']);
        $theirs = $this->create('patients', ['owner_id' => $neighbour->owner_id, 'name' => 'Ρεξ',
            'species_id' => $this->speciesId('Dog')]);
        $service = app(AttachmentService::class);
        $ours = $service->upload($mine->patient_id, $this->pdf('a.pdf'), 'lab')['id'];
        $hers = $service->upload($theirs->patient_id, $this->pdf('b.pdf'), 'lab')['id'];

        try {
            $service->share($mine->patient_id, [$ours, $hers], true, (int) $this->user->id);
            $this->fail('another patient\'s file was shared with this owner');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
        $this->assertSame(0, DB::table('attachments')->whereNotNull('shared_at')->count());
    }

    public function test_the_animals_photo_is_not_shared_as_a_file(): void
    {
        Storage::fake('local');
        $this->seedClinic();
        app()->setLocale('en');
        $patient = $this->makePatient();
        $service = app(AttachmentService::class);
        $photo = $service->setPhoto($patient->patient_id, $this->png(200, 200))['id'];

        $this->expectException(RecordException::class);
        $service->share($patient->patient_id, [$photo], true, (int) $this->user->id);
    }

    public function test_nothing_chosen_is_refused(): void
    {
        Storage::fake('local');
        $this->seedClinic();
        app()->setLocale('en');
        $patient = $this->makePatient();

        $this->expectException(RecordException::class);
        $this->expectExceptionMessage('No file was chosen.');
        app(AttachmentService::class)->share($patient->patient_id, [], true, (int) $this->user->id);
    }

    public function test_an_unknown_patient_is_a_404(): void
    {
        Storage::fake('local');
        $this->seedClinic();
        app()->setLocale('en');

        $this->expectException(RecordException::class);
        app(AttachmentService::class)->share('P999', [1], true, (int) $this->user->id);
    }
}
