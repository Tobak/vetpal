<?php

namespace Tests\Unit\Services;

use App\Repositories\PushSubscriptionRepository;
use App\Repositories\RecordRepository;
use App\Services\PortalPushService;
use App\Support\PortalNews;
use App\Support\Tenant;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Telling an owner on their device, with no database behind it: who is asked
 * about, what the message says, and — mostly — all the times nothing happens
 * at all.
 *
 * The silences are the interesting half. Push switched off, a row whose pet
 * has been deleted, an owner with no device: each of them has to cost
 * nothing and say nothing, because this runs inside every save a clinic
 * makes.
 */
class PortalPushServiceTest extends TestCase
{
    private MockInterface&PushSubscriptionRepository $devices;

    private MockInterface&RecordRepository $records;

    private PortalPushService $push;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        config(['app.portal_url' => 'https://portal.vetpal.net']);
        Tenant::set(7);
        $this->devices = Mockery::mock(PushSubscriptionRepository::class);
        $this->records = Mockery::mock(RecordRepository::class);
        $this->push = new PortalPushService($this->devices, $this->records, $this->pushes);
    }

    public function test_nothing_is_asked_or_sent_while_there_are_no_keys(): void
    {
        $this->records->shouldNotReceive('find');
        $this->devices->shouldNotReceive('forOwner');

        $this->assertFalse(PortalPushService::enabled());
        $this->assertSame('', PortalPushService::publicKey());
        $this->push->aboutPet('P001', PortalNews::BOOKED, '2026-12-03 11:00:00', 'appointments:A001');

        $this->assertSame([], $this->pushed());
    }

    public function test_a_row_whose_pet_has_been_deleted_has_nobody_to_tell(): void
    {
        $this->pushIsOn();
        $this->records->shouldNotReceive('find');
        $this->devices->shouldNotReceive('forOwner');

        // 'on_delete' => 'set null': the record keeps the name and loses the animal.
        $this->push->aboutPet('', PortalNews::CALLED_OFF, '2026-12-03 11:00:00', 'appointments:A001');

        $this->assertSame([], $this->pushed());
    }

    public function test_a_pet_with_no_owner_row_is_let_be(): void
    {
        $this->pushIsOn();
        $this->records->shouldReceive('find')->with('patients', 'P001')->andReturn(null);
        $this->devices->shouldNotReceive('forOwner');

        $this->push->aboutPet('P001', PortalNews::BOOKED, '2026-12-03 11:00:00', 'appointments:A001');

        $this->assertSame([], $this->pushed());
    }

    public function test_an_owner_with_no_device_costs_one_query_and_nothing_else(): void
    {
        $this->pushIsOn();
        $this->thePet();
        $this->devices->shouldReceive('forOwner')->once()->with(7, 'O001')->andReturn([]);
        $this->devices->shouldNotReceive('stampSent');

        $this->push->aboutPet('P001', PortalNews::BOOKED, '2026-12-03 11:00:00', 'appointments:A001');

        $this->assertSame([], $this->pushed());
    }

    public function test_the_message_names_the_clinic_the_pet_and_the_hour(): void
    {
        $this->pushIsOn();
        $this->thePet();
        $this->theDevices([$this->device()]);

        $this->push->aboutPet('P001', PortalNews::BOOKED, '2026-12-03 11:00:00', 'appointments:A001');

        $payload = $this->pushedPayloads()[0];
        $this->assertSame('Κτηνιατρείο Αθηνών', $payload['title']);
        $this->assertSame('New appointment for Λούνα: December 3, 2026, 11:00', $payload['body']);
        $this->assertSame('appointments:A001', $payload['tag']);
        $this->assertSame(PortalNews::BOOKED, $payload['kind']);
    }

    public function test_the_link_opens_that_pets_own_page_in_the_portal(): void
    {
        $this->pushIsOn();
        $this->thePet();
        $this->theDevices([$this->device()]);

        $this->push->aboutPet('P001', PortalNews::BOOKED, '2026-12-03 11:00:00', 'appointments:A001');

        $this->assertSame('https://portal.vetpal.net/pets/7/P001', $this->pushedPayloads()[0]['url']);
    }

    public function test_it_is_written_in_the_readers_own_language_and_not_the_clinics(): void
    {
        $this->pushIsOn();
        $this->thePet();
        $this->theDevices([$this->device(locale: 'el')]);

        $this->push->aboutPet('P001', PortalNews::BOOKED, '2026-12-03 11:00:00', 'appointments:A001');

        // An email to an owner is written in the clinic's language, there being
        // nowhere to ask theirs; a portal account chose one.
        $this->assertSame('Νέο ραντεβού για Λούνα: 3 Δεκεμβρίου 2026, 11:00', $this->pushedPayloads()[0]['body']);
    }

    public function test_a_reminder_is_a_day_and_carries_no_hour(): void
    {
        $this->pushIsOn();
        $this->thePet();
        $this->theDevices([$this->device()]);

        $this->push->aboutPet('P001', PortalNews::REMINDER, '2026-12-03', 'reminders:R001');

        $this->assertSame('Λούνα is due for a visit on December 3, 2026', $this->pushedPayloads()[0]['body']);
    }

    public function test_news_with_no_date_says_none(): void
    {
        $this->pushIsOn();
        $this->thePet();
        $this->theDevices([$this->device()]);

        $this->push->aboutPet('P001', PortalNews::PRESCRIPTION, '', 'prescriptions:Q001');

        $this->assertSame('Your vet has written a prescription for Λούνα', $this->pushedPayloads()[0]['body']);
    }

    public function test_nothing_medical_is_ever_in_a_payload(): void
    {
        $this->pushIsOn();
        $this->thePet();
        $this->theDevices([$this->device()]);

        foreach (PortalNews::kinds() as $kind) {
            $this->push->aboutPet('P001', $kind, '2026-12-03 11:00:00', "x:$kind");
        }

        // The whole of what a push may say: the pet, the clinic, a day, an hour.
        // Nothing here ever had a reminder's title, a file's name or a medicine
        // to put in, and there is no key it could travel in either.
        foreach ($this->pushedPayloads() as $payload) {
            $this->assertSame(['kind', 'title', 'body', 'url', 'tag'], array_keys($payload));
            $this->assertNotSame('', $payload['body']);
        }
    }

    public function test_two_phones_of_one_reader_each_get_the_message(): void
    {
        $this->pushIsOn();
        $this->thePet();
        $this->theDevices([$this->device(id: 1), $this->device(id: 2, endpoint: 'https://push.example.test/b')]);
        $this->devices->shouldReceive('stampSent')->once()->with([1, 2]);

        $this->push->aboutPet('P001', PortalNews::BOOKED, '2026-12-03 11:00:00', 'appointments:A001');

        $this->assertCount(2, $this->pushed());
        // One language, one set of words: they are built once and shared.
        $this->assertSame($this->pushed()[0]->payload, $this->pushed()[1]->payload);
    }

    public function test_a_device_the_push_service_has_given_up_on_is_dropped(): void
    {
        $this->pushIsOn();
        $this->thePet();
        $this->theDevices([$this->device(id: 5)]);
        $this->pushes->gone['https://push.example.test/a'] = true;
        $this->devices->shouldReceive('drop')->once()->with(5);
        $this->devices->shouldReceive('stampSent')->once()->with([]);
        $this->itSays('5: gone');

        $this->push->aboutPet('P001', PortalNews::BOOKED, '2026-12-03 11:00:00', 'appointments:A001');
    }

    public function test_a_bad_moment_is_not_a_dead_device(): void
    {
        $this->pushIsOn();
        $this->thePet();
        $this->theDevices([$this->device(id: 5)]);
        $this->pushes->failed['https://push.example.test/a'] = true;
        $this->devices->shouldNotReceive('drop');
        $this->devices->shouldReceive('stampSent')->once()->with([]);
        $this->itSays('5: test');

        $this->push->aboutPet('P001', PortalNews::BOOKED, '2026-12-03 11:00:00', 'appointments:A001');
    }

    /**
     * A push that arrives says nothing anywhere: this runs inside every save a
     * clinic makes, and a line per notification would be a log nobody reads.
     */
    public function test_a_push_that_got_there_is_not_written_down(): void
    {
        $this->pushIsOn();
        $this->thePet();
        $this->theDevices([$this->device(id: 5)]);
        $this->devices->shouldReceive('stampSent')->once()->with([5]);
        Log::shouldReceive('warning')->never();

        $this->push->aboutPet('P001', PortalNews::BOOKED, '2026-12-03 11:00:00', 'appointments:A001');
    }

    /* ----------------------------------------------------------------- bits */

    /**
     * What the log is told about a device that was not reached — the row's id
     * and the push service's own word for it, which is the whole of what makes
     * «no notifications arrive» a question with somewhere to look.
     */
    private function itSays(string $about): void
    {
        Log::shouldReceive('warning')->once()
            ->withArgs(fn (string $line) => str_contains($line, $about));
    }

    private function thePet(): void
    {
        $this->records->shouldReceive('find')->with('patients', 'P001')
            ->andReturn(['patient_id' => 'P001', 'owner_id' => 'O001', 'name' => 'Λούνα']);
    }

    /** @param  list<object>  $devices */
    private function theDevices(array $devices): void
    {
        $this->devices->shouldReceive('forOwner')->with(7, 'O001')->andReturn($devices);
        $this->devices->shouldReceive('stampSent')->byDefault();
    }

    private function device(int $id = 1, string $endpoint = 'https://push.example.test/a', ?string $locale = null): object
    {
        return (object) ['id' => $id, 'endpoint' => $endpoint, 'p256dh' => 'p', 'auth' => 'a',
            'locale' => $locale, 'clinic' => 'Κτηνιατρείο Αθηνών'];
    }
}
