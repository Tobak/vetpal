<?php

namespace Tests\Unit\Services;

use App\Repositories\AppointmentRequestRepository;
use App\Repositories\OwnerEmailRepository;
use App\Repositories\PortalRepository;
use App\Repositories\RecordRepository;
use App\Services\AppointmentRequestService;
use App\Services\PortalPushService;
use App\Support\Registry;
use Tests\TestCase;

/**
 * The rules an appointment request obeys, with no database behind them.
 *
 * The one worth stating: a request carries a **part of the day** and no
 * hour, and the hours each part means are worked out from the Registry's own
 * clinic hours rather than written down twice — so the words an owner answers
 * in and the times the calendar offers cannot drift apart. That is the whole
 * reason the portal asks the way it does, and this is the test that keeps it
 * true if those hours are ever changed.
 */
class AppointmentRequestServiceTest extends TestCase
{
    private function service(): AppointmentRequestService
    {
        return new AppointmentRequestService(
            app(AppointmentRequestRepository::class),
            app(PortalRepository::class),
            app(RecordRepository::class),
            app(OwnerEmailRepository::class),
            app(PortalPushService::class),
        );
    }

    public function test_the_parts_of_a_day_span_the_clinic_hours_the_registry_sets(): void
    {
        [$open, $close] = Registry::get('appointments')['fields']['start_time']['hours'];
        $parts = AppointmentRequestService::parts();

        // Every option an owner may answer with is a part, and every part is an option.
        $this->assertSame(array_keys(Registry::get('appointment_requests')['fields']['part_of_day']['options']),
            array_keys($parts));
        // The three real ones tile the day end to end, with no gap and no overlap.
        $this->assertSame($open, $parts['morning'][0]);
        $this->assertSame($parts['morning'][1], $parts['midday'][0]);
        $this->assertSame($parts['midday'][1], $parts['evening'][0]);
        $this->assertSame($close, $parts['evening'][1]);
        // «Any time» is the whole of the clinic's day.
        $this->assertSame([$open, $close], $parts['any']);
    }

    public function test_the_parts_follow_the_registry_rather_than_being_written_twice(): void
    {
        $parts = AppointmentRequestService::parts();

        // As the Registry stands today: 08:00–20:00 in three equal pieces. The
        // assertion above is the rule; this one is what it currently comes to,
        // so a change to the hours is noticed here and in the three dictionaries.
        $this->assertSame([[8, 12], [12, 16], [16, 20]],
            [$parts['morning'], $parts['midday'], $parts['evening']]);
    }

    /**
     * The caps are the anti-spam half of this: without them an address a
     * clinic lists is a way to fill that clinic's queue, or to book a day in
     * 2074.
     */
    public function test_the_caps_are_the_ones_the_portal_promises(): void
    {
        $this->assertSame(5, AppointmentRequestService::MAX_PENDING);
        $this->assertSame(180, AppointmentRequestService::HORIZON_DAYS);
        // As long as the column holds, so a reason is cut and never refused.
        $this->assertSame(255, AppointmentRequestService::MAX_REASON);
    }

    /**
     * Nothing the service hands back carries the clinic's own `note`: one
     * shape serves the owner's pages and the clinic's dashboard, so anything
     * in it is something the owner would see.
     */
    public function test_what_is_handed_back_never_carries_the_clinics_own_note(): void
    {
        $row = (object) ['user_id' => 7, 'request_id' => 'X001', 'patient_id' => 'P001', 'patient_name' => null,
            'patient' => 'Λούνα', 'preferred_date' => '2026-11-24', 'second_date' => null, 'part_of_day' => 'morning',
            'urgency' => 'asap', 'reason' => 'Εμβόλιο', 'status' => 'pending', 'appointment_id' => null,
            'requested_at' => '2026-11-16 09:00:00', 'answered_at' => null, 'note' => 'ΜΟΝΟ ΓΙΑ ΤΟ ΙΑΤΡΕΙΟ'];

        $out = (new \ReflectionMethod(AppointmentRequestService::class, 'row'))
            ->invoke($this->service(), $row);

        $this->assertArrayNotHasKey('note', $out);
        $this->assertSame('Λούνα', $out['patient']);
        $this->assertSame('morning', $out['part_of_day']);
        // No hour anywhere in it: there is none to carry.
        $this->assertSame([], array_filter(array_keys($out), fn (string $k) => str_contains($k, 'time')));
    }

    /**
     * A pet that has been deleted leaves the request standing, under the name
     * it kept of it (the Registry's 'keeps_name') — so an ask still says what
     * it was about, as an appointment does.
     */
    public function test_a_request_reads_by_the_name_it_kept_of_a_deleted_pet(): void
    {
        $row = (object) ['user_id' => 7, 'request_id' => 'X001', 'patient_id' => null, 'patient_name' => 'Λούνα',
            'patient' => null, 'preferred_date' => '2026-11-24', 'second_date' => null, 'part_of_day' => 'any',
            'urgency' => 'whenever', 'reason' => null, 'status' => 'pending', 'appointment_id' => null,
            'requested_at' => null, 'answered_at' => null];

        $out = (new \ReflectionMethod(AppointmentRequestService::class, 'row'))
            ->invoke($this->service(), $row);

        $this->assertNull($out['patient_id'], 'no code to link to: the card is gone');
        $this->assertSame('Λούνα', $out['patient']);
    }
}
