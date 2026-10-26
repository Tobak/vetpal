<?php

namespace Tests\Unit\Console\Commands;

use App\Models\User;
use App\Repositories\UserRepository;
use App\Services\LegacyCopyService;
use Tests\TestCase;

/** The command only runs the service, for one user's clinic, and prints its per-table result. */
class CopyLegacyDataTest extends TestCase
{
    public function test_prints_a_line_per_table(): void
    {
        $user = new User(['email' => 'admin@vetpal.local']);
        $user->id = 1;
        $this->mock(UserRepository::class)->shouldReceive('byEmailOrFirst')->with(null)->andReturn($user);
        $this->mock(LegacyCopyService::class)->shouldReceive('copyAll')->once()->andReturn([
            'owners' => ['copied' => 33, 'total' => 33],
            'patients' => ['copied' => 0, 'total' => 5],
        ]);

        $this->artisan('vetpal:copy-legacy')
            ->expectsOutputToContain('Into the clinic of admin@vetpal.local:')
            ->expectsOutputToContain('owners               33 copied,   33 now in database')
            ->expectsOutputToContain('patients              0 copied,    5 now in database')
            ->expectsOutputToContain('Done.')
            ->assertSuccessful();
    }

    public function test_an_unknown_user_copies_nothing(): void
    {
        $this->mock(UserRepository::class)->shouldReceive('byEmailOrFirst')->with('nobody@example.com')->andReturn(null);
        $this->mock(LegacyCopyService::class)->shouldNotReceive('copyAll');

        $this->artisan('vetpal:copy-legacy --user=nobody@example.com')
            ->expectsOutputToContain('No user with the email nobody@example.com.')
            ->assertFailed();
    }
}
