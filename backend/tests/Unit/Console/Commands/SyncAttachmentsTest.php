<?php

namespace Tests\Unit\Console\Commands;

use App\Services\AttachmentSyncService;
use Tests\TestCase;

/** The command checks the two disks, runs the service and counts what it printed. */
class SyncAttachmentsTest extends TestCase
{
    public function test_prints_a_line_per_file_and_counts_them(): void
    {
        $this->mock(AttachmentSyncService::class)->shouldReceive('copy')->once()->with('local', 's3', false, false)->andReturn((function () {
            yield ['path' => 'attachments/a.pdf', 'size' => 2 * 1024 * 1024, 'result' => 'copied'];
            yield ['path' => 'attachments/b.jpg', 'size' => 4096, 'result' => 'already there'];
            yield ['path' => 'attachments/c.dcm', 'size' => 0, 'result' => 'missing on the source'];
        })());

        // One line answers one expectation, and each takes the first it fits, so
        // the summary — which repeats words of the lines above it — comes first.
        $this->artisan('vetpal:sync-attachments')
            ->expectsOutputToContain('1 copied (2 MB), 1 already there, 1 could not be copied.')
            ->expectsOutputToContain("Copying patients' files from local to s3.")
            ->expectsOutputToContain('attachments/a.pdf')
            ->expectsOutputToContain('missing on the source')
            ->assertFailed();  // a file that could not be copied is not a success
    }

    public function test_the_options_are_passed_on_and_a_clean_run_succeeds(): void
    {
        $this->mock(AttachmentSyncService::class)->shouldReceive('copy')->once()->with('s3', 'local', true, true)->andReturn((function () {
            yield ['path' => 'attachments/a.pdf', 'size' => 100, 'result' => 'copied'];
        })());

        $this->artisan('vetpal:sync-attachments --from=s3 --to=local --replace --verify')
            ->expectsOutputToContain('1 copied (1 KB), 0 already there, 0 could not be copied.')
            ->assertSuccessful();
    }

    public function test_the_same_disk_twice_or_a_disk_that_is_not_configured_copies_nothing(): void
    {
        $this->mock(AttachmentSyncService::class)->shouldNotReceive('copy');

        $this->artisan('vetpal:sync-attachments --from=s3 --to=s3')
            ->expectsOutputToContain('--from and --to are the same disk.')->assertFailed();
        $this->artisan('vetpal:sync-attachments --from=dropbox')
            ->expectsOutputToContain('--from=dropbox: there is no such disk in config/filesystems.php.')->assertFailed();
        $this->artisan('vetpal:sync-attachments --to=dropbox')
            ->expectsOutputToContain('--to=dropbox: there is no such disk in config/filesystems.php.')->assertFailed();
    }
}
