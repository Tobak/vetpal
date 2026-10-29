<?php

namespace Tests\Feature\Console\Commands;

use App\Services\AttachmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesClinicRecords;
use Tests\Concerns\MakesUploads;
use Tests\TestCase;

/** php artisan vetpal:sync-attachments on the test database, against two fake disks. */
class SyncAttachmentsTest extends TestCase
{
    use CreatesClinicRecords, MakesUploads, RefreshDatabase;

    protected function tearDown(): void
    {
        $this->tearDownUploads();
        parent::tearDown();
    }

    public function test_the_files_on_disk_are_copied_to_the_bucket_and_a_second_run_copies_nothing(): void
    {
        Storage::fake('local');
        Storage::fake('s3');
        $this->seedClinic();
        $patient = $this->makePatient();
        app(AttachmentService::class)->upload($patient->patient_id, $this->pdf(), 'lab');

        // The summary first: an expectation takes the first line it fits.
        $this->artisan('vetpal:sync-attachments --verify')
            ->expectsOutputToContain('1 copied (1 KB), 0 already there, 0 could not be copied.')
            ->expectsOutputToContain("Copying patients' files from local to s3.")
            ->expectsOutputToContain('attachments/')
            ->assertSuccessful();
        $this->assertCount(1, Storage::disk('s3')->allFiles());

        $this->artisan('vetpal:sync-attachments')
            ->expectsOutputToContain('0 copied (0 KB), 1 already there, 0 could not be copied.')
            ->assertSuccessful();
    }

    public function test_a_row_whose_file_was_lost_is_named_and_the_run_fails(): void
    {
        Storage::fake('local');
        Storage::fake('s3');
        $this->seedClinic();
        $patient = $this->makePatient();
        app(AttachmentService::class)->upload($patient->patient_id, $this->pdf(), 'lab');
        Storage::disk('local')->deleteDirectory('attachments');

        $this->artisan('vetpal:sync-attachments')
            ->expectsOutputToContain('0 copied (0 KB), 0 already there, 1 could not be copied.')
            ->expectsOutputToContain('missing on the source')
            ->assertFailed();
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }
}
