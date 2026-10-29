<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Repositories\NotificationRepository;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * /api/notify/sms and /api/notify/email: telling an animal's owner about an
 * appointment or about one occurrence of a reminder, from the calendar and
 * the dashboard. Each channel is remembered on the row on its own, an SMS is
 * counted against what the clinic has, and an email costs nothing.
 */
class NotifyControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private object $patient;

    private string $appointment;

    private string $day;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->seedClinic(); // vet@example.com: a clinic
        $this->patient = $this->makePatient();
        $this->day = now()->addDay()->format('Y-m-d');
        $this->appointment = $this->create('appointments', ['patient_id' => $this->patient->patient_id,
            'start_time' => $this->day.' 09:00:00', 'status' => 'scheduled', 'reason' => 'Εμβόλιο'])->appointment_id;
    }

    private function notify(string $channel, array $body): TestResponse
    {
        return $this->api()->postJson("/api/notify/$channel", $body);
    }

    /** What the appointment remembers about each channel. */
    private function stamp(string $column): ?string
    {
        return Tenant::table('appointments')->where('appointment_id', $this->appointment)->value($column);
    }

    /**
     * An SMS about an appointment: counted against what the clinic has, the
     * appointment marked with the time, and sending it again on purpose
     * (the Resend button) replacing that time and costing another.
     */
    public function test_an_sms_about_an_appointment_is_counted_and_remembered(): void
    {
        $about = ['about' => 'appointment', 'id' => $this->appointment];

        // Nothing to send with: nothing counted, and nothing said to the owner.
        $this->notify('sms', $about)->assertUnprocessable()
            ->assertJsonPath('message', 'No SMS left to send. Order a package in your settings.');
        $untold = $this->stamp('sms_sent_at');
        $this->assertNull($untold);

        $this->api()->postJson('/api/user/sms', ['sms' => 100])->assertOk();
        $this->notify('sms', $about)->assertOk()
            ->assertJsonPath('message', 'SMS sent. 99 left.')
            ->assertJsonPath('about', 'appointment')->assertJsonPath('channel', 'sms')
            ->assertJsonPath('id', $this->appointment)->assertJsonPath('sms_left', 99);
        $first = $this->stamp('sms_sent_at');
        $this->assertNotNull($first);
        $this->assertNull($this->stamp('email_sent_at')); // one channel is not the other

        // Both lists show it from then on, to the minute.
        $this->api()->getJson('/api/dashboard')->assertOk()
            ->assertJsonPath('upcoming.0.sms_sent_at', substr($first, 0, 16))
            ->assertJsonPath('upcoming.0.email_sent_at', null);
        $this->api()->getJson('/api/calendar?week='.$this->day)->assertOk()
            ->assertJsonPath('appointments.0.sms_sent_at', substr($first, 0, 16));

        // Telling them again: the stamp is the last time, not the first, and it costs another.
        Tenant::table('appointments')->where('appointment_id', $this->appointment)->update(['sms_sent_at' => '2020-01-01 00:00:00']);
        $this->notify('sms', $about)->assertOk()->assertJsonPath('sms_left', 98);
        $this->assertNotSame('2020-01-01 00:00:00', $this->stamp('sms_sent_at'));
        $this->assertSame([100, 2], [(int) $this->user->fresh()->sms_credits, (int) $this->user->fresh()->sms_used]);

        // The email side of the same appointment is its own, and costs nothing.
        $this->notify('email', $about)->assertOk()->assertJsonPath('message', 'Email sent.')->assertJsonPath('sms_left', null);
        $this->assertNotNull($this->stamp('email_sent_at'));
        $this->assertSame(2, (int) $this->user->fresh()->sms_used);
    }

    /**
     * One occurrence of a reminder, and not the others; the stamp stays with
     * its date when the reminder is saved again and its occurrences are made
     * afresh.
     */
    public function test_a_reminders_occurrence_keeps_what_was_sent_for_its_date(): void
    {
        $this->api()->postJson('/api/records/reminders', ['patient_id' => $this->patient->patient_id,
            'title' => 'Εμβόλιο', 'start_date' => '2026-11-10', 'every_years' => '1'])->assertCreated();
        $occurrences = fn () => Tenant::table('notifications')->orderBy('due_date')->get(['id', 'due_date', 'sms_sent_at', 'email_sent_at'])->all();
        $first = $occurrences()[0];

        $this->notify('email', ['about' => 'notification', 'id' => $first->id])->assertOk()
            ->assertJsonPath('about', 'notification')->assertJsonPath('channel', 'email');
        $sent = $occurrences();
        $this->assertNotNull($sent[0]->email_sent_at);  // the date it was sent for
        $this->assertNull($sent[0]->sms_sent_at);       // by email only
        $this->assertNull($sent[1]->email_sent_at);     // and next year's is another occurrence
        $this->assertSame(0, (int) $this->user->fresh()->sms_used); // email is in every plan

        // The dashboard shows it on the day it is due.
        $this->api()->getJson('/api/dashboard?date=2026-11-10')->assertOk()
            ->assertJsonPath('notifications.0.email_sent_at', substr((string) $sent[0]->email_sent_at, 0, 16))
            ->assertJsonPath('notifications.0.sms_sent_at', null);

        // Saving the reminder again throws its occurrences away and makes them
        // afresh: the one still falling on that date was still sent for.
        $reminder = (array) Tenant::table('reminders')->first();
        $this->api()->putJson("/api/records/reminders/{$reminder['reminder_id']}", ['title' => 'Εμβόλιο (ετήσιο)'] + $reminder)->assertOk();
        $after = $occurrences();
        $this->assertSame('2026-11-10', $after[0]->due_date);
        $this->assertSame($sent[0]->email_sent_at, $after[0]->email_sent_at);
        $this->assertNull($after[1]->email_sent_at);

        // A date the reminder no longer falls on takes its stamp with it.
        app(NotificationRepository::class)->replaceForReminder($reminder['reminder_id'], $this->patient->patient_id, ['2026-12-01']);
        $moved = $occurrences();
        $this->assertCount(1, $moved);
        $this->assertSame(['2026-12-01', null], [$moved[0]->due_date, $moved[0]->email_sent_at]);
    }

    /** Only this clinic's own rows, only the two things we can send about, and only with a login. */
    public function test_nothing_else_can_be_notified(): void
    {
        $this->api()->postJson('/api/user/sms', ['sms' => 100])->assertOk();
        // Another clinic, with two appointments: every clinic numbers from A001, so
        // the second one's ID is one this clinic doesn't have at all.
        $other = $this->otherClinic();
        $theirs = Tenant::act($other->id, function () {
            $patient = $this->create('patients', ['owner_id' => $this->create('owners', ['name' => 'Άλλος'])->owner_id,
                'name' => 'Ρεξ', 'species_id' => $this->speciesId('Dog')])->patient_id;
            $appointment = fn (string $time) => $this->create('appointments',
                ['patient_id' => $patient, 'start_time' => $this->day.' '.$time, 'status' => 'scheduled'])->appointment_id;
            $appointment('10:00:00');

            return $appointment('11:00:00');
        });
        $this->assertNotSame($this->appointment, $theirs);

        // Another clinic's appointment, and one that doesn't exist: not found.
        $this->notify('sms', ['about' => 'appointment', 'id' => $theirs])->assertNotFound();
        $this->notify('sms', ['about' => 'appointment', 'id' => 'A999'])->assertNotFound();
        $this->notify('sms', ['about' => 'notification', 'id' => 99999])->assertNotFound();

        // Anything else is refused before a single SMS is counted.
        $refused = [
            ['about' => 'owner', 'id' => 'O001'],
            ['about' => 'appointment', 'id' => ''],
            ['about' => 'appointment'],
            ['id' => $this->appointment],
            ['about' => 'appointment', 'id' => str_repeat('A', 31)],
            ['about' => ['appointment'], 'id' => $this->appointment],
        ];
        foreach ($refused as $bad) {
            $this->notify('sms', $bad)->assertUnprocessable()
                ->assertJsonPath('message', 'Nothing to send: this is not an appointment or a reminder we know.');
        }
        // Nothing was sent and nothing was counted, by either channel.
        $this->assertSame([100, 0], [(int) $this->user->fresh()->sms_credits, (int) $this->user->fresh()->sms_used]);
        $this->assertNull($this->stamp('sms_sent_at'));
        $this->assertNull($this->stamp('email_sent_at'));
        $this->assertNull(Tenant::act($other->id, fn () => Tenant::table('appointments')->where('appointment_id', $theirs)->value('sms_sent_at')));

        // There are two channels, and they are the two routes.
        $this->api()->postJson('/api/notify/viber', ['about' => 'appointment', 'id' => $this->appointment])->assertNotFound();
        // And not without a login.
        $this->app['auth']->forgetGuards(); // the test's app instance keeps the resolved user otherwise
        $this->postJson('/api/notify/sms', ['about' => 'appointment', 'id' => $this->appointment])->assertUnauthorized();
        $this->postJson('/api/notify/email', ['about' => 'appointment', 'id' => $this->appointment])->assertUnauthorized();
    }
}
