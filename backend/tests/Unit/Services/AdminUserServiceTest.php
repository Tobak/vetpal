<?php

namespace Tests\Unit\Services;

use App\Repositories\AdminUserRepository;
use App\Services\AdminUserService;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class AdminUserServiceTest extends TestCase
{
    private MockInterface&AdminUserRepository $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->users = Mockery::mock(AdminUserRepository::class);
    }

    private function row(array $over = []): object
    {
        return (object) array_merge([
            'id' => 4, 'name' => 'Μαρία', 'email' => 'm@example.com', 'active' => 1, 'is_admin' => 0,
            'clinic_id' => null, 'created_at' => '2026-10-01 09:00:00', 'clinic' => 'Κτηνιατρείο',
            'clinic_active' => 1, 'last_active' => null,
        ], $over);
    }

    public function test_each_login_says_what_it_is_to_its_clinic(): void
    {
        $this->users->shouldReceive('page')->with(['q' => 'x'])->andReturn(['data' => [
            $this->row(),
            $this->row(['id' => 5, 'clinic_id' => 4, 'last_active' => 1790000000]),
            $this->row(['id' => 6, 'is_admin' => 1]),
        ], 'total' => 3]);

        $page = (new AdminUserService($this->users))->page(['q' => 'x']);

        $this->assertSame(3, $page['total']);
        $this->assertSame(['holder', 'colleague', 'admin'], array_column($page['data'], 'role'));
        // A holder's clinic is themselves; a colleague's the holder's.
        $this->assertSame([4, 4, 6], array_column($page['data'], 'clinic_id'));
        $this->assertSame('2026-10-01', $page['data'][0]['created_at']);
        $this->assertNull($page['data'][0]['last_active']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d$/', (string) $page['data'][1]['last_active']);
    }
}
