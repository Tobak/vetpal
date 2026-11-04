<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Services\AttachmentService;
use App\Services\PortalAccountService;
use App\Services\PortalService;
use App\Support\PortalOwner;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesClinicRecords;
use Tests\Concerns\MakesDicom;
use Tests\Concerns\MakesUploads;
use Tests\TestCase;

/**
 * The payloads an owner's portal pages are drawn from, against a real
 * database: what is in them, and what is deliberately not — a cancelled
 * appointment, a visit's own notes, a file nobody shared.
 */
class PortalServiceTest extends TestCase
{
    use CreatesClinicRecords, MakesDicom, MakesUploads, RefreshDatabase;

    private const EMAIL = 'maria@example.com';

    private PortalService $portal;

    private object $pet;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Storage::fake('local');
        $this->portal = app(PortalService::class);
        $this->seedClinic();
        $owner = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => self::EMAIL]);
        $this->pet = $this->create('patients', ['owner_id' => $owner->owner_id, 'name' => 'Λούνα',
            'species_id' => $this->speciesId('Dog'), 'breed_id' => $this->breedId('Dog', 'Mixed'),
            'sex' => 'Female', 'date_of_birth' => '2021-04-12']);
    }

    protected function tearDown(): void
    {
        $this->tearDownUploads();
        parent::tearDown();
    }

    private function who(): PortalOwner
    {
        return app(PortalAccountService::class)->who($this->portalUser(self::EMAIL));
    }

    public function test_the_first_page_names_the_pet_its_breed_and_its_practice(): void
    {
        $home = $this->portal->home($this->who());

        $this->assertSame('Λούνα', $home['pets'][0]['name']);
        // The species and breed as the clinic wrote them — data, never translated,
        // whatever language the owner is reading the portal in.
        $this->assertSame('Σκύλος', $home['pets'][0]['species']);
        $this->assertSame('Ημίαιμο', $home['pets'][0]['breed']);
        $this->assertSame('2021-04-12', $home['pets'][0]['date_of_birth']);
        $this->assertNull($home['pets'][0]['photo_id']);
        $this->assertSame([['id' => (int) $this->user->id, 'name' => $this->user->name,
            'email' => (string) $this->user->email]], $home['clinics']);
    }

    public function test_a_photo_is_found_once_the_clinic_has_one(): void
    {
        $id = app(AttachmentService::class)->setPhoto($this->pet->patient_id, $this->png(200, 200))['id'];

        $this->assertSame($id, $this->portal->home($this->who())['pets'][0]['photo_id']);
        $this->assertSame('image/jpeg', $this->portal->petPhoto($this->who(), (int) $this->user->id, $this->pet->patient_id)['mime']);
    }

    public function test_a_visits_own_notes_are_not_in_the_payload(): void
    {
        $this->create('clinical_history', ['patient_id' => $this->pet->patient_id, 'visit_date' => '2026-10-20',
            'complaint' => 'Βήχας', 'diagnosis' => 'Κρυολόγημα', 'treatment' => 'Ξεκούραση',
            'notes' => 'Ο ιδιοκτήτης δεν συνεργάζεται', 'weight_kg' => '12.50']);

        $page = $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id);

        $this->assertSame(['clinic_id', 'id', 'patient_id', 'patient', 'visit_date', 'weight_kg',
            'complaint', 'diagnosis', 'treatment'], array_keys($page['visits'][0]));
        $this->assertSame('12.50', $page['visits'][0]['weight_kg']);
        $this->assertStringNotContainsString('συνεργάζεται', json_encode($page, JSON_UNESCAPED_UNICODE));
    }

    public function test_a_file_is_in_the_portal_only_once_it_is_shared(): void
    {
        $attachments = app(AttachmentService::class);
        $id = $attachments->upload($this->pet->patient_id, $this->pdf('Αιματολογικές.pdf'), 'lab')['id'];

        $this->assertSame([], $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id)['files']);
        try {
            $this->portal->sharedFile($this->who(), $id);
            $this->fail('a file nobody shared was handed over');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }

        $attachments->share($this->pet->patient_id, [$id], true, (int) $this->user->id);

        $files = $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id)['files'];
        $this->assertCount(1, $files);
        $this->assertSame('Αιματολογικές', $files[0]['title']);
        $this->assertSame('application/pdf', $this->portal->sharedFile($this->who(), $id)['mime']);
    }

    /**
     * A DICOM study is one line of the list and many images, so the payload
     * carries what groups them — and the cap counts images, not documents,
     * or a study of 161 would arrive as a third of itself and the row would
     * say so.
     */
    public function test_a_shared_study_arrives_whole_with_what_puts_it_in_one_row(): void
    {
        $attachments = app(AttachmentService::class);
        $ids = [];
        foreach ([1, 2, 3] as $instance) {
            $ids[] = $attachments->upload($this->pet->patient_id,
                $this->upload("IM0000$instance", $this->dicom(['instance_number' => (string) $instance, 'modality' => 'CT'])), 'imaging')['id'];
        }
        $attachments->share($this->pet->patient_id, $ids, true, (int) $this->user->id);

        $files = $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id)['files'];

        $this->assertCount(3, $files, 'every image of the study, not one row');
        $uids = array_unique(array_column($files, 'study_uid'));
        $this->assertCount(1, $uids);
        $this->assertNotNull($uids[0]);
        // Every image, with its place in the series. The payload is a file list
        // like any other (newest first); putting a study's images in reading
        // order is the browser's own doing (frontend shared/file-rows.ts).
        $instances = array_column($files, 'instance_number');
        sort($instances);
        $this->assertSame([1, 2, 3], $instances);
        $this->assertSame('CT', $files[0]['modality']);
        // And the names of the kinds, in English for the browser to translate.
        $page = $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id);
        $this->assertSame(AttachmentService::KINDS, $page['kinds']);
    }

    public function test_the_pets_own_photo_is_not_a_shared_file(): void
    {
        app(AttachmentService::class)->setPhoto($this->pet->patient_id, $this->png(200, 200));

        $this->assertSame([], $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id)['files']);
    }

    public function test_a_cancelled_appointment_is_left_out_of_both_lists(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(12));
        $this->create('appointments', ['patient_id' => $this->pet->patient_id, 'room_id' => $this->roomId(),
            'start_time' => now()->addDay()->format('Y-m-d 10:00:00'), 'status' => 'cancelled']);
        $this->create('appointments', ['patient_id' => $this->pet->patient_id, 'room_id' => $this->roomId(),
            'start_time' => now()->subDay()->format('Y-m-d 10:00:00'), 'status' => 'cancelled']);

        $page = $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id);

        $this->assertSame([], $page['appointments']);
        $this->assertSame([], $page['past_appointments']);
    }

    public function test_a_room_is_never_in_an_appointment_the_owner_reads(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(8));
        $this->create('appointments', ['patient_id' => $this->pet->patient_id, 'room_id' => $this->roomId(),
            'start_time' => now()->addDay()->format('Y-m-d 10:00:00'), 'status' => 'scheduled']);

        $ahead = $this->portal->home($this->who())['appointments'][0];

        $this->assertArrayNotHasKey('room_id', $ahead);
        $this->assertStringNotContainsString('room', json_encode($ahead));
    }

    public function test_a_clinic_they_are_no_client_of_is_a_404(): void
    {
        $other = $this->otherClinic();
        $theirs = Tenant::act((int) $other->id, function () {
            $owner = $this->create('owners', ['name' => 'Κάποιος', 'email' => 'someone@example.com']);

            return $this->create('patients', ['owner_id' => $owner->owner_id, 'name' => 'Ρεξ',
                'species_id' => $this->speciesId('Dog')]);
        });

        $this->expectException(RecordException::class);
        $this->portal->petPage($this->who(), (int) $other->id, $theirs->patient_id);
    }
}
