<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Services\NotificationService;
use App\Services\RecordService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class NotificationServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_saving_a_reminder_fills_and_refills_its_notifications(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $records = app(RecordService::class);

        $id = $records->create('reminders', ['patient_id' => $patient->patient_id, 'title' => 'Εμβόλιο', 'start_date' => '2026-01-15', 'every_years' => '1'])['id'];
        $dates = DB::table('notifications')->where('reminder_id', $id)->orderBy('due_date')->pluck('due_date')->all();
        $this->assertCount(51, $dates);
        $this->assertSame(['2026-01-15', '2027-01-15'], array_slice($dates, 0, 2));

        $records->update('reminders', $id, ['patient_id' => $patient->patient_id, 'title' => 'Εμβόλιο', 'start_date' => '2026-01-15', 'every_years' => '', 'every_months' => '6', 'until_date' => '2027-01-15']);
        $this->assertSame(['2026-01-15', '2026-07-15', '2027-01-15'],
            DB::table('notifications')->where('reminder_id', $id)->orderBy('due_date')->pluck('due_date')->all());

        // Fields left out keep their stored values in the cross-field check: 50 years + the stored 6 months is too long.
        try {
            $records->update('reminders', $id, ['patient_id' => $patient->patient_id, 'title' => 'Εμβόλιο', 'start_date' => '2026-01-15', 'every_years' => '50']);
            $this->fail('expected RecordException');
        } catch (RecordException $e) {
            $this->assertSame(['The repeat interval can be at most 50 years'], $e->errors);
        }

        $records->delete('reminders', $id);
        $this->assertSame(0, DB::table('notifications')->count()); // deleted with their reminder
    }

    /**
     * The list's own week [306], which is longer than what a day's sending
     * reaches (NotifyService::DAYS, five): a reminder shows from seven days
     * before its date until the day itself, whatever the buttons over the list
     * will write about.
     */
    public function test_each_notification_shows_from_a_week_before_until_its_day(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        app(RecordService::class)->create('reminders', ['patient_id' => $patient->patient_id, 'title' => 'Έλεγχος', 'start_date' => '2026-03-10']);
        $service = app(NotificationService::class);
        $shown = fn (string $day) => array_column($service->shownOn(CarbonImmutable::parse($day)), 'days_left');

        $this->assertSame([], $shown('2026-03-02'));
        $this->assertSame([7], $shown('2026-03-03'));
        // Shown on the days a sending from them does not reach it either, which is
        // the whole point of the week being the list's own.
        $this->assertSame([5], $shown('2026-03-05'));
        $this->assertSame([0], $shown('2026-03-10'));
        $this->assertSame([], $shown('2026-03-11')); // expired, but still in the database
        $this->assertSame(1, DB::table('notifications')->count());

        $n = $service->shownOn(CarbonImmutable::parse('2026-03-09'))[0];
        $this->assertSame(['Έλεγχος', 'Λούνα', 'Μαρία Παπαδοπούλου', '306900000001'], [$n['title'], $n['patient'], $n['owner'], $n['owner_phone']]);
    }

    /**
     * A reminder is missed once its day has gone with nothing to show for it,
     * and stops being missed as soon as the pet has a visit (a fortnight early
     * counts) or a live appointment from the due date on.
     */
    public function test_a_reminder_nothing_came_of_is_missed_until_a_visit_or_an_appointment(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        app(RecordService::class)->create('reminders', ['patient_id' => $patient->patient_id, 'title' => 'Εμβόλιο', 'start_date' => '2026-03-10']);
        $service = app(NotificationService::class);
        $missed = fn (string $day) => $service->missed(CarbonImmutable::parse($day));

        // Not on its own day, nor once the month is over.
        $this->assertSame(0, $missed('2026-03-10')['count']);
        $this->assertSame(0, $missed('2026-04-10')['count']);
        $on = $missed('2026-03-15');
        $this->assertSame(1, $on['count']);
        $this->assertSame(['Εμβόλιο', 'Λούνα', 5], [$on['rows'][0]['title'], $on['rows'][0]['patient'], $on['rows'][0]['days_ago']]);

        // A visit three weeks early answers nothing; a cancelled appointment neither.
        $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => '2026-02-17']);
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-03-20 10:00:00', 'status' => 'cancelled']);
        $this->assertSame(1, $missed('2026-03-15')['count']);
        // A scheduled one after the due date does.
        $booked = $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-03-20 10:00:00', 'status' => 'scheduled']);
        $this->assertSame(0, $missed('2026-03-15')['count']);
        DB::table('appointments')->where('appointment_id', $booked->appointment_id)->delete();
        $this->assertSame(1, $missed('2026-03-15')['count']);
        // So does a visit a week early.
        $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => '2026-03-03']);
        $this->assertSame(0, $missed('2026-03-15')['count']);
    }

    public function test_a_pet_that_has_died_misses_nothing(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        app(RecordService::class)->create('reminders', ['patient_id' => $patient->patient_id, 'title' => 'Εμβόλιο', 'start_date' => '2026-03-10']);
        DB::table('patients')->where('patient_id', $patient->patient_id)->update(['died_on' => '2026-03-12']);

        $this->assertSame(0, app(NotificationService::class)->missed(CarbonImmutable::parse('2026-03-15'))['count']);
    }
}
