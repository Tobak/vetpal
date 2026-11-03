<?php

namespace Tests\Unit\Console\Commands;

use App\Models\User;
use App\Repositories\AttachmentRepository;
use App\Services\AttachmentService;
use App\Services\SubscriptionService;
use Tests\TestCase;

/**
 * The command lists what it is about to delete, asks first, and deletes
 * nothing of its own accord — which services it asks is mocked here, and what
 * a real purge leaves behind is Tests\Feature\Console\Commands\PurgeEndedTest.
 */
class PurgeEndedTest extends TestCase
{
    /** A clinic as the command prints it. */
    private function clinic(int $id, string $email): User
    {
        $clinic = new User;
        $clinic->id = $id;
        $clinic->name = 'Clinic '.$id;
        $clinic->email = $email;
        $clinic->ends_at = '2026-09-01 00:00:00';

        return $clinic;
    }

    public function test_nothing_to_delete_says_so_and_asks_nobody(): void
    {
        $this->mock(SubscriptionService::class)->shouldReceive('purgeable')->once()->with(null)->andReturn([]);
        $this->mock(AttachmentService::class)->shouldNotReceive('removeStoredFiles');

        $this->artisan('vetpal:purge-ended')
            ->expectsOutputToContain('no clinic ended more than 60 days ago')
            ->assertSuccessful();
    }

    public function test_a_dry_run_lists_what_it_would_delete_and_touches_nothing(): void
    {
        $clinic = $this->clinic(7, 'gone@example.com');
        $this->mock(SubscriptionService::class)->shouldReceive('purgeable')->once()->andReturn([$clinic]);
        $this->mock(AttachmentRepository::class)->shouldReceive('filesOf')->once()->with(7)
            ->andReturn([(object) ['id' => 1, 'path' => 'attachments/a.pdf', 'size' => 2 * 1024 * 1024]]);
        // Neither the files nor the account: a dry run is a read.
        $this->mock(AttachmentService::class)->shouldNotReceive('removeStoredFiles');

        $this->artisan('vetpal:purge-ended --dry-run')
            ->expectsOutputToContain('1 account(s) would be deleted. Nothing was touched.')
            // One line answers one expectation, so the clinic's whole line is one
            // of them (the same reason SyncAttachmentsTest orders its own).
            ->expectsOutputToContain('<gone@example.com>  ended 2026-09-01  1 files, 2 MB')
            ->assertSuccessful();
    }

    public function test_it_asks_before_deleting_and_a_no_deletes_nothing(): void
    {
        $clinic = $this->clinic(7, 'gone@example.com');
        $this->mock(SubscriptionService::class)->shouldReceive('purgeable')->once()->andReturn([$clinic]);
        $this->mock(AttachmentRepository::class)->shouldReceive('filesOf')->once()->andReturn([]);
        $this->mock(AttachmentService::class)->shouldNotReceive('removeStoredFiles');

        $this->artisan('vetpal:purge-ended')
            ->expectsConfirmation('Delete 1 account(s) with everything they hold? This cannot be undone.', 'no')
            ->expectsOutputToContain('Nothing was deleted.')
            ->assertSuccessful();
    }

    public function test_one_account_can_be_asked_for_by_id(): void
    {
        $this->mock(SubscriptionService::class)->shouldReceive('purgeable')->once()->with(7)->andReturn([]);

        $this->artisan('vetpal:purge-ended --id=7')->assertSuccessful();
    }
}
