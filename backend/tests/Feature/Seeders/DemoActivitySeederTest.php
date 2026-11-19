<?php

namespace Tests\Feature\Seeders;

use App\Models\User;
use Database\Seeders\DemoActivitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The demo clinic's activity log [347]: days of lines by its own people about
 * its own records, never in the future, the same on every run, and the owner
 * left a few behind.
 */
class DemoActivitySeederTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfDay()->addHours(16));
        $this->seedClinic();
    }

    private function aPractice(): void
    {
        $this->subUser();
        $pet = $this->makePatient(['name' => 'Λούνα']);
        foreach ([1, 2, 3] as $n) {
            $this->create('appointments', ['patient_id' => $pet->patient_id,
                'start_time' => now()->addDays($n)->format('Y-m-d').' 10:00:00', 'status' => 'scheduled']);
        }
    }

    public function test_days_of_lines_by_the_practices_people_about_its_records(): void
    {
        $this->aPractice();

        $this->seed(DemoActivitySeeder::class);

        $rows = DB::table('activity_log')->orderBy('id')->get();
        $this->assertGreaterThan(50, $rows->count());
        // Never ahead of now, and in the order they happened.
        $this->assertLessThanOrEqual(now()->format('Y-m-d H:i:s'), (string) $rows->max('created_at'));
        $this->assertSame($rows->pluck('created_at')->all(), $rows->sortBy('created_at')->pluck('created_at')->values()->all());
        // By the practice's own two people, and only them.
        $this->assertEqualsCanonicalizing([(int) $this->user->id, (int) User::where('clinic_id', $this->user->id)->value('id')],
            $rows->pluck('person_id')->unique()->map(fn ($id) => (int) $id)->values()->all());
        // Every line names something.
        $this->assertSame(0, $rows->whereNull('subject_name')->count());
    }

    /** Run again, the same story: cleared first and written from a fixed seed. */
    public function test_it_can_be_run_again(): void
    {
        $this->aPractice();
        $this->seed(DemoActivitySeeder::class);
        $first = DB::table('activity_log')->orderBy('id')->get(['action', 'subject_id', 'created_at'])->map(fn ($r) => (array) $r)->all();

        $this->seed(DemoActivitySeeder::class);

        $this->assertSame($first, DB::table('activity_log')->orderBy('id')->get(['action', 'subject_id', 'created_at'])->map(fn ($r) => (array) $r)->all());
    }

    /** The colleagues have seen it all; the owner is left a few of the others' acts behind. */
    public function test_the_owner_is_left_a_few_behind(): void
    {
        $this->aPractice();
        $this->seed(DemoActivitySeeder::class);
        $colleague = User::where('clinic_id', $this->user->id)->firstOrFail();

        $this->assertSame(0, $this->apiAs($colleague)->getJson('/api/activity/unseen')->json('unseen'));
        // Read afresh: the test's signed-in model is the one from before the seeding.
        $this->assertSame(4, $this->apiAs($this->user->fresh())->getJson('/api/activity/unseen')->json('unseen'));
    }

    public function test_a_practice_of_one_has_no_log_to_seed(): void
    {
        $this->expectException(RuntimeException::class);
        $this->seed(DemoActivitySeeder::class);
    }
}
