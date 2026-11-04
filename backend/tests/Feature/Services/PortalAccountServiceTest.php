<?php

namespace Tests\Feature\Services;

use App\Models\PortalUser;
use App\Services\PortalAccountService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * Whether a portal account still belongs to anybody, against a real database:
 * the rule that it does while **some** clinic lists the address, and the sweep
 * that catches what no listener heard.
 */
class PortalAccountServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const EMAIL = 'maria@example.com';

    private PortalAccountService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(PortalAccountService::class);
        $this->seedClinic();
        $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => self::EMAIL]);
    }

    public function test_who_a_reader_is_in_the_clinics_terms(): void
    {
        $who = $this->service->who($this->portalUser(self::EMAIL));

        $this->assertSame([['user_id' => (int) $this->user->id, 'owner_id' => 'O001']], $who->pairs());
    }

    public function test_an_address_a_clinic_lists_is_listed(): void
    {
        $this->assertTrue($this->service->listed(self::EMAIL));
        $this->assertTrue($this->service->listed(' Maria@Example.COM '));
        $this->assertFalse($this->service->listed('nobody@example.com'));
    }

    public function test_a_closed_clinic_still_counts_as_listing_them(): void
    {
        $this->user->ends_at = now()->subDay();
        $this->user->active = false;
        $this->user->save();

        $this->assertTrue($this->service->listed(self::EMAIL));
        $this->assertTrue($this->service->who($this->portalUser(self::EMAIL))->isEmpty(), 'but shows nothing');
    }

    public function test_an_account_nobody_lists_goes_with_its_links(): void
    {
        $owner = $this->portalUser(self::EMAIL);
        DB::table('portal_links')->insert(['email' => self::EMAIL, 'token' => str_repeat('a', 64),
            'token_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        Tenant::table('owners')->where('email', self::EMAIL)->update(['email' => 'new@example.com']);

        $this->assertTrue($this->service->forgetIfUnlisted(self::EMAIL));

        $this->assertDatabaseMissing('portal_users', ['id' => $owner->id]);
        $this->assertDatabaseMissing('portal_links', ['email' => self::EMAIL]);
    }

    public function test_an_account_a_second_clinic_lists_stays(): void
    {
        $owner = $this->portalUser(self::EMAIL);
        $other = $this->otherClinic();
        Tenant::act((int) $other->id, fn () => $this->create('owners', ['name' => 'Μαρία', 'email' => self::EMAIL]));
        Tenant::table('owners')->where('email', self::EMAIL)->update(['email' => 'new@example.com']);

        $this->assertFalse($this->service->forgetIfUnlisted(self::EMAIL));

        $this->assertDatabaseHas('portal_users', ['id' => $owner->id]);
    }

    /** What `php artisan vetpal:purge-ended` runs after a whole clinic has gone by cascade. */
    public function test_the_sweep_takes_every_account_no_clinic_lists(): void
    {
        $kept = $this->portalUser(self::EMAIL);
        $orphan = $this->portalUser('gone@example.com', 'Κάποιος');
        DB::table('portal_links')->insert(['email' => 'gone@example.com', 'token' => str_repeat('b', 64),
            'token_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(1, $this->service->forgetOrphans());

        $this->assertDatabaseHas('portal_users', ['id' => $kept->id]);
        $this->assertDatabaseMissing('portal_users', ['id' => $orphan->id]);
        $this->assertDatabaseMissing('portal_links', ['email' => 'gone@example.com']);
    }

    public function test_an_owner_row_with_no_address_sweeps_nobody_away_by_mistake(): void
    {
        $kept = $this->portalUser(self::EMAIL);
        $this->create('owners', ['name' => 'Χωρίς email']);

        $this->assertSame(0, $this->service->forgetOrphans());
        $this->assertDatabaseHas('portal_users', ['id' => $kept->id]);
    }

    public function test_the_whole_clinic_going_leaves_no_account_behind_once_swept(): void
    {
        $this->portalUser(self::EMAIL);
        $this->user->delete(); // every record of it goes by cascade, with no listener to hear

        $this->assertSame(1, $this->service->forgetOrphans());
        $this->assertSame(0, PortalUser::count());
    }
}
