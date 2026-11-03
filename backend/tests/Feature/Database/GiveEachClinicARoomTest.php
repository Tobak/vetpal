<?php

namespace Tests\Feature\Database;

use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * database/migrations/…_give_each_clinic_a_room: every clinic that existed
 * before rooms did gets one, and its appointments are booked into it. Run here
 * against rows of our own — by the time the tests run it has already passed
 * over an empty database.
 */
class GiveEachClinicARoomTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const MIGRATION = '2026_11_02_000002_give_each_clinic_a_room';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
    }

    /**
     * The migration itself, run again over whatever is in the database now —
     * through the migrator, by forgetting that it has already run. It writes
     * rows and no schema, so the test's transaction takes it all back.
     */
    private function backfill(): void
    {
        DB::table('migrations')->where('migration', self::MIGRATION)->delete();
        $this->artisan('migrate', ['--path' => 'database/migrations/'.self::MIGRATION.'.php', '--force' => true])
            ->assertSuccessful();
    }

    /** A clinic as it was before rooms: its room taken away, its appointments room-less. */
    private function asItWas(int $clinic): void
    {
        DB::table('appointments')->where('user_id', $clinic)->update(['room_id' => null, 'room_user_id' => null]);
        DB::table('rooms')->where('user_id', $clinic)->delete();
    }

    public function test_a_clinic_without_a_room_gets_w001_and_its_appointments_with_it(): void
    {
        $patient = $this->makePatient();
        $appointment = $this->create('appointments', ['patient_id' => $patient->patient_id,
            'start_time' => '2026-10-20 09:00:00', 'status' => 'scheduled', 'room_id' => $this->roomId()]);
        $this->asItWas($this->user->id);

        $this->backfill();

        $this->assertSame('W001', Tenant::table('rooms')->value('room_id'));
        $row = (array) Tenant::table('appointments')->where('appointment_id', $appointment->appointment_id)->first();
        $this->assertSame('W001', $row['room_id']);
        // The copy of the user beside the link too: a composite key with one half
        // NULL is not checked, so the code alone would leave a cleared link behind.
        $this->assertSame($this->user->id, (int) $row['room_user_id']);
    }

    /** Named in the clinic's own language, each clinic in its own. */
    public function test_the_room_is_named_in_each_clinics_language(): void
    {
        $other = $this->otherClinic();
        DB::table('users')->where('id', $this->user->id)->update(['locale' => 'el']);
        DB::table('users')->where('id', $other->id)->update(['locale' => 'it']);
        $this->asItWas($this->user->id);
        $this->asItWas($other->id);

        $this->backfill();

        $this->assertSame('Αίθουσα 1', Tenant::table('rooms')->value('name'));
        $this->assertSame('Sala 1', Tenant::act($other->id, fn () => Tenant::table('rooms')->value('name')));
    }

    /** A clinic that already has rooms is left exactly as it is. */
    public function test_a_clinic_that_has_a_room_is_left_alone(): void
    {
        Tenant::table('rooms')->where('room_id', 'W001')->update(['name' => 'Χειρουργείο']);

        $this->backfill();

        $this->assertSame(['Χειρουργείο'], Tenant::table('rooms')->pluck('name')->all());
    }

    /**
     * A colleague invited into a clinic is not a clinic: they hold no records of
     * their own, so a room of their own would be one nobody could ever book.
     */
    public function test_a_sub_user_gets_no_room_of_their_own(): void
    {
        $nurse = $this->subUser();
        $this->asItWas($this->user->id);

        $this->backfill();

        $this->assertSame(0, DB::table('rooms')->where('user_id', $nurse->id)->count());
        $this->assertSame(1, DB::table('rooms')->where('user_id', $this->user->id)->count());
    }
}
