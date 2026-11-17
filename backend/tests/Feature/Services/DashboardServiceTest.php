<?php

namespace Tests\Feature\Services;

use App\Services\DashboardService;
use App\Services\NotificationService;
use App\Services\RecordService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class DashboardServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_summary_of_the_real_database(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        foreach (range(1, 12) as $i) {
            $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => now()->addDays($i)->format('Y-m-d 09:00:00'), 'status' => 'scheduled']);
        }
        $service = app(DashboardService::class);

        $summary = $service->summary();
        $this->assertSame(['owners' => 1, 'species' => 8, 'breeds' => 46, 'patients' => 1, 'veterinarians' => 0, 'rooms' => 1, 'cages' => 0, 'appointments' => 12,
            // The owners' asks are a Registry table like any other, so they are
            // counted among the record counts as well as having their own queue.
            'appointment_requests' => 0,
            'clinical_history' => 0, 'hospitalizations' => 0, 'hospital_entries' => 0,
            'reminders' => 0, 'medications' => 0,
            'products' => 0, 'stock_batches' => 0, 'stock_usage' => 0,
            'services' => 0, 'charges' => 0, 'ledger_entries' => 0, 'payments' => 0,
            'prescriptions' => 0, 'prescription_items' => 0,
            // Not a table but the dashboard's own card: the materials under control.
            'controlled' => 0], $summary['counts']);
        $this->assertSame(['low' => [], 'expiring' => []], $summary['stock']);
        // Nothing is on today: every appointment made above is a day ahead or more.
        $this->assertSame(['appointments' => 0, 'visits' => 0, 'hospitalizations' => 0, 'collected_eur' => 0.0,
            'owed_eur' => 0.0, 'owed_entries' => 0], $summary['day']);
        // Tomorrow's dashboard counts tomorrow's one appointment.
        $this->assertSame(1, $service->summary(now()->addDay()->format('Y-m-d'))['day']['appointments']);
        $this->assertCount(10, $summary['upcoming']);
        $this->assertSame(now()->addDay()->format('Y-m-d 09:00'), $summary['upcoming'][0]['start_time']);

        // From a chosen date: only appointments on or after it.
        $fromDay5 = $service->summary(now()->addDays(5)->format('Y-m-d'));
        $this->assertCount(8, $fromDay5['upcoming']); // days 5..12
        $this->assertSame(now()->addDays(5)->format('Y-m-d 09:00'), $fromDay5['upcoming'][0]['start_time']);
    }

    /**
     * The four figures the dashboard opens on, over real records: the day's
     * appointments without the cancelled ones, the visits written on it, what
     * was taken that day and what is still owed — the last of those of no day
     * at all.
     */
    /**
     * The ward block: how many animals are in, and the longest stay first. It
     * is **not** narrowed by the day being read or by the vet dropdown — an
     * animal in a cage is the practice's charge all day, whoever admitted it,
     * and a stay is open or it is not whatever day the dashboard is looking at.
     */
    public function test_the_ward_is_read_whole_whatever_the_day_and_the_vet(): void
    {
        $this->seedClinic();
        $records = app(RecordService::class);
        $patient = $this->makePatient();
        $other = $this->create('patients', ['owner_id' => $patient->owner_id, 'name' => 'Μίλο',
            'species_id' => $this->speciesId('Cat')]);
        $mine = $records->create('veterinarians', ['name' => 'Ελένη', 'status' => 'active'])['id'];
        $theirs = $records->create('veterinarians', ['name' => 'Νίκος', 'status' => 'active'])['id'];
        $cage = $records->create('cages', ['name' => 'Κλουβί 1', 'kind' => 'cage'])['id'];
        $in = $records->create('hospitalizations', ['patient_id' => $patient->patient_id, 'cage_id' => $cage,
            'veterinarian_id' => $theirs, 'status' => 'in', 'admitted_at' => now()->subDays(2)->format('Y-m-d 20:00'),
            'reason' => 'Γαστρεντερίτιδα'])['id'];
        $records->create('hospital_entries', ['stay_id' => $in, 'checked_at' => now()->format('Y-m-d 08:15'),
            'temperature_c' => '38,5']);
        // One that has gone home: counted nowhere.
        $gone = $records->create('hospitalizations', ['patient_id' => $other->patient_id, 'status' => 'in',
            'admitted_at' => now()->subDays(3)->format('Y-m-d 09:00'), 'reason' => 'Μετά από χειρουργείο'])['id'];
        $records->update('hospitalizations', $gone, ['patient_id' => $other->patient_id, 'status' => 'discharged',
            'admitted_at' => now()->subDays(3)->format('Y-m-d 09:00'), 'reason' => 'Μετά από χειρουργείο',
            'discharged_at' => now()->subDay()->format('Y-m-d 11:00')]);

        $service = app(DashboardService::class);
        foreach ([['', ''], [now()->subWeek()->format('Y-m-d'), ''], ['', $mine]] as [$day, $vet]) {
            $ward = $service->summary($day, null, $vet ?: null)['hospital'];
            $this->assertSame(1, $ward['count'], "day «{$day}», vet «{$vet}»");
            $this->assertSame($in, $ward['rows'][0]['id']);
            $this->assertSame('Λούνα', $ward['rows'][0]['patient']);
            $this->assertSame('Κλουβί 1', $ward['rows'][0]['cage']);
            $this->assertSame('Νίκος', $ward['rows'][0]['vet']);
            $this->assertSame(now()->format('Y-m-d 08:15'), $ward['rows'][0]['last_checked_at']);
        }
        // And the three tables are counted among the records like any other.
        $counts = $service->summary()['counts'];
        $this->assertSame(['cages' => 1, 'hospitalizations' => 2, 'hospital_entries' => 1],
            array_intersect_key($counts, array_flip(['cages', 'hospitalizations', 'hospital_entries'])));
    }

    public function test_the_day_counts_its_appointments_its_visits_and_its_money(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(8));
        $this->seedClinic();
        $patient = $this->makePatient();
        $day = now()->format('Y-m-d');
        $records = app(RecordService::class);
        foreach (['scheduled', 'completed', 'cancelled'] as $i => $status) {
            $this->create('appointments', ['patient_id' => $patient->patient_id,
                'start_time' => $day.' 1'.$i.':00:00', 'status' => $status]);
        }
        // One at the very last minute of the day is still the day's; tomorrow's is not.
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => $day.' 23:45:00', 'status' => 'scheduled']);
        $this->create('appointments', ['patient_id' => $patient->patient_id,
            'start_time' => now()->addDay()->format('Y-m-d').' 09:00:00', 'status' => 'scheduled']);
        $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => $day]);
        $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => now()->subDay()->format('Y-m-d')]);
        // A bill half paid today: 40 in, 60 still owed.
        $bill = $records->create('ledger_entries', ['kind' => 'income', 'category' => 'services', 'entry_date' => $day,
            'description' => 'Επίσκεψη', 'amount' => '100.00', 'vat_amount' => '0.00', 'status' => 'unpaid',
            'owner_id' => $patient->owner_id]);
        $records->create('payments', ['entry_id' => $bill['id'], 'paid_on' => $day, 'amount' => '40.00', 'method' => 'cash']);

        $today = app(DashboardService::class)->summary($day)['day'];

        // Three of the four: the cancelled one is not work to see to, and
        // tomorrow's belongs to tomorrow.
        $this->assertSame(3, $today['appointments']);
        $this->assertSame(1, $today['visits']);
        $this->assertSame(40.0, $today['collected_eur']);
        $this->assertSame(60.0, $today['owed_eur']);
        $this->assertSame(1, $today['owed_entries']);

        // Yesterday took nothing and holds nothing — but is owed exactly the same,
        // a debt being owed now or not at all.
        $yesterday = app(DashboardService::class)->summary(now()->subDay()->format('Y-m-d'))['day'];
        $this->assertSame(['appointments' => 0, 'visits' => 1, 'hospitalizations' => 0, 'collected_eur' => 0.0,
            'owed_eur' => 60.0, 'owed_entries' => 1], $yesterday);
    }

    /**
     * The day's fifth figure [242]: how many animals the ward **held** that
     * day, which is the overlap the calendar's ward week asks and not the
     * admissions of the day — an animal in since Monday is in the clinic on
     * Thursday, and a figure counting arrivals would read 0 on a full ward.
     */
    public function test_the_day_counts_the_animals_the_ward_held_that_day(): void
    {
        $this->seedClinic();
        $day = now()->format('Y-m-d');
        $long = $this->makePatient(['name' => 'Λούνα']);
        $short = $this->makePatient(['name' => 'Μίλο']);
        $gone = $this->makePatient(['name' => 'Βάρος']);
        // In since three days ago and still in: in the building today.
        $this->create('hospitalizations', ['patient_id' => $long->patient_id, 'reason' => 'Παρακολούθηση',
            'admitted_at' => now()->subDays(3)->format('Y-m-d H:i:s'), 'status' => 'in']);
        // In and out again this morning: still a stay the ward held today.
        $this->create('hospitalizations', ['patient_id' => $short->patient_id, 'reason' => 'Χειρουργείο',
            'admitted_at' => now()->startOfDay()->addHours(7)->format('Y-m-d H:i:s'), 'status' => 'discharged',
            'discharged_at' => now()->startOfDay()->addHours(11)->format('Y-m-d H:i:s')]);
        // Out the day before yesterday: on no day of this one.
        $this->create('hospitalizations', ['patient_id' => $gone->patient_id, 'reason' => 'Γαστρεντερίτιδα',
            'admitted_at' => now()->subDays(4)->format('Y-m-d H:i:s'), 'status' => 'discharged',
            'discharged_at' => now()->subDays(2)->format('Y-m-d H:i:s')]);

        $service = app(DashboardService::class);

        $this->assertSame(2, $service->summary($day)['day']['hospitalizations']);
        // Yesterday: the long stay alone. The third went home the day before
        // that, and a stay is counted on the days it covers and no others.
        $this->assertSame(1, $service->summary(now()->subDay()->format('Y-m-d'))['day']['hospitalizations']);
        // Two days back, the day the third was discharged: both of them.
        $this->assertSame(2, $service->summary(now()->subDays(2)->format('Y-m-d'))['day']['hospitalizations']);
        // Four days back, the day the third came in.
        $this->assertSame(1, $service->summary(now()->subDays(4)->format('Y-m-d'))['day']['hospitalizations']);
        // A day still to come counts **no** open stay: nobody knows who will be
        // in a cage on Friday, and the ward week the card links to draws none
        // either (`wardRows` in pages/calendar-page.ts).
        $this->assertSame(0, $service->summary(now()->addDay()->format('Y-m-d'))['day']['hospitalizations']);
    }

    /**
     * The controlled drugs are counted as a card of their own — the materials
     * of that one category and no others, which is the number the card's own
     * link opens as a list.
     */
    public function test_the_controlled_drugs_are_counted_apart_from_the_other_materials(): void
    {
        $this->seedClinic();
        $this->create('products', ['name' => 'Κεταμίνη', 'category' => 'controlled']);
        $this->create('products', ['name' => 'Βουπρενορφίνη', 'category' => 'controlled']);
        $this->create('products', ['name' => 'Αμοξικιλλίνη', 'category' => 'medicine']);
        $this->create('products', ['name' => 'Γάζες', 'category' => 'consumable']);

        $counts = app(DashboardService::class)->summary()['counts'];
        $this->assertSame(4, $counts['products']);
        $this->assertSame(2, $counts['controlled']);
    }

    /**
     * Filtered to one vet: their scheduled appointments and the occurrences of
     * the reminders that name them — and the two buttons counted the same way,
     * so neither promises a message to another doctor's owners. The record
     * counts are the clinic's own and stay whole.
     */
    public function test_one_vets_dashboard_holds_only_their_appointments_and_reminders(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(8)); // today's are only ever listed while still ahead
        $this->seedClinic();
        $patient = $this->makePatient();
        $mine = $this->create('veterinarians', ['name' => 'Σοφία Νικολάου', 'status' => 'active'])->veterinarian_id;
        $theirs = $this->create('veterinarians', ['name' => 'Στέλιος Βλάχος', 'status' => 'active'])->veterinarian_id;
        $day = now()->format('Y-m-d');
        foreach ([$mine, $theirs, null] as $i => $vet) {
            $this->create('appointments', ['patient_id' => $patient->patient_id, 'veterinarian_id' => $vet,
                'start_time' => $day.' 1'.$i.':00:00', 'status' => 'scheduled']);
        }
        // A reminder of each vet's, due today, plus one nobody is named on.
        foreach ([$mine, $theirs, null] as $vet) {
            $reminder = $this->create('reminders', ['patient_id' => $patient->patient_id, 'veterinarian_id' => $vet,
                'title' => 'Εμβόλιο', 'start_date' => $day]);
            app(NotificationService::class)->regenerate($reminder->reminder_id);
        }
        $service = app(DashboardService::class);

        $all = $service->summary($day);
        $this->assertNull($all['vet']);
        $this->assertCount(3, $all['upcoming']);
        $this->assertCount(3, $all['notifications']);
        $this->assertSame(6, $all['notify']['email']['messages']);

        $ours = $service->summary($day, null, $mine);
        $this->assertSame($mine, $ours['vet']);
        $this->assertSame([$day.' 10:00'], array_column($ours['upcoming'], 'start_time'));
        $this->assertSame(['Σοφία Νικολάου'], array_column($ours['notifications'], 'vet'));
        // One appointment and one occurrence: the two buttons say two, not six.
        $this->assertSame(2, $ours['notify']['email']['messages']);
        // The clinic's own figures are nobody's in particular.
        $this->assertSame($all['counts'], $ours['counts']);

        // An empty vet is every vet, as the dropdown's «All vets» sends it.
        $this->assertCount(3, $service->summary($day, null, '')['upcoming']);
    }
}
