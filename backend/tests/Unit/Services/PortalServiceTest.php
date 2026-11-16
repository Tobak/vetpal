<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Repositories\PortalRepository;
use App\Services\AppointmentRequestService;
use App\Services\AttachmentService;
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

    private PortalService $service;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->portal = Mockery::mock(PortalRepository::class);
        $this->accounts = Mockery::mock(PortalAccountService::class);
        $this->attachments = Mockery::mock(AttachmentService::class);
        $this->requests = Mockery::mock(AppointmentRequestService::class);
        $this->service = new PortalService($this->portal, $this->accounts, $this->attachments, $this->requests);
    }

    private function who(): PortalOwner
    {
        return PortalOwner::of('maria@example.com', [
            (object) ['user_id' => 1, 'owner_id' => 'O001', 'clinic' => 'A', 'clinic_email' => 'a@example.com'],
            (object) ['user_id' => 7, 'owner_id' => 'O004', 'clinic' => 'B', 'clinic_email' => 'b@example.com'],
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
        $this->portal->shouldReceive('dueReminders')->once()->with($who, null, PortalService::AHEAD)->andReturn([]);
        $this->portal->shouldReceive('sharedFiles')->once()->with($who, null, PortalService::FILES)->andReturn([]);
        // What they have asked for, across every practice: the first page's
        // other half of «what is coming».
        $this->requests->shouldReceive('theirs')->once()->with($who)->andReturn([]);

        $home = $this->service->home($who);

        $this->assertSame('Λούνα', $home['pets'][0]['name']);
        $this->assertSame(1, $home['pets'][0]['clinic_id']);
        $this->assertSame(19, $home['pets'][0]['photo_id']);
        $this->assertSame([['id' => 1, 'name' => 'A', 'email' => 'a@example.com'],
            ['id' => 7, 'name' => 'B', 'email' => 'b@example.com']], $home['clinics']);
    }

    public function test_a_pets_page_asks_about_that_clinic_alone(): void
    {
        $who = $this->who();
        $this->portal->shouldReceive('pet')->once()->with($who, 7, 'P003')->andReturn($this->pet(7, 'P003'));
        // Everything else is asked of the one clinic, not of both.
        $atB = Mockery::on(fn (PortalOwner $o) => $o->pairs() === [['user_id' => 7, 'owner_id' => 'O004']]);
        $this->portal->shouldReceive('appointments')->once()->with($atB, 'P003', true, PortalService::ROWS)->andReturn([]);
        $this->portal->shouldReceive('appointments')->once()->with($atB, 'P003', false, PortalService::ROWS)->andReturn([]);
        $this->portal->shouldReceive('dueReminders')->once()->with($atB, 'P003', PortalService::ROWS)->andReturn([]);
        $this->portal->shouldReceive('visits')->once()->with($atB, 'P003', PortalService::ROWS)->andReturn([]);
        // What it is taking today, asked for with the app's own day.
        $this->portal->shouldReceive('currentMedications')->once()
            ->with($atB, 'P003', CarbonImmutable::today()->format('Y-m-d'), PortalService::ROWS)->andReturn([]);
        $this->portal->shouldReceive('prescriptions')->once()->with($atB, 'P003', PortalService::ROWS)->andReturn([]);
        // No prescriptions, so no medicines to ask for either.
        $this->portal->shouldReceive('prescriptionItems')->once()->with([], PortalService::ROWS * PortalService::MEDICINES)->andReturn([]);
        $this->portal->shouldReceive('sharedFiles')->once()->with($atB, 'P003', PortalService::FILES)->andReturn([]);
        // The requests are narrowed to the one clinic and the one pet as well.
        $this->requests->shouldReceive('theirs')->once()->with($atB, 'P003')->andReturn([]);

        $page = $this->service->petPage($who, 7, 'P003');

        $this->assertSame('P003', $page['pet']['id']);
        $this->assertSame(['id' => 7, 'name' => 'B', 'email' => 'b@example.com'], $page['clinic']);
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
