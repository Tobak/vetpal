<?php

namespace Tests\Feature\Seeders;

use App\Services\NotificationService;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoRefreshSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The demo clinic walked forward to today [453]: hours gone are closed off
 * and written up, the ward's late stays go home and the ward is topped up and
 * its sheet filled in to now, stale asks move ahead, and three new clients
 * give «Missed reminders» something — the same on a second run.
 */
class DemoRefreshSeederTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private object $late;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfDay()->addHours(16));
        $this->seedClinic();
        $pets = array_map(fn ($n) => $this->makePatient(['name' => "Ζώο $n"]), range(1, 5));
        foreach (['Κλουβί 1', 'Κλουβί 2', 'Κλουβί 3', 'Κλουβί 4'] as $cage) {
            $this->create('cages', ['name' => $cage, 'kind' => 'cage']);
        }
        $day = fn (int $d) => now()->addDays($d)->format('Y-m-d');
        // Two hours gone that still say scheduled, two already done, one ahead.
        foreach ([[-1, 'scheduled'], [-2, 'scheduled'], [-3, 'completed'], [-4, 'completed'], [1, 'scheduled']] as $i => [$d, $status]) {
            $this->create('appointments', ['patient_id' => $pets[$i]->patient_id, 'start_time' => $day($d).' 10:00:00', 'status' => $status]);
        }
        // A stay that should have gone home yesterday, last written up two days ago.
        $this->late = $this->create('hospitalizations', ['patient_id' => $pets[0]->patient_id, 'admitted_at' => $day(-4).' 09:00:00',
            'reason' => 'Γαστρεντερίτιδα', 'status' => 'in', 'expected_discharge' => $day(-1)]);
        $this->create('hospital_entries', ['stay_id' => $this->late->stay_id, 'checked_at' => $day(-2).' 08:00:00']);
        // An ask for a day that has gone.
        DB::table('appointment_requests')->insert(['request_id' => 'X001', 'user_id' => $this->user->id,
            'patient_id' => $pets[1]->patient_id, 'patient_user_id' => $this->user->id, 'preferred_date' => $day(-3),
            'status' => 'pending', 'requested_at' => now()->subDays(5)]);
    }

    public function test_it_brings_the_clinic_up_to_now(): void
    {
        $this->seed(DemoRefreshSeeder::class);

        Tenant::act((int) $this->user->id, function () {
            // Nothing behind us still says scheduled; tomorrow's still does.
            $this->assertSame(0, Tenant::table('appointments')->where('status', 'scheduled')->where('start_time', '<', now())->count());
            $this->assertSame(1, Tenant::table('appointments')->where('status', 'scheduled')->count());
            // The completed ones of the fortnight with an even number are written up.
            $even = Tenant::table('appointments')->where('status', 'completed')->pluck('appointment_id')
                ->filter(fn ($id) => (int) preg_replace('/\D/', '', $id) % 2 === 0)->values()->all();
            $this->assertEqualsCanonicalizing($even, Tenant::table('clinical_history')->pluck('appointment_id')->all());

            // The late stay went home on its day; the ward is three again, all with a sheet up to now.
            $late = Tenant::table('hospitalizations')->where('stay_id', $this->late->stay_id)->first();
            $this->assertSame('discharged', $late->status);
            $this->assertSame(now()->subDay()->format('Y-m-d').' 12:00:00', (string) $late->discharged_at);
            $open = Tenant::table('hospitalizations')->where('status', 'in')->get();
            $this->assertCount(3, $open);
            $this->assertCount(3, $open->pluck('cage_id')->filter()->unique());
            foreach ($open as $stay) {
                $last = Tenant::table('hospital_entries')->where('stay_id', $stay->stay_id)->max('checked_at');
                $this->assertSame(now()->format('Y-m-d').' 14:00:00', (string) $last);
            }

            // The ask now names a day ahead.
            $this->assertGreaterThan(now()->format('Y-m-d'), (string) Tenant::table('appointment_requests')->value('preferred_date'));
        });

        // Three reminders nothing came of.
        $missed = Tenant::act((int) $this->user->id, fn () => app(NotificationService::class)->missed(CarbonImmutable::today()));
        $this->assertSame(3, $missed['count']);
    }

    public function test_a_second_run_adds_nothing(): void
    {
        $this->seed(DemoRefreshSeeder::class);
        $count = fn () => array_map(fn ($t) => DB::table($t)->count(),
            ['appointments', 'clinical_history', 'hospitalizations', 'hospital_entries', 'owners', 'patients', 'reminders']);
        $first = $count();

        $this->seed(DemoRefreshSeeder::class);

        $this->assertSame($first, $count());
    }
}
