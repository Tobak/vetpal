<?php

namespace App\Console\Commands;

use App\Services\AttachmentSyncService;
use Illuminate\Console\Command;

/**
 * php artisan vetpal:sync-attachments [--from=local] [--to=s3] [--replace] [--verify]
 * — copies patients' files between the local disk and the S3 bucket, both
 * ways, keeping the paths the attachments rows already hold. See
 * App\Services\AttachmentSyncService.
 */
class SyncAttachments extends Command
{
    protected $signature = 'vetpal:sync-attachments
        {--from=local : the disk to copy from (local, s3)}
        {--to=s3 : the disk to copy to (s3, local)}
        {--replace : write files the target already has, instead of leaving them}
        {--verify : read each copy back and check it against the row\'s checksum}';

    protected $description = "Copy patients' files from one disk to another (storage/app/private ↔ S3)";

    public function handle(AttachmentSyncService $sync): int
    {
        $from = (string) $this->option('from');
        $to = (string) $this->option('to');
        if ($from === $to) {
            $this->error('--from and --to are the same disk.');

            return self::FAILURE;
        }
        foreach (['from' => $from, 'to' => $to] as $option => $disk) {
            if (! is_array(config("filesystems.disks.$disk"))) {
                $this->error("--$option=$disk: there is no such disk in config/filesystems.php.");

                return self::FAILURE;
            }
        }

        $this->info("Copying patients' files from $from to $to.");
        $done = $skipped = $failed = $bytes = 0;
        foreach ($sync->copy($from, $to, (bool) $this->option('replace'), (bool) $this->option('verify')) as $r) {
            $this->line(sprintf('  %-45s %9s  %s', $r['path'], $this->human($r['size']), $r['result']));
            if ($r['result'] === 'copied') {
                $done++;
                $bytes += $r['size'];
            } elseif ($r['result'] === 'already there') {
                $skipped++;
            } else {
                $failed++;
            }
        }
        $this->info("$done copied (".$this->human($bytes)."), $skipped already there, $failed could not be copied.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function human(int $bytes): string
    {
        return $bytes >= 1024 * 1024 ? round($bytes / 1024 / 1024, 1).' MB' : ceil($bytes / 1024).' KB';
    }
}
