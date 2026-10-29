<?php

namespace Tests\Unit\Services;

use App\Repositories\AttachmentRepository;
use App\Services\AttachmentSyncService;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/** AttachmentSyncService with a mocked repository and two fake disks: no database. */
class AttachmentSyncServiceTest extends TestCase
{
    private MockInterface&AttachmentRepository $repo;

    private AttachmentSyncService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('s3');
        $this->repo = Mockery::mock(AttachmentRepository::class);
        $this->service = new AttachmentSyncService($this->repo);
    }

    /** @param  array<int, array{0: string, 1: int, 2: ?string}>  $files  path, size, sha256 */
    private function rows(array $files): void
    {
        $this->repo->shouldReceive('everyFile')->andReturn(array_map(
            fn (array $f, int $i) => (object) ['id' => $i + 1, 'path' => $f[0], 'size' => $f[1], 'sha256' => $f[2]], $files, array_keys($files)));
    }

    /** @return array<string, string> result by path */
    private function results(string $from = 'local', string $to = 's3', bool $replace = false, bool $verify = false): array
    {
        $results = [];
        foreach ($this->service->copy($from, $to, $replace, $verify) as $r) {
            $results[$r['path']] = $r['result'];
        }

        return $results;
    }

    public function test_every_row_s_file_is_copied_to_the_same_path_on_the_other_disk(): void
    {
        Storage::disk('local')->put('attachments/a.pdf', '%PDF');
        Storage::disk('local')->put('attachments/b.jpg', 'jpeg bytes');
        $this->rows([['attachments/a.pdf', 4, hash('sha256', '%PDF')], ['attachments/b.jpg', 10, hash('sha256', 'jpeg bytes')]]);

        $this->assertSame(['attachments/a.pdf' => 'copied', 'attachments/b.jpg' => 'copied'], $this->results(verify: true));
        $this->assertSame('%PDF', Storage::disk('s3')->get('attachments/a.pdf'));
        $this->assertSame('jpeg bytes', Storage::disk('s3')->get('attachments/b.jpg'));
    }

    public function test_a_file_already_there_is_left_alone_unless_replace_is_asked_for(): void
    {
        Storage::disk('local')->put('attachments/a.pdf', '%PDF');
        Storage::disk('s3')->put('attachments/a.pdf', 'OLD!');
        $this->rows([['attachments/a.pdf', 4, hash('sha256', '%PDF')]]);

        // Same size as the row says, so a second run passes it over.
        $this->assertSame(['attachments/a.pdf' => 'already there'], $this->results());
        $this->assertSame('OLD!', Storage::disk('s3')->get('attachments/a.pdf'));

        $this->assertSame(['attachments/a.pdf' => 'copied'], $this->results(replace: true));
        $this->assertSame('%PDF', Storage::disk('s3')->get('attachments/a.pdf'));
    }

    public function test_a_file_of_the_wrong_size_on_the_target_is_written_again(): void
    {
        Storage::disk('local')->put('attachments/a.pdf', '%PDF');
        Storage::disk('s3')->put('attachments/a.pdf', 'half');  // same length, so give it another
        Storage::disk('local')->put('attachments/b.pdf', '%PDF-1.4');
        Storage::disk('s3')->put('attachments/b.pdf', 'cut short');
        $this->rows([['attachments/b.pdf', 8, null]]);

        $this->assertSame(['attachments/b.pdf' => 'copied'], $this->results());
        $this->assertSame('%PDF-1.4', Storage::disk('s3')->get('attachments/b.pdf'));
    }

    public function test_a_row_whose_file_is_not_on_the_source_is_reported_rather_than_passed_over(): void
    {
        $this->rows([['attachments/gone.pdf', 4, null]]);

        $this->assertSame(['attachments/gone.pdf' => 'missing on the source'], $this->results());
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_a_copy_that_does_not_match_the_checksum_is_reported_only_when_verifying(): void
    {
        Storage::disk('local')->put('attachments/a.pdf', '%PDF');
        $this->rows([['attachments/a.pdf', 4, hash('sha256', 'something else')]]);

        $this->assertSame(['attachments/a.pdf' => 'copied'], $this->results());
        $this->assertStringStartsWith('the copy does not match the checksum', $this->results(replace: true, verify: true)['attachments/a.pdf']);
    }

    public function test_a_row_whose_size_disagrees_with_the_file_is_reported(): void
    {
        Storage::disk('local')->put('attachments/a.pdf', '%PDF');
        $this->rows([['attachments/a.pdf', 99, null]]);

        $this->assertSame(['attachments/a.pdf' => 'wrong size on the target (4 of 99 bytes)'], $this->results());
    }

    public function test_files_come_back_from_s3_the_same_way(): void
    {
        Storage::disk('s3')->put('attachments/a.pdf', '%PDF');
        $this->rows([['attachments/a.pdf', 4, hash('sha256', '%PDF')]]);

        $this->assertSame(['attachments/a.pdf' => 'copied'], $this->results('s3', 'local', verify: true));
        $this->assertSame('%PDF', Storage::disk('local')->get('attachments/a.pdf'));
    }
}
