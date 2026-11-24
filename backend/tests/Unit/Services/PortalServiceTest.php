<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Repositories\PortalRepository;
use App\Repositories\ProductOrderRepository;
use App\Services\AppointmentRequestService;
use App\Services\AttachmentService;
use App\Services\DocumentService;
use App\Services\PortalAccountService;
use App\Services\PortalService;
use App\Support\PortalOwner;
use Carbon\CarbonImmutable;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * What the portal hands its pages, without a database: that a page about one
 * pet asks about **that clinic alone**, that a code which is not theirs is a
 * 404 like any other unknown one, and that a shared file goes to the disk by
 * the row the portal itself found — never by a second lookup in a clinic's
 * tenant, which the portal is not in.
 */
class PortalServiceTest extends TestCase
{
    private MockInterface&PortalRepository $portal;

    private MockInterface&PortalAccountService $accounts;

    private MockInterface&AttachmentService $attachments;

    /** What the owner asked for themselves — the one thing on these pages they wrote. */
    private MockInterface&AppointmentRequestService $requests;

    /** Whether anything is sold in the portal, for the top's link. */
    private MockInterface&ProductOrderRepository $orders;

    private PortalService $service;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->portal = Mockery::mock(PortalRepository::class);
        $this->accounts = Mockery::mock(PortalAccountService::class);
        $this->attachments = Mockery::mock(AttachmentService::class);
        $this->requests = Mockery::mock(AppointmentRequestService::class);
        $this->orders = Mockery::mock(ProductOrderRepository::class);
        $this->orders->shouldReceive('anyOnSale')->andReturn(false)->byDefault();
        $this->service = new PortalService($this->portal, $this->accounts, $this->attachments, $this->requests, $this->orders);
    }

    private function who(): PortalOwner
    {
        return PortalOwner::of('maria@example.com', [
            (object) ['user_id' => 1, 'owner_id' => 'O001', 'clinic' => 'A', 'clinic_email' => 'a@example.com',
                'name' => 'Μαρία Παπαδοπούλου'],
            (object) ['user_id' => 7, 'owner_id' => 'O004', 'clinic' => 'B', 'clinic_email' => 'b@example.com',
                'name' => 'Μ. Παπαδοπούλου'],
        ]);
    }

    private function pet(int $clinic = 1, string $code = 'P001'): object
    {
        return (object) ['user_id' => $clinic, 'patient_id' => $code, 'name' => 'Λούνα', 'species' => 'Σκύλος',
            'breed' => 'Ημίαιμο', 'sex' => 'Female', 'date_of_birth' => '2021-04-12', 'microchip' => null,
            'color' => null, 'sterilized' => 'yes', 'died_on' => null, 'rabies_vaccinated_on' => null,
            'passport_number' => null, 'photo_id' => 19];
    }

    public function test_the_first_page_is_their_pets_and_what_is_coming(): void
    {
        $who = $this->who();
        $this->portal->shouldReceive('pets')->once()->with($who)->andReturn([$this->pet()]);
        $this->portal->shouldReceive('appointments')->once()->with($who, null, true, PortalService::AHEAD)->andReturn([]);
        // The week: today and the six days after it, worked out by the service.
        $this->portal->shouldReceive('dueReminders')->once()
            ->with($who, null, CarbonImmutable::today()->format('Y-m-d'),
                CarbonImmutable::today()->addDays(PortalService::REMINDER_DAYS - 1)->format('Y-m-d'),
                PortalService::AHEAD)->andReturn([]);
        $this->portal->shouldReceive('sharedFiles')->once()->with($who, null, PortalService::FILES)->andReturn([]);
        // What they have asked for, across every practice: the first page's
        // other half of «what is coming».
        $this->requests->shouldReceive('theirs')->once()->with($who)->andReturn([]);
        // Who is in hospital now, across every practice [367].
        $this->portal->shouldReceive('currentStays')->once()->with($who, null, PortalService::ROWS)->andReturn([]);

        $home = $this->service->home($who);

        $this->assertSame('Λούνα', $home['pets'][0]['name']);
        $this->assertSame(1, $home['pets'][0]['clinic_id']);
        $this->assertSame(19, $home['pets'][0]['photo_id']);
        $this->assertNull($home['pets'][0]['in_hospital']);
        $none = ['phone' => null, 'address' => null, 'town' => null, 'postal_code' => null];
        $this->assertSame([['id' => 1, 'name' => 'A', 'email' => 'a@example.com'] + $none,
            ['id' => 7, 'name' => 'B', 'email' => 'b@example.com'] + $none], $home['clinics']);
    }

    public function test_a_pets_page_asks_about_that_clinic_alone(): void
    {
        $who = $this->who();
        $this->portal->shouldReceive('pet')->once()->with($who, 7, 'P003')->andReturn($this->pet(7, 'P003'));
        // Everything else is asked of the one clinic, not of both.
        $atB = Mockery::on(fn (PortalOwner $o) => $o->pairs() === [['user_id' => 7, 'owner_id' => 'O004']]);
        $this->portal->shouldReceive('appointments')->once()->with($atB, 'P003', true, PortalService::ROWS)->andReturn([]);
        $this->portal->shouldReceive('appointments')->once()->with($atB, 'P003', false, PortalService::ROWS)->andReturn([]);
        $this->portal->shouldReceive('dueReminders')->once()
            ->with($atB, 'P003', CarbonImmutable::today()->format('Y-m-d'),
                CarbonImmutable::today()->addDays(PortalService::REMINDER_DAYS - 1)->format('Y-m-d'),
                PortalService::ROWS)->andReturn([]);
        $this->portal->shouldReceive('visits')->once()->with($atB, 'P003', PortalService::ROWS)->andReturn([]);
        // What it is taking today, asked for with the app's own day.
        $this->portal->shouldReceive('currentMedications')->once()
            ->with($atB, 'P003', CarbonImmutable::today()->format('Y-m-d'), PortalService::ROWS)->andReturn([]);
        $this->portal->shouldReceive('prescriptions')->once()->with($atB, 'P003', PortalService::ROWS)->andReturn([]);
        // No prescriptions, so no medicines to ask for either — and the
        // backstop follows the documents actually read, which is none of them.
        $this->portal->shouldReceive('prescriptionItems')->once()->with([], PortalService::MEDICINES)->andReturn([]);
        $this->portal->shouldReceive('sharedFiles')->once()->with($atB, 'P003', PortalService::FILES)->andReturn([]);
        // The requests are narrowed to the one clinic and the one pet as well.
        $this->requests->shouldReceive('theirs')->once()->with($atB, 'P003')->andReturn([]);
        $this->portal->shouldReceive('currentStays')->once()->with($atB, 'P003', PortalService::ROWS)->andReturn([]);

        $page = $this->service->petPage($who, 7, 'P003');

        $this->assertSame('P003', $page['pet']['id']);
        $this->assertSame(['id' => 7, 'name' => 'B', 'email' => 'b@example.com', 'phone' => null,
            'address' => null, 'town' => null, 'postal_code' => null], $page['clinic']);
    }

    /**
     * A pet in hospital now says so on the first page [367] — its stay, and
     * only on the animal it is of: the key is the clinic and the code together,
     * so P001 at another practice is not in hospital because this one is.
     */
    public function test_a_pet_in_hospital_now_carries_its_stay(): void
    {
        $who = $this->who();
        $this->portal->shouldReceive('pets')->once()->andReturn([$this->pet(1, 'P001'), $this->pet(7, 'P001')]);
        $this->portal->shouldReceive('appointments')->once()->andReturn([]);
        $this->portal->shouldReceive('dueReminders')->once()->andReturn([]);
        $this->portal->shouldReceive('sharedFiles')->once()->andReturn([]);
        $this->requests->shouldReceive('theirs')->once()->andReturn([]);
        $this->portal->shouldReceive('currentStays')->once()->andReturn([
            (object) ['user_id' => 1, 'stay_id' => 'Y002', 'patient_id' => 'P001', 'admitted_at' => '2026-11-18 21:30:00',
                'reason' => 'Γαστρεντερίτιδα', 'expected_discharge' => '2026-11-21', 'vet' => 'Δρ. Νικολάου'],
            // An older one still open is not the one shown: the newest is.
            (object) ['user_id' => 1, 'stay_id' => 'Y001', 'patient_id' => 'P001', 'admitted_at' => '2026-10-01 09:00:00',
                'reason' => 'Παλιά', 'expected_discharge' => null, 'vet' => null],
        ]);

        $pets = $this->service->home($who)['pets'];

        $this->assertSame(['id' => 'Y002', 'admitted_at' => '2026-11-18 21:30:00', 'reason' => 'Γαστρεντερίτιδα',
            'expected_discharge' => '2026-11-21', 'vet' => 'Δρ. Νικολάου'], $pets[0]['in_hospital']);
        $this->assertNull($pets[1]['in_hospital']);
    }

    /**
     * The history sheet: the pet is proved first, every part is then asked of
     * that clinic alone, and what comes back is the document — the letterhead,
     * the owner as that practice names them, and the four parts.
     */
    public function test_the_history_sheet_is_the_pets_own_clinic_and_nothing_else(): void
    {
        $who = $this->who();
        $atB = Mockery::on(fn (PortalOwner $o) => $o->pairs() === [['user_id' => 7, 'owner_id' => 'O004']]);
        $cap = DocumentService::MAX_ROWS + 1;
        $this->portal->shouldReceive('pet')->once()->with($who, 7, 'P003')->andReturn($this->pet(7, 'P003'));
        $this->portal->shouldReceive('letterhead')->once()->with($who, 7)
            ->andReturn((object) ['name' => 'Κτηνιατρείο Β', 'address' => 'Λ. Αλεξάνδρας 12', 'town' => 'Αθήνα',
                'postal_code' => '11473', 'phone' => '2106543210', 'vat_number' => '123456789', 'email' => 'b@example.com']);
        $this->portal->shouldReceive('visits')->once()->with($atB, 'P003', $cap)->andReturn([
            (object) ['user_id' => 7, 'record_id' => 'H001', 'patient_id' => 'P003', 'patient' => 'Λούνα',
                'visit_date' => '2026-11-02', 'weight_kg' => '12.4', 'complaint' => 'Βήχας',
                'diagnosis' => 'Κρυολόγημα', 'treatment' => 'Ξεκούραση'],
        ]);
        $this->portal->shouldReceive('stays')->once()->with($atB, 'P003', $cap)->andReturn([
            (object) ['user_id' => 7, 'stay_id' => 'Y001', 'patient_id' => 'P003', 'patient' => 'Λούνα',
                'admitted_at' => '2026-11-02 10:00:00', 'discharged_at' => '2026-11-04 12:00:00',
                'status' => 'discharged', 'reason' => 'Παρακολούθηση', 'discharge_notes' => 'Ξεκούραση μία εβδομάδα',
                'vet' => 'Δρ. Παπαδόπουλος'],
        ]);
        $this->portal->shouldReceive('medications')->once()->with($atB, 'P003', $cap)->andReturn([
            (object) ['user_id' => 7, 'medication_id' => 'M001', 'patient_id' => 'P003', 'drug' => 'Αμοξικιλλίνη',
                'dose' => '1 δισκίο', 'frequency' => 'ανά 12 ώρες', 'route' => 'oral',
                'start_date' => '2026-11-02', 'end_date' => '2026-11-09'],
        ]);
        $this->portal->shouldReceive('prescriptions')->once()->with($atB, 'P003', $cap)->andReturn([]);
        $this->portal->shouldReceive('prescriptionItems')->once()->andReturn([]);

        $sheet = $this->service->history($who, 7, 'P003');

        $this->assertSame('Λούνα', $sheet['pet']['name']);
        $this->assertSame(['id' => 7, 'name' => 'B', 'email' => 'b@example.com', 'phone' => null,
            'address' => null, 'town' => null, 'postal_code' => null], $sheet['clinic']);
        // The owner as **that** clinic writes them, and the address they signed in with.
        $this->assertSame(['name' => 'Μ. Παπαδοπούλου', 'email' => 'maria@example.com'], $sheet['owner']);
        $this->assertSame('Κτηνιατρείο Β', $sheet['practice']['name']);
        $this->assertSame('123456789', $sheet['practice']['vat_number']);
        $this->assertSame('Κρυολόγημα', $sheet['visits'][0]['diagnosis']);
        $this->assertSame('Ξεκούραση μία εβδομάδα', $sheet['stays'][0]['discharge_notes']);
        $this->assertSame('Αμοξικιλλίνη', $sheet['medications'][0]['drug']);
        $this->assertSame([], $sheet['prescriptions']);
        // Nothing was past the cap, so the sheet claims no part was cut.
        $this->assertSame([], $sheet['cut']);
        $this->assertSame(DocumentService::MAX_ROWS, $sheet['limit']);
    }

    /** A part longer than the sheet prints is cut to the cap and says so. */
    public function test_a_part_longer_than_the_sheet_prints_is_named_as_cut(): void
    {
        $who = $this->who();
        $cap = DocumentService::MAX_ROWS;
        $visits = [];
        for ($i = 0; $i <= $cap; $i++) {   // one past the cap
            $visits[] = (object) ['user_id' => 1, 'record_id' => 'H'.$i, 'patient_id' => 'P001', 'patient' => 'Λούνα',
                'visit_date' => '2026-11-02', 'weight_kg' => null, 'complaint' => null,
                'diagnosis' => null, 'treatment' => null];
        }
        $this->portal->shouldReceive('pet')->once()->andReturn($this->pet());
        $this->portal->shouldReceive('letterhead')->once()->andReturn(null);
        $this->portal->shouldReceive('visits')->once()->andReturn($visits);
        $this->portal->shouldReceive('stays')->once()->andReturn([]);
        $this->portal->shouldReceive('medications')->once()->andReturn([]);
        $this->portal->shouldReceive('prescriptions')->once()->andReturn([]);
        $this->portal->shouldReceive('prescriptionItems')->once()->andReturn([]);

        $sheet = $this->service->history($who, 1, 'P001');

        $this->assertCount($cap, $sheet['visits']);
        $this->assertSame(['visits'], $sheet['cut']);
        // A practice that has filled nothing in prints its name alone, empty.
        $this->assertSame('', $sheet['practice']['name']);
        $this->assertNull($sheet['practice']['phone']);
    }

    /** An animal that is not theirs has no history here either. */
    public function test_a_history_of_a_pet_that_is_not_theirs_is_a_404(): void
    {
        $this->portal->shouldReceive('pet')->once()->andReturn(null);

        $this->expectException(RecordException::class);
        $this->service->history($this->who(), 1, 'P999');
    }

    public function test_a_pet_that_is_not_theirs_is_a_404(): void
    {
        $this->portal->shouldReceive('pet')->once()->andReturn(null);

        $this->expectException(RecordException::class);
        $this->expectExceptionMessage('Record not found.');
        $this->service->petPage($this->who(), 1, 'P999');
    }

    public function test_a_shared_file_goes_to_the_disk_by_the_row_the_portal_found(): void
    {
        $row = (object) ['id' => 3, 'path' => 'attachments/x.pdf', 'mime' => 'application/pdf',
            'original_name' => 'lab.pdf', 'size' => 10];
        $this->portal->shouldReceive('findSharedFile')->once()->with(Mockery::type(PortalOwner::class), 3)->andReturn($row);
        $this->attachments->shouldReceive('fileOf')->once()->with($row)->andReturn(['disk' => null, 'path' => 'attachments/x.pdf',
            'mime' => 'application/pdf', 'name' => 'lab.pdf', 'size' => 10]);
        // Never by its id through the clinic's own service, which is in a tenant.
        $this->attachments->shouldNotReceive('file');

        $this->assertSame('attachments/x.pdf', $this->service->sharedFile($this->who(), 3)['path']);
    }

    public function test_a_file_that_is_not_shared_with_them_is_a_404(): void
    {
        $this->portal->shouldReceive('findSharedFile')->once()->andReturn(null);
        $this->attachments->shouldNotReceive('fileOf');

        $this->expectException(RecordException::class);
        $this->service->sharedFile($this->who(), 3);
    }

    public function test_a_photo_is_read_by_the_pet_and_not_by_the_tick(): void
    {
        $row = (object) ['id' => 4, 'path' => 'attachments/p.jpg', 'mime' => 'image/jpeg', 'original_name' => 'p.jpg', 'size' => 9];
        $this->portal->shouldReceive('petPhoto')->once()->with(Mockery::type(PortalOwner::class), 1, 'P001')->andReturn($row);
        $this->attachments->shouldReceive('fileOf')->once()->with($row)->andReturn(['disk' => null, 'path' => 'attachments/p.jpg',
            'mime' => 'image/jpeg', 'name' => 'p.jpg', 'size' => 9]);

        $this->assertSame('image/jpeg', $this->service->petPhoto($this->who(), 1, 'P001')['mime']);
    }
}
