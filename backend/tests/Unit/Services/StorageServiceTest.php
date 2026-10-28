<?php

namespace Tests\Unit\Services;

use App\Models\User;
use App\Repositories\AttachmentRepository;
use App\Services\StorageService;
use Mockery;
use Tests\TestCase;

/** How full a clinic is, with a mocked repository: no database. */
class StorageServiceTest extends TestCase
{
    private const GB = 1024 * 1024 * 1024;

    /** A service whose clinic uses $used bytes. */
    private function serviceUsing(int $used): StorageService
    {
        $repo = Mockery::mock(AttachmentRepository::class);
        $repo->shouldReceive('usedBytes')->andReturn($used);

        return new StorageService($repo);
    }

    /** An account on $plan, with its own allowance in GB if given one. */
    private function account(string $plan, ?int $ownGb = null): User
    {
        $user = new User;
        $user->plan = $plan;
        $user->storage_limit = $ownGb === null ? null : $ownGb * self::GB;

        return $user;
    }

    public function test_each_plan_comes_with_its_own_space(): void
    {
        $this->assertSame(2 * self::GB, StorageService::planLimit('trial'));
        $this->assertSame(5 * self::GB, StorageService::planLimit('basic'));
        $this->assertSame(50 * self::GB, StorageService::planLimit('clinic'));
        $this->assertSame(150 * self::GB, StorageService::planLimit('pro'));
        // A plan we don't know gets the smallest paid one rather than no limit at all.
        $this->assertSame(5 * self::GB, StorageService::planLimit('gold'));
    }

    public function test_an_accounts_own_allowance_wins_over_its_plans(): void
    {
        $service = $this->serviceUsing(0);
        $this->assertSame(50 * self::GB, $service->limit($this->account('clinic')));
        $this->assertSame(400 * self::GB, $service->limit($this->account('clinic', 400)));
        // Also when it is less than the plan's: an administrator's number is the number.
        $this->assertSame(1 * self::GB, $service->limit($this->account('pro', 1)));
    }

    public function test_the_summary_says_how_full_and_when_to_warn(): void
    {
        $quiet = $this->serviceUsing(10 * self::GB)->summary($this->account('clinic')); // 20% of 50 GB
        $this->assertSame([10 * self::GB, 50 * self::GB, 20, false, false],
            [$quiet['used'], $quiet['limit'], $quiet['percent'], $quiet['warn'], $quiet['full']]);

        $warned = $this->serviceUsing(40 * self::GB)->summary($this->account('clinic')); // exactly WARN_AT
        $this->assertSame([80, true, false], [$warned['percent'], $warned['warn'], $warned['full']]);

        $full = $this->serviceUsing(60 * self::GB)->summary($this->account('clinic'));
        $this->assertSame([100, true, true], [$full['percent'], $full['warn'], $full['full']]);
    }

    public function test_sizes_are_written_for_people(): void
    {
        $this->assertSame('0 B', StorageService::human(0));
        $this->assertSame('512 B', StorageService::human(512));
        $this->assertSame('1 KB', StorageService::human(1024));
        $this->assertSame('20 MB', StorageService::human(20 * 1024 * 1024));
        $this->assertSame('1.5 GB', StorageService::human((int) (1.5 * self::GB)));
        $this->assertSame('150 GB', StorageService::human(150 * self::GB));
    }
}
