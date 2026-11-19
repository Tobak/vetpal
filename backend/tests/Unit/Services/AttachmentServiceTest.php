<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Repositories\AttachmentRepository;
use App\Services\AttachmentService;
use App\Services\PortalPushService;
use App\Services\StorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\MakesDicom;
use Tests\Concerns\MakesUploads;
use Tests\TestCase;

/** AttachmentService with a mocked repository and a fake disk: no database. */
class AttachmentServiceTest extends TestCase
{
    use MakesDicom, MakesUploads;

    private MockInterface&AttachmentRepository $repo;

    /** Room for everything unless a test says otherwise. */
    private MockInterface&StorageService $storage;

    private AttachmentService $service;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Storage::fake('local');
        $this->repo = Mockery::mock(AttachmentRepository::class);
        $this->repo->shouldReceive('patientExists')->andReturnUsing(fn ($id) => $id === 'P001')->byDefault();
        // Whether a DICOM image starts its study, which is what the activity log asks [342].
        $this->repo->shouldReceive('study')->andReturn([])->byDefault();
        $this->storage = Mockery::mock(StorageService::class);
        $this->storage->shouldReceive('checkRoomFor')->byDefault();
        // Push is off in every test unless one switches it on (Tests\Concerns\RecordsPushes),
        // so the real service here reaches the recording transport and sends nothing.
        $this->service = new AttachmentService($this->repo, $this->storage, app(PortalPushService::class));
    }

    protected function tearDown(): void
    {
        $this->tearDownUploads();
        parent::tearDown();
    }

    /** The upload's errors, or [] if it was accepted. */
    private function errorsOf(callable $upload): array
    {
        try {
            $upload();

            return [];
        } catch (RecordException $e) {
            return $e->errors;
        }
    }

    public function test_upload_stores_the_file_under_a_random_name_with_its_checksum(): void
    {
        $file = $this->pdf('Αιματολογική 20-10.pdf');
        $bytes = file_get_contents($file->getRealPath());
        $row = null;
        $this->repo->shouldReceive('visitBelongsTo')->with('H001', 'P001')->andReturn(true);
        $this->repo->shouldReceive('insert')->once()->andReturnUsing(function (array $r) use (&$row) {
            $row = $r;

            return 7;
        });
        $this->repo->shouldReceive('findPublic')->with(7)->andReturn((object) ['id' => 7, 'title' => 'Αιματολογική 20-10']);

        $this->assertSame(['id' => 7, 'title' => 'Αιματολογική 20-10'], $this->service->upload('P001', $file, 'lab', '', '2026-10-20', 'H001', 3));
        $this->assertMatchesRegularExpression('#^attachments/[0-9a-f-]{36}\.pdf$#', $row['path']);
        $this->assertSame($bytes, Storage::disk('local')->get($row['path']));
        $this->assertSame(['P001', 'H001', 'lab', 'Αιματολογική 20-10', '2026-10-20', 'Αιματολογική 20-10.pdf', 'application/pdf', strlen($bytes), hash('sha256', $bytes), 3],
            [$row['patient_id'], $row['record_id'], $row['kind'], $row['title'], $row['document_date'], $row['original_name'], $row['mime'], $row['size'], $row['sha256'], $row['uploaded_by']]);
    }

    public function test_files_are_stored_and_served_from_the_disk_the_config_names(): void
    {
        // On the server that disk is the S3 bucket; the paths are the same on both.
        Storage::fake('s3');
        config(['filesystems.attachments' => 's3']);
        $row = null;
        $this->repo->shouldReceive('insert')->once()->andReturnUsing(function (array $r) use (&$row) {
            $row = $r;

            return 8;
        });
        $this->repo->shouldReceive('findPublic')->with(8)->andReturn((object) ['id' => 8]);
        $this->service->upload('P001', $this->pdf(), 'lab');

        $this->assertTrue(Storage::disk('s3')->exists($row['path']));
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->repo->shouldReceive('find')->with(8)->andReturn((object) ['id' => 8, 'path' => $row['path'],
            'mime' => 'application/pdf', 'original_name' => 'lab.pdf', 'size' => $row['size']]);
        $file = $this->service->file(8);
        $this->assertSame([$row['path'], $row['size']], [$file['path'], $file['size']]);
        $this->assertSame(Storage::disk('s3')->get($row['path']), $file['disk']->get($file['path']));

        $this->repo->shouldReceive('delete')->once()->with(8)->andReturn(1);
        $this->service->delete(8);
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_upload_checks_content_size_kind_title_date_and_visit(): void
    {
        $this->repo->shouldReceive('visitBelongsTo')->andReturn(false);
        $this->repo->shouldNotReceive('insert');

        $this->assertSame(['notes.pdf: only PDF, JPEG, PNG, WebP or DICOM files can be attached'],
            $this->errorsOf(fn () => $this->service->upload('P001', $this->upload('notes.pdf', 'plain text, named .pdf'), 'lab')));
        $this->assertSame(['Choose a file to upload.'], $this->errorsOf(fn () => $this->service->upload('P001', null, 'lab')));
        $this->assertSame(['Choose a file to upload.'], $this->errorsOf(fn () => $this->service->upload('P001', [$this->pdf()], 'lab')));
        $this->assertSame(
            ['Type: invalid value', 'Title: too long (max 150 characters)', "Document date: invalid date '2026-02-30' (expected YYYY-MM-DD)", '«Visit» does not belong to the selected «patient»'],
            $this->errorsOf(fn () => $this->service->upload('P001', $this->pdf(), 'photo', str_repeat('x', 151), '2026-02-30', 'H999')));

        $big = $this->upload('scan.pdf', '%PDF-1.4');
        $tooBig = Mockery::mock(UploadedFile::class, [$big->getRealPath(), 'scan.pdf', null, null, true])->makePartial();
        $tooBig->shouldReceive('getSize')->andReturn(AttachmentService::MAX_BYTES + 1);
        $this->assertSame(['scan.pdf: the file is larger than 20 MB'], $this->errorsOf(fn () => $this->service->upload('P001', $tooBig, 'lab')));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_dicom_image_is_imaging_with_its_details_whatever_kind_and_name_it_came_with(): void
    {
        $row = null;
        $this->repo->shouldReceive('insert')->once()->andReturnUsing(function (array $r) use (&$row) {
            $row = $r;

            return 8;
        });
        $this->repo->shouldReceive('findPublic')->with(8)->andReturn((object) ['id' => 8]);

        $this->service->upload('P001', $this->upload('IM000003', $this->dicom(['modality' => 'US', 'body_part' => '', 'instance_number' => '3'])), 'lab');
        $this->assertMatchesRegularExpression('#^attachments/[0-9a-f-]{36}\.dcm$#', $row['path']);
        $this->assertSame(['imaging', 'application/dicom', 'Ultrasound · Θώρακας', '2026-10-20', '1.2.826.0.1.3680043.2.1125.1', '1.2.826.0.1.3680043.2.1125.1.1', 3, 'US', null],
            [$row['kind'], $row['mime'], $row['title'], $row['document_date'], $row['study_uid'], $row['series_uid'], $row['instance_number'], $row['modality'], $row['body_part']]);
    }

    public function test_dicom_may_be_bigger_than_other_files_and_its_index_file_is_refused(): void
    {
        $this->repo->shouldNotReceive('insert');
        $dicomdir = $this->upload('DICOMDIR', $this->dicom(['sop_class' => '1.2.840.10008.1.3.10']));
        $this->assertSame(["DICOMDIR: this is the disc's index (DICOMDIR), not an image: choose the image files"],
            $this->errorsOf(fn () => $this->service->upload('P001', $dicomdir, 'imaging')));

        $big = $this->upload('CT.dcm', $this->dicom());
        $tooBig = Mockery::mock(UploadedFile::class, [$big->getRealPath(), 'CT.dcm', null, null, true])->makePartial();
        $tooBig->shouldReceive('getSize')->andReturn(AttachmentService::DICOM_MAX_BYTES + 1);
        $limit = intdiv(min(AttachmentService::DICOM_MAX_BYTES, AttachmentService::uploadLimit()), 1048576);
        $this->assertSame(["CT.dcm: the file is larger than $limit MB"], $this->errorsOf(fn () => $this->service->upload('P001', $tooBig, 'imaging')));
    }

    public function test_delete_study_removes_every_image_of_it(): void
    {
        Storage::disk('local')->put('attachments/a.dcm', 'a');
        Storage::disk('local')->put('attachments/b.dcm', 'b');
        $this->repo->shouldReceive('study')->with('P001', '1.2.3')->andReturn([(object) ['id' => 1, 'path' => 'attachments/a.dcm'], (object) ['id' => 2, 'path' => 'attachments/b.dcm']]);
        $this->repo->shouldReceive('study')->with('P001', '9.9')->andReturn([]);
        $this->repo->shouldReceive('delete')->twice();

        $this->assertSame(2, $this->service->deleteStudy('P001', '1.2.3'));
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->expectExceptionObject(RecordException::notFound());
        $this->service->deleteStudy('P001', '9.9');
    }

    public function test_unknown_patients_are_404(): void
    {
        $this->expectExceptionObject(RecordException::notFound());
        $this->service->upload('P404', $this->pdf(), 'lab');
    }

    public function test_photo_is_shrunk_to_a_jpeg_and_replaces_the_previous_one(): void
    {
        Storage::disk('local')->put('attachments/old.jpg', 'old');
        $this->repo->shouldReceive('photo')->with('P001')->andReturn((object) ['id' => 4, 'path' => 'attachments/old.jpg']);
        $row = null;
        $this->repo->shouldReceive('insert')->once()->andReturnUsing(function (array $r) use (&$row) {
            $row = $r;

            return 9;
        });
        $this->repo->shouldReceive('findPublic')->with(9)->andReturn((object) ['id' => 9]);
        $this->repo->shouldReceive('delete')->once()->with(4)->andReturn(1);

        $this->service->setPhoto('P001', $this->png(1600, 1200), 2);
        [$w, $h, $type] = getimagesizefromstring(Storage::disk('local')->get($row['path']));
        $this->assertSame([800, 600, IMAGETYPE_JPEG, 'photo', 'image/jpeg', 'dog.png'], [$w, $h, $type, $row['kind'], $row['mime'], $row['original_name']]);
        $this->assertFalse(Storage::disk('local')->exists('attachments/old.jpg'));
    }

    public function test_photo_must_be_an_image_and_small_images_keep_their_size(): void
    {
        $this->repo->shouldReceive('photo')->andReturn(null);
        $this->assertSame(['lab.pdf: only JPEG, PNG or WebP images can be a photo'], $this->errorsOf(fn () => $this->service->setPhoto('P001', $this->pdf())));
        $this->assertSame(['broken.png: not a readable image'],
            $this->errorsOf(fn () => $this->service->setPhoto('P001', $this->upload('broken.png', substr(file_get_contents($this->png()->getRealPath()), 0, 60))))); // cut short

        $row = null;
        $this->repo->shouldReceive('insert')->andReturnUsing(function (array $r) use (&$row) {
            $row = $r;

            return 1;
        });
        $this->repo->shouldReceive('findPublic')->andReturn((object) ['id' => 1]);
        $this->service->setPhoto('P001', $this->png(300, 500));
        $this->assertSame([300, 500], array_slice(getimagesizefromstring(Storage::disk('local')->get($row['path'])), 0, 2));
    }

    public function test_files_are_found_only_while_they_exist(): void
    {
        Storage::disk('local')->put('attachments/a.pdf', '%PDF');
        $this->repo->shouldReceive('find')->with(1)->andReturn((object) ['id' => 1, 'path' => 'attachments/a.pdf', 'mime' => 'application/pdf', 'original_name' => 'a.pdf']);
        $this->repo->shouldReceive('find')->with(2)->andReturn((object) ['id' => 2, 'path' => 'attachments/gone.pdf', 'mime' => 'application/pdf', 'original_name' => 'b.pdf']);
        $this->repo->shouldReceive('find')->with(3)->andReturn(null);

        $file = $this->service->file(1);
        $this->assertSame(['application/pdf', 'a.pdf'], [$file['mime'], $file['name']]);
        // The path is a key on the disk that is handed back with it, not a local file.
        $this->assertSame('attachments/a.pdf', $file['path']);
        $this->assertSame('%PDF', $file['disk']->get($file['path']));
        foreach ([2, 3] as $id) {
            try {
                $this->service->file($id);
                $this->fail("$id should be 404");
            } catch (RecordException $e) {
                $this->assertSame(404, $e->status);
            }
        }
    }

    public function test_delete_removes_the_row_and_the_file(): void
    {
        Storage::disk('local')->put('attachments/a.pdf', '%PDF');
        $this->repo->shouldReceive('find')->with(1)->andReturn((object) ['id' => 1, 'path' => 'attachments/a.pdf']);
        $this->repo->shouldReceive('delete')->once()->with(1)->andReturn(1);
        $this->service->delete(1);
        $this->assertFalse(Storage::disk('local')->exists('attachments/a.pdf'));

        $this->repo->shouldReceive('photo')->with('P001')->andReturn(null);
        $this->expectExceptionObject(RecordException::notFound());
        $this->service->removePhoto('P001');
    }
}
