<?php

namespace Tests\Feature\Repositories;

use App\Models\PortalUser;
use App\Repositories\PortalLinkRepository;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** The portal's accounts and one-time links against a real database. */
class PortalLinkRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const EMAIL = 'maria@example.com';

    private PortalLinkRepository $links;

    protected function setUp(): void
    {
        parent::setUp();
        $this->links = app(PortalLinkRepository::class);
    }

    public function test_an_account_is_made_with_its_password_hashed(): void
    {
        $user = $this->links->create('Μαρία', self::EMAIL, 'Zymologist7-Owner', 'el', '2026-11-03 10:00:00');

        $this->assertSame(self::EMAIL, $user->email);
        $this->assertSame('el', $user->locale);
        $this->assertTrue(Hash::check('Zymologist7-Owner', $user->password));
        $this->assertSame('2026-11-03 10:00:00', Carbon::parse($user->password_set_at)->format('Y-m-d H:i:s'));
        $this->assertSame($user->id, $this->links->byEmail(self::EMAIL)?->id);
    }

    public function test_the_address_is_never_changed_by_an_update(): void
    {
        $user = $this->links->create('Μαρία', self::EMAIL, 'Zymologist7-Owner', null, '2026-11-03 10:00:00');

        $this->links->update($user, ['name' => 'Μαρία Π.', 'email' => 'someone.else@example.com']);

        $this->assertDatabaseHas('portal_users', ['id' => $user->id, 'email' => self::EMAIL, 'name' => 'Μαρία Π.']);
    }

    public function test_asking_again_stops_the_link_sent_before(): void
    {
        $this->links->remember(self::EMAIL, hash('sha256', 'first'), '2026-11-03 10:00:00');
        $this->links->remember(self::EMAIL, hash('sha256', 'second'), '2026-11-03 11:00:00');

        $this->assertSame(1, DB::table('portal_links')->where('email', self::EMAIL)->count());
        $this->assertNull($this->links->byToken(hash('sha256', 'first')));
        $this->assertNotNull($this->links->byToken(hash('sha256', 'second')));
    }

    public function test_a_link_is_spent_exactly_once(): void
    {
        $this->links->remember(self::EMAIL, hash('sha256', 'the-token'), '2026-11-03 10:00:00');
        $id = (int) $this->links->byToken(hash('sha256', 'the-token'))->id;

        $this->assertTrue($this->links->spend($id, '2026-11-03 10:05:00'));
        $this->assertFalse($this->links->spend($id, '2026-11-03 10:06:00'), 'a second click spends nothing');
        $this->assertNull($this->links->byToken(hash('sha256', 'the-token')));
    }

    public function test_deleting_an_account_takes_its_links(): void
    {
        $user = $this->links->create('Μαρία', self::EMAIL, 'Zymologist7-Owner', null, '2026-11-03 10:00:00');
        $this->links->remember(self::EMAIL, hash('sha256', 'the-token'), '2026-11-03 10:00:00');

        $this->links->delete($user);

        $this->assertDatabaseMissing('portal_users', ['email' => self::EMAIL]);
        $this->assertDatabaseMissing('portal_links', ['email' => self::EMAIL]);
    }

    public function test_an_orphan_is_one_no_clinic_lists(): void
    {
        $this->seedClinic();
        $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => self::EMAIL]);
        $this->create('owners', ['name' => 'Χωρίς email']);
        $kept = $this->links->create('Μαρία', self::EMAIL, 'Zymologist7-Owner', null, '2026-11-03 10:00:00');
        $this->links->create('Κάποιος', 'gone@example.com', 'Zymologist7-Owner', null, '2026-11-03 10:00:00');

        $this->assertSame(1, $this->links->deleteOrphans());

        $this->assertSame([$kept->id], PortalUser::pluck('id')->all());
    }
}
