<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\VetInviteRepository;
use App\Services\VetInviteService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * When the vet's button may be pressed, and what is refused before anything
 * is sent — with the appointment read from a mocked repository.
 */
class VetInviteServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Carbon::setTestNow('2026-11-20 10:00:00');
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function row(array $overrides = []): object
    {
        return (object) ($overrides + ['appointment_id' => 'A001', 'start_time' => '2026-11-25 11:00:00', 'end_time' => null,
            'status' => 'scheduled', 'reason' => null, 'vet_invited_at' => null, 'patient_name' => null, 'patient' => 'Λούνα',
            'owner' => 'Μαρία', 'veterinarian_id' => 'V001', 'vet' => 'Γιώργος', 'vet_email' => 'giorgos@example.com',
            'room_name' => null, 'room' => 'Αίθουσα 1', 'vet_invited_to' => null, 'vet_invited_name' => null]);
    }

    private function service(?object $row): VetInviteService
    {
        /** @var MockInterface&VetInviteRepository $rows */
        $rows = Mockery::mock(VetInviteRepository::class);
        $rows->shouldReceive('find')->andReturn($row);
        $rows->shouldNotReceive('stamp');

        return new VetInviteService($rows);
    }

    public function test_a_scheduled_appointment_ahead_with_a_vet_who_has_an_email_can_be_sent(): void
    {
        $this->assertSame(['vet' => 'Γιώργος', 'reach' => true, 'can' => true, 'cancel' => false, 'invited_at' => null, 'invited_vet' => null, 'same' => false, 'withdraw' => false],
            VetInviteService::stateOf($this->row()));
    }

    public function test_a_vet_without_an_email_is_not_reached(): void
    {
        $state = VetInviteService::stateOf($this->row(['vet_email' => '']));
        $this->assertFalse($state['reach']);
        $this->assertFalse($state['can']);
    }

    public function test_a_passed_or_completed_appointment_cannot_be_sent(): void
    {
        $this->assertFalse(VetInviteService::stateOf($this->row(['start_time' => '2026-11-19 11:00:00']))['can']);
        $this->assertFalse(VetInviteService::stateOf($this->row(['status' => 'completed']))['can']);
    }

    /** Cancelled: only where the vet had it — then the cancellation is what goes. */
    public function test_a_cancelled_appointment_is_sent_only_after_an_invitation(): void
    {
        $this->assertFalse(VetInviteService::stateOf($this->row(['status' => 'cancelled']))['can']);
        $sent = VetInviteService::stateOf($this->row(['status' => 'cancelled', 'vet_invited_at' => '2026-11-19 09:00:00']));
        $this->assertTrue($sent['can']);
        $this->assertTrue($sent['cancel']);
        $this->assertSame('2026-11-19 09:00', $sent['invited_at']);
    }

    /** Sent to one vet and given to another: the one who has it is who a cancellation reaches. */
    public function test_after_a_change_of_vet_the_one_who_has_it_is_not_the_one_on_it(): void
    {
        $state = VetInviteService::stateOf($this->row(['vet_invited_at' => '2026-11-19 09:00:00',
            'vet_invited_to' => 'old@example.com', 'vet_invited_name' => 'Παλιός', 'vet' => 'Νέα', 'vet_email' => 'new@example.com']));

        $this->assertSame('Παλιός', $state['invited_vet']);
        $this->assertFalse($state['same']);
        $this->assertTrue($state['withdraw']);

        // The same vet, the address written another way: still the same.
        $this->assertTrue(VetInviteService::stateOf($this->row(['vet_invited_at' => '2026-11-19 09:00:00',
            'vet_invited_to' => 'Giorgos@Example.com']))['same']);
    }

    /** @return array<string, array{0: array<string, ?string>, 1: string}> */
    public static function refusals(): array
    {
        return [
            'no vet' => [['veterinarian_id' => null, 'vet' => null, 'vet_email' => null], 'This appointment has no vet.'],
            'no email' => [['vet_email' => null], 'This vet has no email on their card, so no invitation can be sent.'],
            'passed' => [['start_time' => '2026-11-19 11:00:00'], 'That has already passed: nothing is sent about it now.'],
            'no-show' => [['status' => 'no_show'], 'Only a scheduled appointment can be sent to the vet.'],
            'cancelled, never sent' => [['status' => 'cancelled'], 'The vet was never sent this appointment, so there is nothing to call off.'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_what_cannot_be_sent_is_refused_and_nothing_goes(array $overrides, string $message): void
    {
        try {
            $this->service($this->row($overrides))->send(new User, 'A001');
            $this->fail('it was sent');
        } catch (RecordException $e) {
            $this->assertSame([$message], $e->errors);
        }
        Mail::assertNothingSent();
    }

    public function test_an_appointment_this_clinic_has_not_got_is_not_found(): void
    {
        $this->expectException(RecordException::class);
        $this->service(null)->send(new User, 'A999');
    }
}
