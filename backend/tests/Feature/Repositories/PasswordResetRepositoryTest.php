<?php

namespace Tests\Feature\Repositories;

use App\Repositories\PasswordResetRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** A clinic account's one-time password links against a real database. */
class PasswordResetRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private PasswordResetRepository $links;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->links = app(PasswordResetRepository::class);
    }

    public function test_the_account_is_found_by_its_address(): void
    {
        $this->assertSame($this->user->id, $this->links->accountFor('vet@example.com')?->id);
        $this->assertNull($this->links->accountFor('nobody@example.com'));
    }

    public function test_one_live_link_per_address_spent_exactly_once(): void
    {
        $this->links->remember('vet@example.com', 'first', '2026-11-20 10:00:00');
        $this->links->remember('vet@example.com', 'second', '2026-11-20 10:05:00');

        $this->assertSame(1, DB::table('password_reset_tokens')->count());
        $this->assertNull($this->links->byToken('first'));
        $this->assertSame('vet@example.com', $this->links->byToken('second')?->email);

        $this->assertTrue($this->links->spend('second'));
        $this->assertFalse($this->links->spend('second'));
        $this->assertNull($this->links->byToken('second'));
    }
}
