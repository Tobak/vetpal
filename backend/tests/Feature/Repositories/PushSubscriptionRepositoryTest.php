<?php

namespace Tests\Feature\Repositories;

use App\Models\PortalUser;
use App\Repositories\PushSubscriptionRepository;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The devices an owner is told on, against a real database with two clinics
 * in it.
 *
 * The rule being checked throughout is one rule: a push reaches exactly who
 * the portal would show the row to, and nobody else. So the interesting
 * cases are the ones that must find **nothing** — another clinic's owner of
 * the same code, an address no portal account has, a clinic that has been
 * switched off — and the one that must find something it looks like it
 * shouldn't: the same person is a client of two practices and both reach
 * their phone.
 */
class PushSubscriptionRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const EMAIL = 'maria@example.com';

    private PushSubscriptionRepository $devices;

    private PortalUser $owner;

    private object $mine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->devices = new PushSubscriptionRepository;
        $this->owner = $this->portalUser(self::EMAIL);
        $this->mine = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => self::EMAIL]);
        $this->aDevice((int) $this->owner->id);
    }

    public function test_the_owners_own_device_is_found(): void
    {
        $found = $this->devices->forOwner($this->user->id, (string) $this->mine->owner_id);

        $this->assertCount(1, $found);
        $this->assertSame('https://push.example.test/a', $found[0]->endpoint);
        // The clinic's own name rides along, since a push says who it is from.
        $this->assertSame($this->user->name, $found[0]->clinic);
    }

    public function test_another_clinics_owner_of_the_same_code_is_not_this_owner(): void
    {
        $other = $this->otherClinic();
        // The same code at the other practice, and somebody else altogether.
        $theirs = Tenant::act($other->id, fn () => $this->create('owners',
            ['name' => 'Γιάννης Νικολάου', 'email' => 'giannis@example.com']));
        $this->assertSame($this->mine->owner_id, $theirs->owner_id);

        $this->assertSame([], $this->devices->forOwner($other->id, (string) $theirs->owner_id));
    }

    public function test_one_reader_is_reached_by_every_practice_that_lists_them(): void
    {
        $other = $this->otherClinic();
        $alsoTheirs = Tenant::act($other->id, fn () => $this->create('owners',
            ['name' => 'Μαρία Παπαδοπούλου', 'email' => self::EMAIL]));

        // Two clinics, one address, one phone: both reach it, which is the point
        // of the address being the whole of the link.
        $this->assertCount(1, $this->devices->forOwner($this->user->id, (string) $this->mine->owner_id));
        $this->assertCount(1, $this->devices->forOwner($other->id, (string) $alsoTheirs->owner_id));
    }

    public function test_an_owner_with_no_portal_account_has_no_devices(): void
    {
        $nobody = $this->create('owners', ['name' => 'Κώστας', 'email' => 'kostas@example.com']);

        $this->assertSame([], $this->devices->forOwner($this->user->id, (string) $nobody->owner_id));
    }

    public function test_a_deactivated_clinic_tells_nobody(): void
    {
        $this->user->active = false;
        $this->user->save();

        $this->assertSame([], $this->devices->forOwner($this->user->id, (string) $this->mine->owner_id));
    }

    public function test_a_clinic_whose_subscription_has_run_out_tells_nobody(): void
    {
        $this->user->ends_at = now()->subDay();
        $this->user->save();

        $this->assertSame([], $this->devices->forOwner($this->user->id, (string) $this->mine->owner_id));
    }

    public function test_a_clinic_whose_subscription_ends_later_goes_on_telling_them(): void
    {
        $this->user->ends_at = now()->addMonth();
        $this->user->save();

        $this->assertCount(1, $this->devices->forOwner($this->user->id, (string) $this->mine->owner_id));
    }

    public function test_the_clinic_changing_the_address_takes_the_devices_with_it(): void
    {
        // The address on the owner's row is the whole of the link, so correcting
        // it is what ends the reaching — with nothing anywhere to put right.
        DB::table('owners')->where('user_id', $this->user->id)
            ->where('owner_id', $this->mine->owner_id)->update(['email' => 'new@example.com']);

        $this->assertSame([], $this->devices->forOwner($this->user->id, (string) $this->mine->owner_id));
    }

    public function test_the_same_browser_listed_twice_is_one_device(): void
    {
        $this->aDevice((int) $this->owner->id);
        $this->aDevice((int) $this->owner->id);

        $this->assertSame(1, $this->devices->countFor((int) $this->owner->id));
        $this->assertCount(1, $this->devices->forOwner($this->user->id, (string) $this->mine->owner_id));
    }

    public function test_a_second_browser_is_a_second_device(): void
    {
        $this->aDevice((int) $this->owner->id, 'https://push.example.test/b');

        $this->assertSame(2, $this->devices->countFor((int) $this->owner->id));
    }

    public function test_listing_the_same_browser_again_replaces_its_keys(): void
    {
        $this->devices->put((int) $this->owner->id, 'https://push.example.test/a', 'new-p256dh', 'new-auth');
        $found = $this->devices->forOwner($this->user->id, (string) $this->mine->owner_id);

        $this->assertCount(1, $found);
        $this->assertSame('new-p256dh', $found[0]->p256dh);
        $this->assertSame('new-auth', $found[0]->auth);
    }

    public function test_nobody_may_unlist_another_readers_device(): void
    {
        $someoneElse = $this->portalUser('giannis@example.com', 'Γιάννης');

        $this->assertSame(0, $this->devices->forget((int) $someoneElse->id, 'https://push.example.test/a'));
        $this->assertSame(1, $this->devices->countFor((int) $this->owner->id));
        $this->assertSame(1, $this->devices->forget((int) $this->owner->id, 'https://push.example.test/a'));
    }

    public function test_closing_the_account_takes_every_device_with_it(): void
    {
        $this->aDevice((int) $this->owner->id, 'https://push.example.test/b');

        // The foreign key does it, so nothing anywhere has to remember to.
        $this->owner->delete();

        $this->assertSame(0, DB::table('portal_push_subscriptions')->count());
    }

    public function test_what_was_sent_is_stamped(): void
    {
        $id = $this->aDevice((int) $this->owner->id);
        $this->assertNull(DB::table('portal_push_subscriptions')->where('id', $id)->value('last_sent_at'));

        $this->devices->stampSent([$id]);

        $this->assertNotNull(DB::table('portal_push_subscriptions')->where('id', $id)->value('last_sent_at'));
    }
}
