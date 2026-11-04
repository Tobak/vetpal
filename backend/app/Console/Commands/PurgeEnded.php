<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Repositories\AttachmentRepository;
use App\Services\AttachmentService;
use App\Services\PortalAccountService;
use App\Services\StorageService;
use App\Services\SubscriptionService;
use Illuminate\Console\Command;

/**
 * php artisan vetpal:purge-ended [--dry-run] [--id=] [--force]
 * — deletes the records and files of clinics whose subscription ended more
 * than SubscriptionService::GRACE_DAYS ago.
 *
 * This is the other half of a promise: the clinic is told, on its card and on
 * the page it is held at, that its records are kept until a given day and
 * deleted after it. Nothing in VetPal runs on a schedule, so the keeping is
 * what the app does by itself and the deleting is this, run by hand — which
 * is also why it says what it is about to do and asks first.
 *
 * What goes: the stored files, then the account row — and with it, by the
 * foreign keys, every record of the clinic, the colleagues invited into it,
 * its orders and its log. The files go first because they are the half the
 * database knows nothing about: a row deleted by a cascade fires no listener,
 * so an object left on S3 would never be found again.
 *
 * What never goes: an administrator's account, a clinic that has not ended,
 * and one still inside its grace period.
 *
 * It ends by sweeping the owners' portal: an account whose address no clinic
 * lists any more (App\Services\PortalAccountService::forgetOrphans). That is
 * the same rule App\Listeners\ForgetPortalAccount keeps when a clinic edits an
 * owner, caught up with here because the cascade above fires no listener.
 */
class PurgeEnded extends Command
{
    protected $signature = 'vetpal:purge-ended
        {--dry-run : list what would be deleted and stop}
        {--id= : one account only, by id}
        {--force : do not ask (for a scripted run)}';

    protected $description = 'Delete the records of clinics whose subscription ended more than the grace period ago';

    public function handle(SubscriptionService $subscriptions, AttachmentRepository $attachments,
        AttachmentService $files, PortalAccountService $portalAccounts): int
    {
        $id = $this->option('id');
        $clinics = $subscriptions->purgeable($id === null ? null : (int) $id);
        if ($clinics === []) {
            $this->info(sprintf('Nothing to delete: no clinic ended more than %d days ago.', SubscriptionService::GRACE_DAYS));

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($clinics as $clinic) {
            $stored = $attachments->filesOf((int) $clinic->id);
            $rows[(int) $clinic->id] = [
                'files' => count($stored),
                'bytes' => array_sum(array_map(fn (object $f) => (int) $f->size, $stored)),
                'paths' => array_map(fn (object $f) => (string) $f->path, $stored),
            ];
            $this->line(sprintf('  #%d  %s  <%s>  ended %s  %d files, %s',
                $clinic->id, $clinic->name, $clinic->email,
                substr((string) $clinic->ends_at, 0, 10),
                $rows[(int) $clinic->id]['files'], StorageService::human($rows[(int) $clinic->id]['bytes'])));
        }

        if ($this->option('dry-run')) {
            $this->info(sprintf('%d account(s) would be deleted. Nothing was touched.', count($clinics)));

            return self::SUCCESS;
        }
        if (! $this->option('force') && ! $this->confirm(sprintf(
            'Delete %d account(s) with everything they hold? This cannot be undone.', count($clinics)))) {
            $this->info('Nothing was deleted.');

            return self::SUCCESS;
        }

        $gone = 0;
        foreach ($clinics as $clinic) {
            $gone += $this->purge($clinic, $rows[(int) $clinic->id]['paths'], $files) ? 1 : 0;
        }
        $this->info(sprintf('%d of %d account(s) deleted.', $gone, count($clinics)));
        // The owners' portal accounts of those clinics' clients: a row deleted by
        // a cascade fires no listener (App\Listeners\ForgetPortalAccount), so the
        // accounts whose address no clinic lists any more are swept up here rather
        // than left holding a password hash for a portal that could show nothing.
        $orphans = $portalAccounts->forgetOrphans();
        if ($orphans > 0) {
            $this->info(sprintf('%d portal account(s) of their owners deleted as well.', $orphans));
        }

        return $gone === count($clinics) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * One clinic: its files off the disk, then the account itself. One that
     * cannot be deleted is reported and the rest still go, as
     * vetpal:sync-attachments does with a file it cannot copy.
     *
     * @param  array<int, string>  $paths
     */
    private function purge(User $clinic, array $paths, AttachmentService $files): bool
    {
        try {
            $files->removeStoredFiles($paths);
            $clinic->delete();
            $this->line(sprintf('  deleted #%d %s', $clinic->id, $clinic->email));

            return true;
        } catch (\Throwable $e) {
            $this->error(sprintf('  #%d %s: %s', $clinic->id, $clinic->email, $e->getMessage()));

            return false;
        }
    }
}
