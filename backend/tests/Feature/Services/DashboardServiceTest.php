<?php

namespace Tests\Feature\Services;

use App\Services\DashboardService;
use App\Services\NotificationService;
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
        $this->assertSame(['owners' => 1, 'species' => 8, 'breeds' => 46, 'patients' => 1, 'veterinarians' => 0, 'rooms' => 1, 'appointments' => 12, 'clinical_history' => 0, 'reminders' => 0, 'medications' => 0,
            'products' => 0, 'stock_batches' => 0, 'stock_usage' => 0,
            'services' => 0, 'charges' => 0, 'ledger_entries' => 0, 'payments' => 0,
            'prescriptions' => 0, 'prescription_items' => 0,
            // Not a table but the dashboard's own card: the materials under control.
            'controlled' => 0], $summary['counts']);
        $this->assertSame(['low' => [], 'expiring' => []], $summary['stock']);
        $this->assertCount(10, $summary['upcoming']);
        $this->assertSame(now()->addDay()->format('Y-m-d 09:00'), $summary['upcoming'][0]['start_time']);

        // From a chosen date: only appointments on or after it.
        $fromDay5 = $service->summary(now()->addDays(5)->format('Y-m-d'));
        $this->assertCount(8, $fromDay5['upcoming']); // days 5..12
        $this->assertSame(now()->addDays(5)->format('Y-m-d 09:00'), $fromDay5['upcoming'][0]['start_time']);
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
