<?php

namespace Tests\Feature\Console\Commands;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\UsesLegacyDatabase;
use Tests\TestCase;

/** `php artisan vetpal:copy-legacy` end to end, from a throwaway legacy database. */
class CopyLegacyDataTest extends TestCase
{
    use RefreshDatabase, UsesLegacyDatabase;

    public function test_copies_the_legacy_clinic(): void
    {
        $this->setUpLegacyDatabase();
        $this->seedLegacyClinic();
        User::factory()->create(['email' => 'first@example.com']);
        $second = User::factory()->create(['email' => 'second@example.com']);

        $this->artisan('vetpal:copy-legacy --user=second@example.com')
            ->expectsOutputToContain('Into the clinic of second@example.com:')
            ->expectsOutputToContain('patients              1 copied,    1 now in database')
            ->expectsOutputToContain('clinical_history      1 copied,    1 now in database')
            ->assertSuccessful();

        $this->assertDatabaseHas('appointments', ['user_id' => $second->id, 'appointment_id' => 'A001', 'veterinarian_id' => 'V001', 'start_time' => '2026-10-20 09:00:00']);
        $this->assertSame([$second->id], DB::table('patients')->distinct()->pluck('user_id')->all()); // only into that clinic
    }
}
