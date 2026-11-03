<?php

namespace Tests\Feature\Console\Commands;

use App\Models\User;
use App\Services\SubscriptionService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * A real purge: what it takes with the account, and what it leaves alone.
 *
 * The other half of the promise the clinic is given — its records are kept
 * until a day and deleted after it — so what is pinned here is both ends:
 * nothing goes while the grace period is running, and everything goes when it
 * is over.
 */
class PurgeEndedTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Carbon::setTestNow('2027-02-01 09:00:00');
        Storage::fake('local');
        $this->seedClinic();                     // vet@example.com, with species and breeds
        $this->other = $this->otherClinic();     // another clinic, which must not be touched
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The clinic ended its subscription on that day (the moment after its last). */
    private function ended(User $clinic, string $at): void
    {
        $clinic->forceFill(['ends_at' => $at])->save();
    }

    /** A patient with a file of its own, and the path the file is stored at. */
    private function patientWithAFile(User $clinic): string
    {
        $patient = (string) $this->makePatient()->patient_id;
        $path = "attachments/{$clinic->id}-x.pdf";
        Storage::disk('local')->put($path, 'pretend pdf');
        DB::table('attachments')->insert([
            'user_id' => $clinic->id, 'patient_id' => $patient, 'kind' => 'lab', 'title' => 'Lab',
            'original_name' => 'lab.pdf', 'mime' => 'application/pdf', 'size' => 11,
            'sha256' => str_repeat('a', 64), 'path' => $path, 'created_at' => now(),
        ]);

        return $path;
    }

    public function test_nothing_goes_while_the_grace_period_is_running(): void
    {
        // Ended a month ago: the clinic may still come back and find everything.
        $this->ended($this->user, '2027-01-01 00:00:00');
        $path = $this->patientWithAFile($this->user);

        $this->artisan('vetpal:purge-ended --force')
            ->expectsOutputToContain('no clinic ended more than 60 days ago')->assertSuccessful();

        $this->assertNotNull(User::find($this->user->id));
        $this->assertTrue(Storage::disk('local')->exists($path));
    }

    public function test_the_account_and_everything_it_holds_go_when_the_grace_is_over(): void
    {
        // Ended on 1 November: 60 days were up on 31 December.
        $this->ended($this->user, '2026-11-01 00:00:00');
        $path = $this->patientWithAFile($this->user);
        $nurse = $this->subUser();
        DB::table('account_events')->insert(['user_id' => $this->user->id, 'by_user_id' => $this->user->id,
            'by_name' => 'Clinic', 'kind' => 'end', 'from' => null, 'to' => '2026-10-31',
            'monthly_rate_eur' => 15, 'created_at' => now()]);
        // And the other clinic has records of its own, ended by nothing.
        $otherPath = null;
        Tenant::act((int) $this->other->id, function () use (&$otherPath) {
            $otherPath = $this->patientWithAFile($this->other);
        });

        $this->artisan('vetpal:purge-ended --force')
            ->expectsOutputToContain('deleted #'.$this->user->id)
            ->expectsOutputToContain('1 of 1 account(s) deleted.')
            ->assertSuccessful();

        // The account, the colleague invited into it, its records, its files and
        // its log: all gone by the one delete and the foreign keys under it.
        $this->assertNull(User::find($this->user->id));
        $this->assertNull(User::find($nurse->id));
        $this->assertSame(0, DB::table('patients')->where('user_id', $this->user->id)->count());
        $this->assertSame(0, DB::table('attachments')->where('user_id', $this->user->id)->count());
        $this->assertSame(0, DB::table('account_events')->where('user_id', $this->user->id)->count());
        $this->assertFalse(Storage::disk('local')->exists($path));

        // And the clinic next door is exactly as it was.
        $this->assertNotNull(User::find($this->other->id));
        $this->assertSame(1, DB::table('patients')->where('user_id', $this->other->id)->count());
        $this->assertTrue(Storage::disk('local')->exists($otherPath));
    }

    public function test_a_clinic_that_never_cancelled_is_never_purged(): void
    {
        $this->patientWithAFile($this->user);

        $this->artisan('vetpal:purge-ended --force')->assertSuccessful();

        $this->assertNotNull(User::find($this->user->id));
    }

    public function test_an_administrators_account_is_never_purged(): void
    {
        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $admin->forceFill(['is_admin' => true, 'ends_at' => '2026-01-01 00:00:00'])->save();

        $this->artisan('vetpal:purge-ended --force')->assertSuccessful();

        $this->assertNotNull(User::find($admin->id));
    }

    public function test_one_account_can_be_purged_on_its_own(): void
    {
        $this->ended($this->user, '2026-11-01 00:00:00');
        $this->ended($this->other, '2026-11-01 00:00:00');

        $this->artisan('vetpal:purge-ended --force --id='.$this->user->id)->assertSuccessful();

        $this->assertNull(User::find($this->user->id));
        // The other one was ready to go too, and was left because it was not asked for.
        $this->assertNotNull(User::find($this->other->id));
        $this->assertCount(1, app(SubscriptionService::class)->purgeable());
    }
}
