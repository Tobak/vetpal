<?php

namespace Tests\Feature\Database;

use App\Repositories\RecordRepository;
use App\Support\Notifiable;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * database/migrations/…_confirm_existing_owner_emails: every address already in
 * the records counts as confirmed, so a clinic's email doesn't fall silent the
 * day confirming arrived. Run here against rows of our own — by the time the
 * tests run it has already passed over an empty database.
 */
class ConfirmExistingOwnerEmailsTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const MIGRATION = '2026_10_29_000004_confirm_existing_owner_emails';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
    }

    /**
     * The migration itself, run again over whatever is in the database now —
     * through the migrator, by forgetting that it has already run. (Its own
     * class is anonymous, as every migration's is, so there is nothing to
     * instantiate by name.) It writes rows and no schema, so the test's
     * transaction still takes it all back afterwards.
     */
    private function backfill(): void
    {
        DB::table('migrations')->where('migration', self::MIGRATION)->delete();
        $this->artisan('migrate', ['--path' => 'database/migrations/'.self::MIGRATION.'.php', '--force' => true])
            ->assertSuccessful();
    }

    private function row(string $ownerId): array
    {
        return (array) Tenant::table('owners')->where('owner_id', $ownerId)->first();
    }

    public function test_an_address_already_in_the_records_counts_as_confirmed(): void
    {
        $owner = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com'])->owner_id;
        $this->assertNull($this->row($owner)['email_confirmed_as']);

        $this->backfill();

        $row = $this->row($owner);
        // Written as the address itself, like a real confirmation: one rule everywhere.
        $this->assertSame('maria@example.com', $row['email_confirmed_as']);
        $this->assertNotNull($row['email_confirmed_at']);
        $this->assertTrue(Notifiable::byEmail($row['email'], $row['email_confirmed_as']));
        // And the app reads it as confirmed, which is what the card and the lists show.
        $this->assertTrue(Tenant::act($this->user->id, fn () => app(RecordRepository::class)->find('owners', $owner))['email_confirmed']);
    }

    /** Nothing to confirm, nothing written: an owner with no address is left as they are. */
    public function test_an_owner_without_an_address_is_left_alone(): void
    {
        $none = $this->create('owners', ['name' => 'Χωρίς Email'])->owner_id;
        $empty = $this->create('owners', ['name' => 'Κενό Email', 'email' => ''])->owner_id;

        $this->backfill();

        foreach ([$none, $empty] as $owner) {
            $row = $this->row($owner);
            $this->assertNull($row['email_confirmed_as'], $owner);
            $this->assertNull($row['email_confirmed_at'], $owner);
        }
    }

    /** A link that was out has nothing left to confirm. */
    public function test_a_pending_link_is_dropped(): void
    {
        $owner = $this->create('owners', ['name' => 'Μαρία', 'email' => 'maria@example.com'])->owner_id;
        Tenant::table('owners')->where('owner_id', $owner)->update([
            'email_token' => 'a-hash', 'email_token_for' => 'maria@example.com', 'email_token_at' => now()->format('Y-m-d H:i:s'),
        ]);

        $this->backfill();

        $row = $this->row($owner);
        $this->assertSame('maria@example.com', $row['email_confirmed_as']);
        $this->assertNull($row['email_token']);
        $this->assertNull($row['email_token_for']);
        $this->assertNull($row['email_token_at']);
    }

    /** An address that was confirmed and not changed since is not stamped afresh. */
    public function test_an_address_already_confirmed_is_not_touched(): void
    {
        $owner = $this->create('owners', ['name' => 'Μαρία', 'email' => 'maria@example.com'])->owner_id;
        Tenant::table('owners')->where('owner_id', $owner)
            ->update(['email_confirmed_as' => 'maria@example.com', 'email_confirmed_at' => '2026-10-01 09:00:00']);

        $this->backfill();

        $this->assertSame('2026-10-01 09:00:00', $this->row($owner)['email_confirmed_at']);
    }

    /** Every clinic's owners, not one request's: it is a site-wide change. */
    public function test_it_reaches_every_clinic(): void
    {
        $this->create('owners', ['name' => 'Ours', 'email' => 'ours@example.com']);
        $other = $this->otherClinic();
        $theirs = Tenant::act($other->id, fn () => $this->create('owners', ['name' => 'Theirs', 'email' => 'theirs@example.com'])->owner_id);

        $this->backfill();

        $this->assertSame('theirs@example.com',
            Tenant::act($other->id, fn () => $this->row($theirs))['email_confirmed_as']);
    }

    /**
     * An address that is not an address is marked like the rest and stays
     * unemailable all the same: whether it is an address at all is asked first.
     */
    public function test_a_marked_address_that_is_not_one_is_still_unemailable(): void
    {
        $owner = $this->create('owners', ['name' => 'Λάθος', 'email' => 'not an address'])->owner_id;

        $this->backfill();

        $row = $this->row($owner);
        $this->assertSame('not an address', $row['email_confirmed_as']);
        $this->assertFalse(Notifiable::byEmail($row['email'], $row['email_confirmed_as']));
    }
}
