<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Mail\OwnerNotice;
use App\Models\User;
use App\Repositories\NotificationRepository;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\PendingMail;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\Mime\Email;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * /api/notify/sms and /api/notify/email: telling an animal's owner about an
 * appointment or about one occurrence of a reminder, from the calendar and
 * the dashboard. Each channel is remembered on the row on its own, an SMS is
 * counted against what the clinic has, and an email costs nothing.
 *
 * And telling them that it is off: /api/notify/offer/{table}/{id} is what the
 * question before cancelling or deleting one may put, and
 * DELETE /api/records/… ?notify= what it does.
 *
 * And /api/notify/state/{table}/{id} is what a saved record's own card draws
 * the same two buttons from, so the owner can be told from the record itself.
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

        $this->buySms(100);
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
        // The dates here are written out, and nothing is ever sent about a day that
        // has passed — so the test stands on the morning before the first of them
        // rather than on whatever day it is run (SKILLS §6).
        $this->travelTo('2026-11-09 08:00:00');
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

    /**
     * An appointment moved to another time — dragged on the calendar or saved
     * from the form — is not the one the owner was told about any more, so
     * what they were told is forgotten and both ends offer to tell them again.
     * Moved to another pet it is another owner, who has heard nothing. Change
     * anything else about it and it is still the appointment they know of
     * (App\Listeners\ForgetNotified).
     */
    public function test_a_moved_appointment_forgets_that_the_owner_was_told(): void
    {
        $stored = fn () => (array) Tenant::table('appointments')->where('appointment_id', $this->appointment)->first();
        $stamps = fn () => [$this->stamp('sms_sent_at'), $this->stamp('email_sent_at')];
        $tell = function () {
            Tenant::table('appointments')->where('appointment_id', $this->appointment)
                ->update(['sms_sent_at' => '2026-01-01 08:00:00', 'email_sent_at' => '2026-01-01 08:00:00']);
        };

        // Saved with another reason, at the same time: they were told about this one.
        $tell();
        $this->api()->putJson("/api/records/appointments/{$this->appointment}",
            ['reason' => 'Εμβόλιο και εξέταση'] + $stored())->assertOk();
        $this->assertSame(['2026-01-01 08:00:00', '2026-01-01 08:00:00'], $stamps());

        // Dragged to another hour on the calendar: both stamps go.
        $this->api()->patchJson("/api/calendar/appointments/{$this->appointment}",
            ['start_time' => $this->day.' 11:00'])->assertOk();
        $this->assertSame([null, null], $stamps());

        // And saved from the form with another time, the same way.
        $tell();
        $this->api()->putJson("/api/records/appointments/{$this->appointment}",
            ['start_time' => $this->day.' 12:00:00'] + $stored())->assertOk();
        $this->assertSame([null, null], $stamps());

        // Moved to another pet: its owner has heard nothing about it.
        $tell();
        $other = $this->makePatient(['name' => 'Μαξ']);
        $this->api()->putJson("/api/records/appointments/{$this->appointment}",
            ['patient_id' => $other->patient_id] + $stored())->assertOk();
        $this->assertSame([null, null], $stamps());
    }

    /**
     * Nothing is sent about something that has already passed, and nothing is
     * sent where the owner can't be reached that way: no email without an
     * email, no SMS without a Greek or Cypriot mobile (App\Support\Notifiable).
     */
    public function test_nothing_is_sent_into_the_past_or_at_an_owner_we_cant_reach(): void
    {
        $this->buySms(100);

        // Yesterday's appointment: there is nothing to tell them about now.
        $past = $this->create('appointments', ['patient_id' => $this->patient->patient_id,
            'start_time' => now()->subDay()->format('Y-m-d H:i:s'), 'status' => 'scheduled'])->appointment_id;
        foreach (['sms', 'email'] as $channel) {
            $this->notify($channel, ['about' => 'appointment', 'id' => $past])->assertUnprocessable()
                ->assertJsonPath('message', 'That has already passed: nothing is sent about it now.');
        }

        // A reminder's day counts until it is over, and yesterday's is gone.
        $this->api()->postJson('/api/records/reminders', ['patient_id' => $this->patient->patient_id,
            'title' => 'Αποπαρασίτωση', 'start_date' => now()->subDay()->format('Y-m-d')])->assertCreated();
        $yesterday = (int) Tenant::table('notifications')->orderBy('due_date')->value('id');
        $this->notify('email', ['about' => 'notification', 'id' => $yesterday])->assertUnprocessable()
            ->assertJsonPath('message', 'That has already passed: nothing is sent about it now.');

        // The owner keeps only a landline: no SMS, while the email still goes.
        Tenant::table('owners')->update(['phone' => '2109876543']);
        $this->notify('sms', ['about' => 'appointment', 'id' => $this->appointment])->assertUnprocessable()
            ->assertJsonPath('message', 'This owner has no Greek or Cypriot mobile number, so no SMS can be sent.');
        $this->notify('email', ['about' => 'appointment', 'id' => $this->appointment])->assertOk();

        // And with no email at all, no email either — while a Cypriot mobile texts fine.
        Tenant::table('owners')->update(['email' => null, 'phone' => '35799123456']);
        $this->notify('email', ['about' => 'appointment', 'id' => $this->appointment])->assertUnprocessable()
            ->assertJsonPath('message', 'This owner has no email, so nothing can be sent by email.');
        $this->notify('sms', ['about' => 'appointment', 'id' => $this->appointment])->assertOk()
            ->assertJsonPath('sms_left', 99);

        // Nothing refused was counted or marked: one SMS and one email went, no more.
        $this->assertSame(1, (int) $this->user->fresh()->sms_used);
        $this->assertNotNull($this->stamp('sms_sent_at'));
        $this->assertNotNull($this->stamp('email_sent_at'));
        $this->assertNull(Tenant::table('appointments')->where('appointment_id', $past)->value('sms_sent_at'));
        $this->assertNull(Tenant::table('notifications')->where('id', $yesterday)->value('email_sent_at'));

        // The lists say so before a click: that past appointment offers neither channel.
        $upcoming = $this->api()->getJson('/api/dashboard?date='.now()->subDay()->format('Y-m-d'))->assertOk()->json('upcoming');
        $this->assertSame([false, false], [$upcoming[0]['can_sms'], $upcoming[0]['can_email']]);
        // Whether a channel reaches this owner at all is a separate answer, because the
        // two are shown differently: the SMS icon is still drawn and disabled (they do
        // have a mobile, the time is what has gone), the email one isn't drawn at all.
        $this->assertSame([true, false], [$upcoming[0]['reach_sms'], $upcoming[0]['reach_email']]);
    }

    /**
     * An owner who has said no on their card (owners.notify) is told nothing
     * either way, however well they could be reached: a single message is
     * refused, the buttons are drawn disabled and say why, and a whole day's
     * sending passes them by without counting them.
     */
    public function test_an_owner_who_said_no_is_told_nothing(): void
    {
        $today = $this->thisMorning();
        $this->buySms(100);
        $this->sayOnTheCard('no');

        foreach (['sms', 'email'] as $channel) {
            $this->notify($channel, ['about' => 'appointment', 'id' => $this->appointment])->assertUnprocessable()
                ->assertJsonPath('message', 'This owner does not want SMS or email notifications.');
        }
        $this->assertSame(0, (int) $this->user->fresh()->sms_used);
        $this->assertNull($this->stamp('sms_sent_at'));

        $state = $this->state();
        $this->assertSame([false, false, true, true, true],
            [$state['can_sms'], $state['can_email'], $state['reach_sms'], $state['reach_email'], $state['opted_out']]);
        $upcoming = $this->api()->getJson('/api/dashboard?date='.$today)->assertOk()->json('upcoming');
        $this->assertSame([false, true], [$upcoming[0]['can_sms'], $upcoming[0]['opted_out']]);

        $this->assertSame(['messages' => 0, 'fallback' => 0], $this->pending($today)['sms']);
        $this->sendAll('email', ['date' => $today, 'fallback' => true])->assertOk()
            ->assertJsonPath('sms', 0)->assertJsonPath('email', 0);

        // Said yes again, and everything is back as it was.
        $this->sayOnTheCard('yes');
        $this->assertFalse($this->state()['opted_out']);
        $this->notify('sms', ['about' => 'appointment', 'id' => $this->appointment])->assertOk();
    }

    /** The owner's card saved as the form saves it, whole, with what they said about messages. */
    private function sayOnTheCard(string $notify): void
    {
        $owner = Tenant::table('owners')->where('owner_id', $this->patient->owner_id)->first();
        $this->api()->putJson('/api/records/owners/'.$owner->owner_id, ['name' => $owner->name,
            'email' => $owner->email, 'phone' => $owner->phone, 'notify' => $notify])->assertOk();
        $this->assertSame($notify, Tenant::table('owners')->where('owner_id', $owner->owner_id)->value('notify'));
    }

    /** Only this clinic's own rows, only the two things we can send about, and only with a login. */
    public function test_nothing_else_can_be_notified(): void
    {
        $this->buySms(100);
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

    /**
     * What the question before calling this appointment off may offer — or
     * before moving it, when $at is the time it would be moved to.
     */
    private function offer(?string $id = null, ?string $at = null): array
    {
        $url = '/api/notify/offer/appointments/'.($id ?? $this->appointment);

        return $this->api()->getJson($at === null ? $url : $url.'?at='.urlencode($at))->assertOk()->json();
    }

    /**
     * Calling an appointment off. The question is only put where the owner has
     * already been told about it some way — there is no point telling them it
     * is off if they never heard it was on — and only for the channels that can
     * still reach them.
     */
    public function test_only_an_owner_already_told_is_offered_and_only_where_we_reach_them(): void
    {
        $none = ['sms' => false, 'email' => false];

        // Never told about it: nothing on offer, reachable owner or not.
        $this->assertSame($none, $this->offer());

        // Told by email: both channels are on offer now, as both reach this owner.
        $this->notify('email', ['about' => 'appointment', 'id' => $this->appointment])->assertOk();
        $this->assertSame(['sms' => true, 'email' => true], $this->offer());

        // A landline is not textable, and without an email there is no email.
        Tenant::table('owners')->update(['phone' => '2109876543']);
        $this->assertSame(['sms' => false, 'email' => true], $this->offer());
        Tenant::table('owners')->update(['phone' => '6941234567', 'email' => null]);
        $this->assertSame(['sms' => true, 'email' => false], $this->offer());
        Tenant::table('owners')->update(['email' => 'maria@example.com']);

        // Cancelled, and still offered: that is the moment the owner is told.
        Tenant::table('appointments')->where('appointment_id', $this->appointment)->update(['status' => 'cancelled']);
        $this->assertSame(['sms' => true, 'email' => true], $this->offer());

        // What has passed is past telling, however well the owner was told.
        $past = $this->create('appointments', ['patient_id' => $this->patient->patient_id,
            'start_time' => now()->subDay()->format('Y-m-d H:i:s'), 'status' => 'scheduled',
            'sms_sent_at' => now()->subDays(2)->format('Y-m-d H:i:s')])->appointment_id;
        $this->assertSame($none, $this->offer($past));

        // Nothing is ever sent about the other tables, or about another clinic's rows.
        $this->assertSame($none, $this->api()->getJson('/api/notify/offer/patients/'.$this->patient->patient_id)->assertOk()->json());
        $this->assertSame($none, $this->offer('A999'));
        $this->api()->getJson('/api/notify/offer/nope/A001')->assertNotFound();
        // Asking costs nothing: no SMS was counted and no stamp was written.
        $this->assertSame(0, (int) $this->user->fresh()->sms_used);
    }

    /**
     * Buy a package of SMS the way a clinic does: picking one only makes an
     * order, and the payment is what credits the account
     * (App\Services\OrderService). Nothing here is about buying — it is what
     * these tests need in the account before anything can be sent.
     */
    private function buySms(int $sms): void
    {
        $token = $this->api()->postJson('/api/user/sms', ['sms' => $sms])->assertOk()->json('order.token');
        $this->api()->postJson("/api/user/orders/$token/pay")->assertOk();
    }

    /** What a record's own card draws its two buttons from (GET /notify/state). */
    private function state(string $table = 'appointments', ?string $id = null): mixed
    {
        return $this->api()->getJson('/api/notify/state/'.$table.'/'.($id ?? $this->appointment))->assertOk()->json('data');
    }

    /**
     * A saved appointment's own card carries the same two buttons as the
     * calendar and the dashboard. Unlike the question before a change, it asks
     * nothing about whether the owner has been told before: the card is where
     * they are told in the first place.
     */
    public function test_a_records_own_card_is_given_the_same_buttons_as_the_lists(): void
    {
        $state = $this->state();
        $this->assertSame('appointment', $state['about']);
        $this->assertSame($this->appointment, $state['id']);
        $this->assertSame($this->day.' 09:00', $state['due_at']); // to the minute, as a tick is
        $this->assertSame('Λούνα', $state['patient']);
        $this->assertSame('Μαρία Παπαδοπούλου', $state['owner']);
        $this->assertSame('Εμβόλιο', $state['detail']);
        $this->assertNull($state['sms_sent_at']);
        $this->assertNull($state['email_sent_at']);
        $this->assertSame(['can_sms' => true, 'can_email' => true, 'reach_sms' => true, 'reach_email' => true,
            'email_unconfirmed' => false], array_intersect_key($state, array_flip(['can_sms', 'can_email', 'reach_sms', 'reach_email', 'email_unconfirmed'])));
        // The same owner, never told, is offered nothing before a change to it.
        $this->assertSame(['sms' => false, 'email' => false], $this->offer());

        // Told by email: the card shows the tick to the minute, as both lists do.
        $this->notify('email', ['about' => 'appointment', 'id' => $this->appointment])->assertOk();
        $this->assertSame(substr((string) $this->stamp('email_sent_at'), 0, 16), $this->state()['email_sent_at']);

        // A landline is not textable, so that button isn't drawn at all; an address
        // waiting to be confirmed is drawn and disabled, and says which reason it is.
        Tenant::table('owners')->update(['phone' => '2109876543', 'email_confirmed_as' => null]);
        $state = $this->state();
        $this->assertFalse($state['reach_sms']);
        $this->assertTrue($state['reach_email']);
        $this->assertFalse($state['can_email']);
        $this->assertTrue($state['email_unconfirmed']);

        // What has passed is past telling: the owner is still reachable, the buttons
        // are not pressable.
        Tenant::table('owners')->update(['phone' => '306900000001', 'email_confirmed_as' => 'maria@example.com']);
        $past = $this->create('appointments', ['patient_id' => $this->patient->patient_id,
            'start_time' => now()->subDay()->format('Y-m-d H:i:s'), 'status' => 'scheduled'])->appointment_id;
        $state = $this->state('appointments', $past);
        $this->assertSame(['can_sms' => false, 'can_email' => false, 'reach_sms' => true, 'reach_email' => true],
            array_intersect_key($state, array_flip(['can_sms', 'can_email', 'reach_sms', 'reach_email'])));

        // Cancelled, and the card has no part for it at all: the one message still
        // worth sending about it is that it is off, which cancelling itself offered
        // — and which the calendar and the dashboard don't show either.
        Tenant::table('appointments')->where('appointment_id', $this->appointment)->update(['status' => 'cancelled']);
        $this->assertNull($this->state());
        // The question before a change still asks, that being the moment they are told.
        $this->assertSame(['sms' => true, 'email' => true], $this->offer());
        Tenant::table('appointments')->where('appointment_id', $this->appointment)->update(['status' => 'scheduled']);
        $this->assertNotNull($this->state());

        // Nothing is ever sent about the other tables, or about another clinic's rows,
        // and a card with no part for it is told so plainly.
        $this->assertNull($this->state('patients', $this->patient->patient_id));
        $this->assertNull($this->state('reminders', 'R001'));
        $this->assertNull($this->state('appointments', 'A999'));
        $this->api()->getJson('/api/notify/state/nope/A001')->assertNotFound();
        // Asking costs nothing: only the one email above went, and no SMS was counted.
        $this->assertSame(0, (int) $this->user->fresh()->sms_used);
    }

    /**
     * The question before a *move* is asked of the time it is being moved to,
     * not of the one being left behind: an appointment whose hour has gone is
     * past telling where it stands, and worth writing about the moment it is
     * taken to a time that is still ahead.
     */
    public function test_a_move_is_offered_by_the_time_it_is_moved_to(): void
    {
        $both = ['sms' => true, 'email' => true];
        $none = ['sms' => false, 'email' => false];
        $told = now()->subDays(2)->format('Y-m-d H:i:s');
        $past = $this->create('appointments', ['patient_id' => $this->patient->patient_id,
            'start_time' => now()->subHour()->format('Y-m-d H:i:s'), 'status' => 'scheduled',
            'sms_sent_at' => $told, 'email_sent_at' => $told])->appointment_id;

        // Where it stands: gone, and nothing on offer.
        $this->assertSame($none, $this->offer($past));

        // Moved to tomorrow: both channels, in either way of writing the time.
        $tomorrow = now()->addDay()->format('Y-m-d');
        $this->assertSame($both, $this->offer($past, $tomorrow.' 09:00'));
        $this->assertSame($both, $this->offer($past, $tomorrow.'T09:00'));
        $this->assertSame($both, $this->offer($past, $tomorrow.' 09:00:00'));

        // Moved further into the past: still nothing.
        $this->assertSame($none, $this->offer($past, now()->subDays(3)->format('Y-m-d H:i')));

        // An owner nobody told hears nothing about the new time either.
        $this->assertSame($none, $this->offer($this->appointment, $tomorrow.' 09:00'));

        // Anything that isn't a time is ignored, and the stored one answers.
        foreach (['', 'tomorrow', '2026-02-30 09:00', '09:00', $tomorrow.' 25:00'] as $nonsense) {
            $this->assertSame($none, $this->offer($past, $nonsense), $nonsense);
        }
        // And asking still costs nothing.
        $this->assertSame(0, (int) $this->user->fresh()->sms_used);
    }

    /**
     * Deleting an appointment tells the owner it is off — once it is really
     * gone, and only through the channels the question was allowed to offer.
     */
    public function test_deleting_an_appointment_tells_the_owner_once_it_is_gone(): void
    {
        $this->buySms(100);
        $delete = fn (string $id, string $notify = '') => $this->api()
            ->deleteJson("/api/records/appointments/$id".($notify === '' ? '' : "?notify=$notify"));

        // A channel that was never on offer sends nothing: this owner has not
        // been told about this appointment at all.
        $untold = $this->create('appointments', ['patient_id' => $this->patient->patient_id,
            'start_time' => $this->day.' 08:00:00', 'status' => 'scheduled'])->appointment_id;
        $delete($untold, 'sms,email')->assertOk()
            ->assertJsonPath('message', 'Appointment deleted.')
            ->assertJsonPath('sent', [])->assertJsonPath('sms_left', null);
        $this->assertSame(0, (int) $this->user->fresh()->sms_used);

        // An hour that has gone is no longer a reason to keep it [249]: a
        // scheduled appointment goes whenever it was. Nothing is **sent** about
        // it, though — the owner was told of an hour that has passed, and there
        // is nothing left to tell them off (App\Support\Notifiable), so the SMS
        // is not spent either.
        $started = $this->create('appointments', ['patient_id' => $this->patient->patient_id,
            'start_time' => now()->subHour()->format('Y-m-d H:i:s'), 'status' => 'scheduled',
            'sms_sent_at' => now()->subDay()->format('Y-m-d H:i:s')])->appointment_id;
        $delete($started, 'sms')->assertOk()->assertJsonPath('sent', []);
        $this->assertSame(0, Tenant::table('appointments')->where('appointment_id', $started)->count());
        $this->assertSame(0, (int) $this->user->fresh()->sms_used);

        // The owner was told about this one, so both channels go out with the delete.
        $this->notify('sms', ['about' => 'appointment', 'id' => $this->appointment])->assertOk();
        $delete($this->appointment, 'sms,email')->assertOk()
            ->assertJsonPath('message', 'Appointment deleted. SMS sent. 98 left. Email sent.')
            ->assertJsonPath('sent', ['sms', 'email'])->assertJsonPath('unpaid', false)->assertJsonPath('sms_left', 98);
        $this->assertSame(0, Tenant::table('appointments')->where('appointment_id', $this->appointment)->count());
        $this->assertSame(2, (int) $this->user->fresh()->sms_used);
    }

    /** An owner reachable this way or that, with a pet of their own, for a day's sending. */
    /**
     * An owner with a pet. The address, where there is one, is one they have
     * confirmed: nothing is emailed to an address nobody has confirmed
     * (App\Services\OwnerEmailService), and that is tested on its own.
     */
    private function owner(string $name, string $phone, ?string $email): string
    {
        $owner = $this->create('owners', ['name' => $name, 'phone' => $phone, 'email' => $email,
            'email_confirmed_as' => $email, 'email_confirmed_at' => $email === null ? null : now()->format('Y-m-d H:i:s')])->owner_id;

        return $this->create('patients', ['owner_id' => $owner, 'name' => "Ζώο $name", 'species_id' => $this->speciesId('Dog')])->patient_id;
    }

    /**
     * setUp's appointment is tomorrow's, which a day's sending now reaches
     * (App\Services\NotifyService::APPOINTMENT_DAYS). Out of the way where a
     * test counts the owners it made itself; the window is pinned on its own
     * in test_a_whole_days_messages_go_out_at_once.
     */
    private function dropTomorrows(): void
    {
        Tenant::table('appointments')->where('appointment_id', $this->appointment)->delete();
    }

    /** Morning, so the day's own appointments are still ahead of us whenever the suite is run. */
    private function thisMorning(): string
    {
        $this->travelTo(now()->startOfDay()->addHours(8));

        return now()->format('Y-m-d');
    }

    /** What the dashboard says the two buttons would send from $date, for one vet or for all. */
    private function pending(string $date, string $vet = ''): array
    {
        return $this->api()->getJson('/api/dashboard?date='.$date.'&vet='.$vet)->assertOk()->json('notify');
    }

    private function sendAll(string $channel, array $body): TestResponse
    {
        return $this->api()->postJson("/api/notify/all/$channel", $body);
    }

    /**
     * A whole day at once: everyone not told yet about the appointments of
     * that day and the next, and about the reminders due over the five days
     * from it — counted on the dashboard before a button is pressed, and sent
     * by the same rules.
     *
     * Tomorrow's go out today on purpose (NotifyService::APPOINTMENT_DAYS):
     * an owner told on the morning of their appointment has no time left to
     * move it. The day after tomorrow's is the boundary and stays untouched.
     */
    public function test_a_whole_days_messages_go_out_at_once(): void
    {
        $today = $this->thisMorning();
        $this->buySms(100);
        // Two of today's, beside the one from setUp, which is tomorrow's and inside the window.
        foreach (['09:00:00', '11:00:00'] as $time) {
            $this->create('appointments', ['patient_id' => $this->patient->patient_id,
                'start_time' => "$today $time", 'status' => 'scheduled']);
        }
        $later = $this->create('appointments', ['patient_id' => $this->patient->patient_id,
            'start_time' => now()->addDays(2)->format('Y-m-d').' 09:00:00', 'status' => 'scheduled'])->appointment_id;
        // A cancelled one is not reminded of, however near it is.
        $cancelled = $this->create('appointments', ['patient_id' => $this->patient->patient_id,
            'start_time' => "$today 12:00:00", 'status' => 'cancelled'])->appointment_id;
        // A reminder on the last day of the week the sending reaches [307], and one
        // the day after it.
        $this->api()->postJson('/api/records/reminders', ['patient_id' => $this->patient->patient_id,
            'title' => 'Εμβόλιο', 'start_date' => now()->addDays(7)->format('Y-m-d')])->assertCreated();
        $this->api()->postJson('/api/records/reminders', ['patient_id' => $this->patient->patient_id,
            'title' => 'Αποπαρασίτωση', 'start_date' => now()->addDays(8)->format('Y-m-d')])->assertCreated();

        // Three appointments — two of today's and tomorrow's — and one reminder,
        // and this owner is reachable either way.
        $this->assertSame(['date' => $today, 'appointments_until' => now()->addDay()->format('Y-m-d'),
            'until' => now()->addDays(7)->format('Y-m-d'), 'appointment_days' => 2,
            'sms' => ['messages' => 4, 'fallback' => 0], 'email' => ['messages' => 4, 'fallback' => 0]], $this->pending($today));

        $this->sendAll('sms', ['date' => $today])->assertOk()
            ->assertJsonPath('message', 'SMS sent: 4. 96 SMS left.')
            ->assertJsonPath('sms', 4)->assertJsonPath('email', 0)->assertJsonPath('unpaid', 0);
        $this->assertSame(4, (int) $this->user->fresh()->sms_used);
        // Tomorrow's owner was told today, which is the point of the second day.
        $this->assertNotNull($this->stamp('sms_sent_at'));

        // Nobody is written to twice: the same button again has nothing to send.
        $this->assertSame(['messages' => 0, 'fallback' => 0], $this->pending($today)['sms']);
        $this->sendAll('sms', ['date' => $today])->assertOk()
            ->assertJsonPath('message', 'Nothing to send: every owner has already been told.')
            ->assertJsonPath('sms', 0);
        $this->assertSame(4, (int) $this->user->fresh()->sms_used);

        // Email is its own channel, and costs nothing.
        $this->assertSame(['messages' => 4, 'fallback' => 0], $this->pending($today)['email']);
        $this->sendAll('email', ['date' => $today])->assertOk()
            ->assertJsonPath('message', 'Emails sent: 4.')
            ->assertJsonPath('email', 4)->assertJsonPath('sms_left', null);
        $this->assertSame(4, (int) $this->user->fresh()->sms_used);

        // What the windows don't cover is untouched: the day after tomorrow's
        // appointment, the cancelled one, and the reminder a day past the week.
        foreach ([$later, $cancelled] as $untouched) {
            $this->assertSame([null, null], [
                Tenant::table('appointments')->where('appointment_id', $untouched)->value('sms_sent_at'),
                Tenant::table('appointments')->where('appointment_id', $untouched)->value('email_sent_at'),
            ]);
        }
        $this->assertNull(Tenant::table('notifications')->where('due_date', now()->addDays(8)->format('Y-m-d'))->value('sms_sent_at'));
    }

    /**
     * The two days overlap — today's sending reaches tomorrow, and tomorrow's
     * reaches tomorrow again — and the stamp is the whole of what keeps an
     * owner from hearing about the same appointment twice: it is the row's
     * own, so one told from today is simply no longer pending from tomorrow,
     * and the clinic is charged for one message and not two.
     */
    public function test_an_appointment_told_a_day_early_is_not_told_again_the_next_day(): void
    {
        $today = $this->thisMorning();
        $this->buySms(100);

        // Today's button reaches tomorrow's appointment: one message, one SMS.
        $this->sendAll('sms', ['date' => $today])->assertOk()->assertJsonPath('sms', 1);
        $told = $this->stamp('sms_sent_at');
        $this->assertNotNull($told);
        $this->assertSame(1, (int) $this->user->fresh()->sms_used);

        // Tomorrow's own button then has nothing to send about it, and the stamp
        // stands as it was: the owner heard once, and paid for once.
        $this->assertSame(['messages' => 0, 'fallback' => 0], $this->pending($this->day)['sms']);
        $this->sendAll('sms', ['date' => $this->day])->assertOk()->assertJsonPath('sms', 0);
        $this->assertSame([$told, 1], [$this->stamp('sms_sent_at'), (int) $this->user->fresh()->sms_used]);
    }

    /**
     * The dashboard filtered to one doctor sends only that doctor's: the two
     * buttons count theirs alone, and a day's sending reaches no further — so
     * no owner is written to behind the clinic's back about an appointment it
     * was not even looking at.
     */
    public function test_a_days_sending_follows_the_dashboards_vet_filter(): void
    {
        $today = $this->thisMorning();
        $this->dropTomorrows();
        $this->buySms(100);
        $mine = $this->create('veterinarians', ['name' => 'Σοφία Νικολάου', 'status' => 'active'])->veterinarian_id;
        $theirs = $this->create('veterinarians', ['name' => 'Στέλιος Βλάχος', 'status' => 'active'])->veterinarian_id;
        $ours = $this->create('appointments', ['patient_id' => $this->patient->patient_id, 'veterinarian_id' => $mine,
            'start_time' => "$today 10:00:00", 'status' => 'scheduled'])->appointment_id;
        $others = $this->create('appointments', ['patient_id' => $this->patient->patient_id, 'veterinarian_id' => $theirs,
            'start_time' => "$today 11:00:00", 'status' => 'scheduled'])->appointment_id;

        // Everyone's: two messages. One doctor's: one.
        $this->assertSame(2, $this->pending($today)['sms']['messages']);
        $this->assertSame(1, $this->pending($today, $mine)['sms']['messages']);

        $this->sendAll('sms', ['date' => $today, 'vet' => $mine])->assertOk()
            ->assertJsonPath('sms', 1)->assertJsonPath('unpaid', 0);
        $this->assertNotNull(Tenant::table('appointments')->where('appointment_id', $ours)->value('sms_sent_at'));
        $this->assertNull(Tenant::table('appointments')->where('appointment_id', $others)->value('sms_sent_at'));
        $this->assertSame(1, (int) $this->user->fresh()->sms_used);

        // The other doctor's owner is still waiting, and all of them is still two
        // minus the one already told.
        $this->assertSame(1, $this->pending($today)['sms']['messages']);
        $this->assertSame(0, $this->pending($today, $mine)['sms']['messages']);
    }

    /**
     * An address only the clinic has vouched for is written to by nobody: not
     * by the button, and not by a whole day's sending. The owner is the one
     * who says it is theirs (App\Services\OwnerEmailService), and once they
     * have, the same button sends.
     */
    public function test_nothing_is_emailed_to_an_address_the_owner_has_not_confirmed(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(8));
        $this->dropTomorrows();
        $today = now()->format('Y-m-d');
        $patient = $this->owner('Ανεπιβεβαίωτο', '2109876543', 'new@example.com');
        $appointment = $this->create('appointments', ['patient_id' => $patient,
            'start_time' => "$today 15:00:00", 'status' => 'scheduled'])->appointment_id;
        $unconfirm = fn () => Tenant::table('owners')->where('email', 'new@example.com')
            ->update(['email_confirmed_as' => null, 'email_confirmed_at' => null]);
        $unconfirm();

        $this->notify('email', ['about' => 'appointment', 'id' => $appointment])->assertUnprocessable()
            ->assertJsonPath('message', 'This owner has not confirmed their email address yet, so nothing can be sent to it.');
        $this->assertNull(Tenant::table('appointments')->where('appointment_id', $appointment)->value('email_sent_at'));

        // A day's sending passes them over too, and the button says so beforehand.
        $this->assertSame(0, $this->pending($today)['email']['messages']);
        $this->sendAll('email', ['date' => $today])->assertOk()->assertJsonPath('email', 0);

        // The icon is drawn — it is an address — and greyed out, saying which reason it is.
        $upcoming = $this->api()->getJson("/api/dashboard?date=$today")->assertOk()->json('upcoming.0');
        $this->assertSame([false, true, true], [$upcoming['can_email'], $upcoming['reach_email'], $upcoming['email_unconfirmed']]);

        // Confirmed, it goes — and the dashboard offers the button rather than greying
        // it out, which is only true while the payload reads the confirmed address too.
        Tenant::table('owners')->where('email', 'new@example.com')
            ->update(['email_confirmed_as' => 'new@example.com', 'email_confirmed_at' => now()->format('Y-m-d H:i:s')]);
        $upcoming = $this->api()->getJson("/api/dashboard?date=$today")->assertOk()->json('upcoming.0');
        $this->assertSame([true, true, false], [$upcoming['can_email'], $upcoming['reach_email'], $upcoming['email_unconfirmed']]);
        $this->assertSame(1, $this->pending($today)['email']['messages']);

        $this->notify('email', ['about' => 'appointment', 'id' => $appointment])->assertOk();
        $this->assertNotNull(Tenant::table('appointments')->where('appointment_id', $appointment)->value('email_sent_at'));
    }

    /**
     * The box that writes the other way: an owner one channel can't reach is
     * told through the other, which is both what the button says beforehand
     * and what it does.
     */
    public function test_the_other_channel_steps_in_for_owners_this_one_cant_reach(): void
    {
        $today = $this->thisMorning();
        $this->dropTomorrows();
        $this->buySms(100);
        // Three owners: a mobile only, an email only (a landline is not textable), and neither.
        $byPhone = $this->owner('Κινητό', '6941234567', null);
        $byEmail = $this->owner('Email', '2109876543', 'owner@example.com');
        $neither = $this->owner('Τίποτα', '2101234567', null);
        foreach ([$byPhone, $byEmail, $neither] as $patient) {
            $this->create('appointments', ['patient_id' => $patient, 'start_time' => "$today 15:00:00", 'status' => 'scheduled']);
        }
        // These three owners and nobody else's.
        $this->assertSame(['sms' => ['messages' => 1, 'fallback' => 1], 'email' => ['messages' => 1, 'fallback' => 1]],
            array_intersect_key($this->pending($today), ['sms' => 1, 'email' => 1]));

        // Ticking the box sends both: one SMS, and an email to the owner with no mobile.
        $this->sendAll('sms', ['date' => $today, 'fallback' => true])->assertOk()
            ->assertJsonPath('message', 'SMS sent: 1. Emails sent: 1. 99 SMS left.')
            ->assertJsonPath('sms', 1)->assertJsonPath('email', 1);
        $sent = fn (string $patient, string $column) => Tenant::table('appointments')->where('patient_id', $patient)->value($column);
        $this->assertNotNull($sent($byPhone, 'sms_sent_at'));
        $this->assertNull($sent($byPhone, 'email_sent_at'));
        $this->assertNotNull($sent($byEmail, 'email_sent_at')); // no mobile: written to by email instead
        $this->assertNull($sent($byEmail, 'sms_sent_at'));
        // The owner with neither is left alone, and nothing was counted for them.
        $this->assertSame([null, null], [$sent($neither, 'sms_sent_at'), $sent($neither, 'email_sent_at')]);
        $this->assertSame(1, (int) $this->user->fresh()->sms_used);

        // Everyone who could be told has been, either way round.
        $this->assertSame(['messages' => 0, 'fallback' => 0], $this->pending($today)['email']);
    }

    /**
     * The SMS run out rather than the sending fail: what there was nothing to
     * pay with is named, the rest stands, and nothing is marked for a message
     * that didn't go.
     */
    public function test_what_cant_be_paid_for_is_left_unsent_and_said_so(): void
    {
        $today = $this->thisMorning();
        $this->dropTomorrows();
        foreach (['Α', 'Β', 'Γ'] as $name) {
            $this->create('appointments', ['patient_id' => $this->owner($name, '6941234567', null),
                'start_time' => "$today 16:00:00", 'status' => 'scheduled']);
        }
        $this->buySms(100);
        DB::table('users')->where('id', $this->user->id)->update(['sms_credits' => 2]);
        $this->app['auth']->forgetGuards(); // the test's app instance keeps the resolved user otherwise

        $this->sendAll('sms', ['date' => $today])->assertOk()
            ->assertJsonPath('message', 'SMS sent: 2. No SMS left: 1 were not sent.')
            ->assertJsonPath('sms', 2)->assertJsonPath('unpaid', 1);
        $this->assertSame(2, (int) $this->user->fresh()->sms_used);
        $this->assertSame(2, Tenant::table('appointments')->whereNotNull('sms_sent_at')->count());
        // The one that didn't go is still there to send, once there is something to send it with.
        $this->assertSame(1, $this->pending($today)['sms']['messages']);
    }

    /** A day's sending reaches no further than its own day, its own clinic and its two channels. */
    public function test_a_days_sending_reaches_no_further_than_it_should(): void
    {
        $today = $this->thisMorning();
        $this->buySms(100);
        // Yesterday is gone, so a day of it has nothing to send at all.
        $yesterday = now()->subDay()->format('Y-m-d');
        $this->create('appointments', ['patient_id' => $this->patient->patient_id,
            'start_time' => "$yesterday 09:00:00", 'status' => 'scheduled']);
        $this->assertSame(['messages' => 0, 'fallback' => 0], $this->pending($yesterday)['sms']);
        $this->sendAll('sms', ['date' => $yesterday])->assertOk()->assertJsonPath('sms', 0);
        $this->assertSame(0, (int) $this->user->fresh()->sms_used);

        // A date that is not one means today, as everywhere else on the dashboard.
        $this->assertSame($today, $this->sendAll('email', ['date' => '2026-02-30'])->assertOk()->json('date'));

        // Another clinic's day is never touched by ours.
        $other = $this->otherClinic();
        $theirs = Tenant::act($other->id, function () use ($today) {
            $patient = $this->create('patients', ['owner_id' => $this->create('owners', ['name' => 'Άλλος', 'phone' => '6941112222'])->owner_id,
                'name' => 'Ρεξ', 'species_id' => $this->speciesId('Dog')])->patient_id;

            return $this->create('appointments', ['patient_id' => $patient,
                'start_time' => "$today 17:00:00", 'status' => 'scheduled'])->appointment_id;
        });
        $this->sendAll('sms', ['date' => $today])->assertOk();
        $this->assertNull(Tenant::act($other->id, fn () => Tenant::table('appointments')->where('appointment_id', $theirs)->value('sms_sent_at')));

        // There are two channels, and nothing else is a route.
        $this->api()->postJson('/api/notify/all/viber', ['date' => $today])->assertNotFound();
        $this->app['auth']->forgetGuards(); // the test's app instance keeps the resolved user otherwise
        $this->postJson('/api/notify/all/sms', [])->assertUnauthorized();
    }

    /**
     * The email is a real one: addressed to the owner, about this pet and
     * this appointment, from the clinic — and a cancelled one says so
     * instead.
     */
    public function test_the_owner_is_really_written_to(): void
    {
        Mail::fake();
        $this->notify('email', ['about' => 'appointment', 'id' => $this->appointment])->assertOk();
        Mail::assertSent(OwnerNotice::class, function (OwnerNotice $mail) {
            return $mail->hasTo('maria@example.com') && $mail->kind === 'appointment'
                && $mail->row->patient === 'Λούνα' && $mail->row->detail === 'Εμβόλιο'
                && $mail->clinic === $this->user->name;
        });

        // Deleting it writes to them again, about the appointment being off.
        $this->api()->deleteJson("/api/records/appointments/{$this->appointment}?notify=email")->assertOk()
            ->assertJsonPath('sent', ['email'])->assertJsonPath('failed', []);
        Mail::assertSent(OwnerNotice::class, fn (OwnerNotice $mail) => $mail->kind === 'called_off');
        Mail::assertSentCount(2);
    }

    /**
     * While this is being developed: whatever language the clinic reads, the
     * message is written in the one `mail.locale` names, and it goes to us
     * rather than to the owner — whose address is in front of the subject.
     */
    public function test_a_forced_language_and_one_address_win_over_the_clinics(): void
    {
        config(['mail.locale' => 'el', 'mail.test_to.address' => 'admin@vetpal.net']);
        $this->user->forceFill(['locale' => 'en'])->save();
        $this->app['auth']->forgetGuards(); // the test's app keeps the account it resolved

        $this->notify('email', ['about' => 'appointment', 'id' => $this->appointment])->assertOk();

        $transport = Mail::getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $sent = $transport->messages()[0]->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $sent);
        $this->assertSame('[maria@example.com] Ραντεβού για Λούνα στις '.$this->written($this->day), $sent->getSubject());
        $this->assertSame(['admin@vetpal.net'], array_map(fn ($a) => $a->getAddress(), $sent->getTo()));
    }

    /** A day as the Greek message writes it, so the date isn't pinned to one day of the year. */
    private function written(string $date): string
    {
        return CarbonImmutable::parse($date)->locale('el')->isoFormat('LL');
    }

    /**
     * A message that didn't go is not a tick: the mail server refusing it
     * leaves the row unmarked and says so, so the button can be pressed
     * again. Nothing of the clinic's is spent on an email either way.
     */
    public function test_an_email_that_cannot_be_sent_is_not_marked_as_told(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('no mail server'));
        $this->notify('email', ['about' => 'appointment', 'id' => $this->appointment])->assertUnprocessable()
            ->assertJsonPath('message', 'The email could not be sent. Please try again.');
        $this->assertNull($this->stamp('email_sent_at'));
        $this->assertSame(0, (int) $this->user->fresh()->sms_used);
    }

    /** An account with the provider, so the SMS really leaves (faked: no test of ours calls out). */
    private function withProvider(mixed $answer = '54062490 UR:waters'): void
    {
        config(['sms.username' => 'waters', 'sms.password' => 'secret', 'sms.url' => 'https://sms1.greeksms.gr/',
            'sms.sender' => ['id' => 'VetPal', 'type' => 5], 'sms.to' => ['number' => null]]);
        Http::fake(['sms1.greeksms.gr/*' => is_string($answer) ? Http::response($answer) : $answer]);
    }

    /** The message of a faked request, as the provider reads it. */
    private function textSent(Request $request): string
    {
        preg_match('/(?:^|&)message=([^&]*)/', $request->body(), $found);

        return urldecode($found[1] ?? '');
    }

    /**
     * The SMS is a real one: to the owner's own mobile as the provider wants
     * it written, naming the clinic, the pet, the day and the hour, and in
     * the clinic's language.
     */
    public function test_the_sms_really_goes_to_the_provider(): void
    {
        $this->withProvider();
        $this->buySms(100);

        $this->notify('sms', ['about' => 'appointment', 'id' => $this->appointment])->assertOk()
            ->assertJsonPath('sms_left', 99);
        $this->assertNotNull($this->stamp('sms_sent_at'));

        Http::assertSent(function (Request $request) {
            $this->assertStringContainsString('numbers=306900000001', $request->body());
            $text = $this->textSent($request);
            $this->assertStringContainsString($this->user->name.': appointment for Λούνα on ', $text);
            $this->assertStringContainsString(' at 09:00.', $text);
            $this->assertStringContainsString('Reason: Εμβόλιο', $text);

            return true;
        });
        Http::assertSentCount(1);
    }

    /**
     * A message that didn't go is not a tick, and not a message the clinic
     * has paid for: the provider refusing it leaves the row unmarked, gives
     * the message back, and says so — the button can be pressed again.
     */
    public function test_an_sms_the_provider_refuses_is_not_marked_and_is_given_back(): void
    {
        $this->withProvider('Error:5'); // our own credit with the provider has run out
        $this->buySms(100);

        $this->notify('sms', ['about' => 'appointment', 'id' => $this->appointment])->assertUnprocessable()
            ->assertJsonPath('message', 'The SMS could not be sent. Please try again.');

        $this->assertNull($this->stamp('sms_sent_at'));
        $this->assertSame([100, 0], [(int) $this->user->fresh()->sms_credits, (int) $this->user->fresh()->sms_used]);
    }

    /**
     * And the owner is told the appointment is off by SMS as well — or isn't,
     * the delete standing either way: the record is gone by then, so a
     * refusal is reported rather than thrown, and the message is given back.
     */
    public function test_a_deleted_appointment_is_told_of_by_sms_or_says_it_was_not(): void
    {
        // The first message is taken — the owner has to have been told before one
        // can be offered that it is off — and the one about it being off refused.
        $this->withProvider(Http::sequence()->push('54062490 UR:waters')->push('Error:7'));
        $this->buySms(100);
        $this->notify('sms', ['about' => 'appointment', 'id' => $this->appointment])->assertOk();

        $this->api()->deleteJson("/api/records/appointments/{$this->appointment}?notify=sms")->assertOk()
            ->assertJsonPath('sent', [])->assertJsonPath('failed', ['sms'])
            ->assertJsonPath('message', 'Appointment deleted. The SMS could not be sent. Please try again.');
        // Deleted all the same, and the refused message given back: one sent in all.
        $this->assertSame(1, (int) $this->user->fresh()->sms_used);
        $this->assertSame(0, Tenant::table('appointments')->count());
    }

    /**
     * A day's sending counts the SMS that didn't go, gives them back and
     * writes to the rest, exactly as it does for the emails.
     */
    public function test_a_days_sms_that_fail_are_counted_and_given_back(): void
    {
        $today = $this->thisMorning();
        $this->dropTomorrows(); // two messages, so two answers from the provider below
        $this->buySms(100);
        $this->create('appointments', ['patient_id' => $this->patient->patient_id,
            'start_time' => "$today 09:00:00", 'status' => 'scheduled']);
        $this->create('appointments', ['patient_id' => $this->patient->patient_id,
            'start_time' => "$today 10:00:00", 'status' => 'scheduled']);
        // The first is refused and the second taken.
        $this->withProvider(Http::sequence()->push('Error:7')->push('54062490 UR:waters'));

        $this->sendAll('sms', ['date' => $today])->assertOk()
            ->assertJsonPath('sms', 1)->assertJsonPath('failed.sms', 1)
            ->assertJsonPath('message', 'SMS sent: 1. 99 SMS left. SMS not sent: 1.');

        $this->assertSame(1, Tenant::table('appointments')->whereNotNull('sms_sent_at')->count());
        $this->assertSame(1, (int) $this->user->fresh()->sms_used); // the refused one was given back
    }

    /** A day's sending counts the ones that didn't go, and writes to the rest. */
    public function test_a_days_emails_that_fail_are_counted_and_the_rest_still_go(): void
    {
        $today = $this->thisMorning();
        $this->dropTomorrows(); // two messages, so two expectations on the mailer below
        $this->create('appointments', ['patient_id' => $this->patient->patient_id,
            'start_time' => "$today 09:00:00", 'status' => 'scheduled']);
        $this->create('appointments', ['patient_id' => $this->patient->patient_id,
            'start_time' => "$today 10:00:00", 'status' => 'scheduled']);
        // The first one is refused by the mail server, the second is taken: the
        // real mailer is kept hold of before the facade is mocked over it.
        $mailer = app('mailer');
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('no mail server'));
        Mail::shouldReceive('to')->once()->andReturnUsing(fn (string $to) => (new PendingMail($mailer))->to($to));

        $this->sendAll('email', ['date' => $today])->assertOk()
            ->assertJsonPath('email', 1)->assertJsonPath('failed.email', 1)
            ->assertJsonPath('message', 'Emails sent: 1. Emails not sent: 1.');
        $this->assertSame(1, Tenant::table('appointments')->whereNotNull('email_sent_at')->count());
    }

    /**
     * **What tells everybody else's screen** [333]. A clinic's people share
     * its records, so one of them telling an owner is news to the others: the
     * dashboard, the calendar and a record's own card all draw a tick and a
     * «Send» button that the sending has just changed, and a screen still
     * offering to send is how an owner is written to twice.
     *
     * There is nothing to push with (SKILLS §3), so the figure rides on
     * `GET /nav-counts`, which every open page already asks for on a timer.
     * It is never drawn and its value means nothing — so what is tested is
     * that it **moves**, that a colleague reads the same move (it is the
     * practice's news and not the sender's), and that a resend moves it too,
     * a second message being exactly the thing the other screens must not
     * offer.
     */
    public function test_telling_an_owner_moves_the_figure_every_colleague_watches(): void
    {
        $colleague = $this->subUser();
        $about = ['about' => 'appointment', 'id' => $this->appointment];

        $this->assertSame(0, $this->toldAs($colleague));

        $this->notify('email', $about)->assertOk();
        $moved = $this->toldAs($colleague);
        $this->assertGreaterThan(0, $moved);
        // The one who sent it reads the same figure: the clinic's, not a person's.
        $this->assertSame($moved, $this->toldAs());

        // A resend is news as well — the tick's time changes, and a colleague
        // looking at «sent 10:02» must not be left reading it an hour later.
        $this->notify('email', $about)->assertOk();
        $this->assertGreaterThan($moved, $this->toldAs($colleague));
    }

    /** A whole day sent at once is one piece of news, however many went. */
    public function test_a_days_sending_moves_the_figure_too(): void
    {
        $before = $this->toldAs();

        $this->sendAll('email', ['date' => $this->thisMorning()])->assertOk();

        $this->assertGreaterThan($before, $this->toldAs());
    }

    /** And one practice's telling is never another's: the figure is the clinic's own. */
    public function test_another_practices_sending_does_not_move_this_ones_figure(): void
    {
        $mine = $this->toldAs();
        $other = $this->otherClinic();
        $theirs = $this->toldAs($other);

        $this->notify('email', ['about' => 'appointment', 'id' => $this->appointment])->assertOk();

        $this->assertSame($theirs, $this->toldAs($other));
        $this->assertGreaterThan($mine, $this->toldAs());
    }

    /**
     * The figure as a **fresh request** reads it, for the clinic's owner or
     * for anyone working there.
     *
     * The model is **refreshed** first, which `forgetGuards()` cannot do for
     * it here: these tests sign in with `actingAs($user)`, so the request's
     * own user *is* this in-memory object, and the column it is asked for is
     * one the request before has just changed underneath it. A real request
     * builds its user from the session and so never reads a stale row; this
     * is the test's own artefact and nothing the app does (SKILLS §6).
     */
    private function toldAs(?User $who = null): int
    {
        $user = $who ?? $this->user;
        $user->refresh();

        return (int) $this->apiAs($user)->getJson('/api/nav-counts')->json('told');
    }
}
