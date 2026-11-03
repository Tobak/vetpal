<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Services\PlanService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * The same rules against the real database, where the one figure that cannot
 * be mocked comes from: how much room the clinic's files actually take. That
 * is the whole of the downgrade rule — the space USED, never the allowance it
 * was given and never the blocks it has bought — so it is measured here off
 * rows in `attachments`.
 */
class PlanServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const GB = 1024 ** 3;

    private User $clinic;

    /** The patient the files hang on; its owner and it are made once. */
    private string $patient;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->seedClinic();
        $this->clinic = $this->user;
        // What App\Http\Middleware\UseTenant does on every request: the files are
        // counted per clinic (App\Repositories\AttachmentRepository::usedBytes).
        Tenant::set((int) $this->clinic->id);
        $this->patient = (string) $this->makePatient()->patient_id;
    }

    private function service(): PlanService
    {
        return app(PlanService::class);
    }

    /**
     * $count files of $bytes each on the clinic's patient. The size column is
     * 32-bit (under 4 GB a row), so any larger figure is a number of rows —
     * which is what a clinic's space is anyway.
     */
    private function files(int $count, int $bytes, ?User $of = null): void
    {
        $clinic = $of ?? $this->clinic;
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $name = "f{$clinic->id}-$i";
            $rows[] = [
                'user_id' => $clinic->id, 'patient_id' => $this->patient, 'kind' => 'lab',
                'title' => $name, 'original_name' => "$name.pdf", 'mime' => 'application/pdf',
                'size' => $bytes, 'sha256' => str_repeat('a', 64), 'path' => "attachments/$name.pdf",
                'created_at' => now(),
            ];
        }
        DB::table('attachments')->insert($rows);
    }

    /** The clinic's plan and the space it is charged for, set as an administrator would. */
    private function on(string $plan, int $blocks = 0, ?int $limit = null): User
    {
        $this->clinic->forceFill(['plan' => $plan, 'paid_blocks' => $blocks, 'storage_limit' => $limit])->save();

        return $this->clinic->fresh();
    }

    public function test_a_move_is_held_to_the_room_the_clinics_files_really_take(): void
    {
        // 6 GB of files on an account whose allowance an administrator raised.
        $this->files(2, 3 * self::GB);
        $clinic = $this->on('clinic', 0, 60 * self::GB);

        // Basic's 5 GB would not hold them, so a block comes with the move — and
        // the 55 GB is the files' doing, not the 60 GB allowance's.
        $this->assertSame(['plan' => 'basic', 'blocks' => 1, 'gb' => 55.0],
            $this->service()->change($clinic, 'basic'));
        // Upwards nothing is needed: Pro's own room holds them.
        $this->assertSame(['plan' => 'pro', 'blocks' => 0, 'gb' => 150.0],
            $this->service()->change($clinic, 'pro'));
    }

    public function test_what_the_clinic_has_bought_is_no_part_of_the_measure(): void
    {
        // Nothing stored at all, and four blocks paid for: the files need no block
        // and the four stay, because space is never given up here.
        $clinic = $this->on('pro', 4);
        $this->assertSame(['plan' => 'basic', 'blocks' => 4, 'gb' => 205.0],
            $this->service()->change($clinic, 'basic'));
    }

    public function test_an_empty_clinic_moves_to_any_plan_with_nothing_attached(): void
    {
        $clinic = $this->on('clinic');
        $cards = $this->service()->catalogue($clinic);

        $this->assertSame([0, 0, 0], array_column($cards, 'blocks'));
        $this->assertSame([15, 29, 49], array_column($cards, 'monthly_eur'));
        $this->assertSame(['plan' => 'basic', 'blocks' => 0, 'gb' => 5.0],
            $this->service()->change($clinic, 'basic'));
    }

    public function test_another_clinics_files_are_no_part_of_the_measure(): void
    {
        // Another clinic's 6 GB sit in the same table and must not reach ours.
        $other = $this->otherClinic();
        Tenant::act((int) $other->id, function () use ($other) {
            $this->patient = (string) $this->makePatient()->patient_id;
            $this->files(2, 3 * self::GB, $other);
        });
        Tenant::set((int) $this->clinic->id);

        $this->assertSame(0, $this->service()->change($this->on('clinic'), 'basic')['blocks']);
    }

    public function test_a_clinic_whose_files_outgrew_every_plan_is_told_to_write_to_us(): void
    {
        // A clinic may take on 20 blocks itself, so Basic reaches 1005 GB: files
        // past that can't be carried from here at all, and the answer is a
        // sentence rather than a move that quietly costs more than it may.
        $this->files(350, 3 * self::GB); // 1050 GB
        $clinic = $this->on('pro', 0, 2000 * self::GB);

        $this->assertTrue($this->service()->catalogue($clinic)[0]['too_small']);
        try {
            $this->service()->change($clinic, 'basic');
            $this->fail('moved to a plan the files cannot be carried in');
        } catch (RecordException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('Your files need more room than you can take on here. Write to us and we will sort it out.', $e->errors[0]);
        }
    }
}
