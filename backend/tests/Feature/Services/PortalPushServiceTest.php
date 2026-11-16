<?php

namespace Tests\Feature\Services;

use App\Models\PortalUser;
use App\Repositories\RecordRepository;
use App\Services\PortalPushService;
use App\Support\PortalNews;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * Telling an owner on their device, against a real database.
 *
 * The one rule the whole feature rests on is checked here rather than
 * anywhere else, because only a real database can show it: a push reaches
 * exactly who the portal would show the row to. So a pet of **another**
 * clinic's owner never reaches this reader's phone, and a practice that has
 * been switched off reaches nobody at all.
 */
class PortalPushServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const EMAIL = 'maria@example.com';

    private PortalPushService $push;

    private PortalUser $reader;

    private object $pet;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        config(['app.portal_url' => 'https://portal.vetpal.net']);
        $this->seedClinic();
        $this->pushIsOn();
        $this->push = app(PortalPushService::class);
        $this->reader = $this->portalUser(self::EMAIL);
        $this->pet = $this->makePatient();
        $this->aDevice((int) $this->reader->id);
    }

    public function test_the_owners_device_is_told_about_their_own_animal(): void
    {
        $this->push->aboutPet((string) $this->pet->patient_id, PortalNews::BOOKED,
            '2026-12-03 11:00:00', 'appointments:A001');

        $this->assertCount(1, $this->pushed());
        $payload = $this->pushedPayloads()[0];
        $this->assertStringContainsString('Λούνα', $payload['body']);
        $this->assertSame($this->user->name, $payload['title']);
        $this->assertSame("https://portal.vetpal.net/pets/{$this->user->id}/{$this->pet->patient_id}", $payload['url']);
    }

    public function test_another_clients_animal_never_reaches_this_reader(): void
    {
        $someoneElse = $this->create('owners', ['name' => 'Γιάννης', 'email' => 'giannis@example.com']);
        $theirPet = $this->create('patients', ['owner_id' => $someoneElse->owner_id,
            'name' => 'Ρεξ', 'species_id' => $this->speciesId('Dog')]);

        $this->push->aboutPet((string) $theirPet->patient_id, PortalNews::BOOKED,
            '2026-12-03 11:00:00', 'appointments:A002');

        $this->assertSame([], $this->pushed());
    }

    public function test_a_closed_clinic_tells_nobody(): void
    {
        $this->user->active = false;
        $this->user->save();

        $this->push->aboutPet((string) $this->pet->patient_id, PortalNews::BOOKED,
            '2026-12-03 11:00:00', 'appointments:A001');

        $this->assertSame([], $this->pushed());
    }

    public function test_a_pet_of_another_clinic_is_not_in_this_tenant_at_all(): void
    {
        $other = $this->otherClinic();
        $theirs = Tenant::act($other->id, function () {
            $owner = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => self::EMAIL]);
            // Two, so that the second's code is one this clinic has not got:
            // codes repeat between practices, and P001 here is our own Λούνα.
            $this->create('patients', ['owner_id' => $owner->owner_id, 'name' => 'Νίκη', 'species_id' => $this->speciesId('Dog')]);

            return $this->create('patients', ['owner_id' => $owner->owner_id,
                'name' => 'Ρόζα', 'species_id' => $this->speciesId('Dog')]);
        });
        $this->assertNull(app(RecordRepository::class)->find('patients', (string) $theirs->patient_id));

        // The same reader is a client of both, and the code is still nothing
        // here: a push is about a record of *this* clinic's or about nothing.
        $this->push->aboutPet((string) $theirs->patient_id, PortalNews::BOOKED,
            '2026-12-03 11:00:00', 'appointments:A003');

        $this->assertSame([], $this->pushed());
    }

    public function test_what_went_out_is_stamped_on_the_device(): void
    {
        $this->push->aboutPet((string) $this->pet->patient_id, PortalNews::FILE, '', 'attachments:P001');

        $this->assertNotNull(DB::table('portal_push_subscriptions')->value('last_sent_at'));
    }

    public function test_a_dead_subscription_is_deleted_by_the_report_that_says_so(): void
    {
        $this->pushes->gone['https://push.example.test/a'] = true;

        $this->push->aboutPet((string) $this->pet->patient_id, PortalNews::BOOKED,
            '2026-12-03 11:00:00', 'appointments:A001');

        $this->assertSame(0, DB::table('portal_push_subscriptions')->count());
    }

    public function test_with_no_keys_nothing_is_sent_and_no_key_is_handed_out(): void
    {
        config(['webpush.public_key' => '', 'webpush.private_key' => '']);

        $this->assertFalse(PortalPushService::enabled());
        $this->push->aboutPet((string) $this->pet->patient_id, PortalNews::BOOKED,
            '2026-12-03 11:00:00', 'appointments:A001');

        $this->assertSame([], $this->pushed());
    }
}
