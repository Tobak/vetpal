<?php

namespace App\Services;

use App\Repositories\AttachmentRepository;
use Generator;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Copying patients' files from one disk to another — storage/app/private to
 * an S3 bucket, or back. Every file keeps the path the attachments row
 * already holds (attachments/<uuid>.<ext>), so the two disks hold the same
 * paths and config('filesystems.attachments') can point at either without a
 * single row changing.
 *
 * The rows are what is synced, not the folder: a file no row names is of no
 * use to anyone, and a row's file that is missing on the source is reported
 * rather than passed over in silence.
 */
class AttachmentSyncService
{
    public function __construct(private AttachmentRepository $attachments) {}

    /**
     * Copy every attachment's file from $from to $to, as a result per file so
     * a long run can be watched. A file already there with the same size is
     * left alone unless $replace; $verify reads back what was written and
     * checks it against the row's checksum (another download's worth of
     * traffic, which is why it is asked for rather than assumed).
     *
     * @return Generator<int, array{path: string, size: int, result: string}>
     */
    public function copy(string $from, string $to, bool $replace = false, bool $verify = false): Generator
    {
        $source = $this->disk($from);
        $target = $this->disk($to);

        foreach ($this->attachments->everyFile() as $row) {
            yield ['path' => $row->path, 'size' => (int) $row->size,
                'result' => $this->one($source, $target, $row, $replace, $verify)];
        }
    }

    /**
     * One file's copy, as the word the caller prints. Nothing throws out of
     * here: one unreadable file (or one refused key) must not stop the rest.
     *
     * @param  object{id: int, path: string, size: int, sha256: ?string}  $row
     */
    private function one(FilesystemAdapter $source, FilesystemAdapter $target, object $row, bool $replace, bool $verify): string
    {
        try {
            if (! $source->exists($row->path)) {
                return 'missing on the source';
            }
            if (! $replace && $target->exists($row->path) && $target->size($row->path) === (int) $row->size) {
                return 'already there';
            }
            $stream = $source->readStream($row->path);
            if (! is_resource($stream)) {
                return 'could not be read';
            }
            // A stream, not get(): a DICOM study runs to 100 MB a file.
            $target->writeStream($row->path, $stream);
            $this->close($stream);
            if (($written = $target->size($row->path)) !== (int) $row->size) {
                return "wrong size on the target ($written of $row->size bytes)";
            }
            if ($verify && $row->sha256 !== null && ($hash = $this->hash($target, $row->path)) !== $row->sha256) {
                return 'the copy does not match the checksum ('.substr((string) $hash, 0, 12).')';
            }

            return 'copied';
        } catch (Throwable $e) {
            return 'failed: '.$e->getMessage();
        }
    }

    /** What is on the disk now, hashed as it is read rather than held in memory. */
    private function hash(FilesystemAdapter $disk, string $path): ?string
    {
        $stream = $disk->readStream($path);
        if (! is_resource($stream)) {
            return null;
        }
        $context = hash_init('sha256');
        hash_update_stream($context, $stream);
        $this->close($stream);

        return hash_final($context);
    }

    /**
     * Close a stream that is still open. Writing to S3 hands it to the AWS
     * SDK, which closes it when its wrapper is collected; the local adapter
     * leaves it open — and fclose() on one already closed is an error, which
     * would be reported as a copy that failed after it had worked.
     */
    private function close(mixed $stream): void
    {
        if (is_resource($stream)) {
            fclose($stream);
        }
    }

    private function disk(string $name): FilesystemAdapter
    {
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk($name);

        return $disk;
    }
}
