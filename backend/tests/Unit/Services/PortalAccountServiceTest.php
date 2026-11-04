<?php

namespace Tests\Unit\Services;

use App\Models\PortalUser;
use App\Repositories\PortalLinkRepository;
use App\Repositories\PortalRepository;
use App\Services\PortalAccountService;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Whether a portal account still belongs to anybody. The rule is that it does
 * for as long as **some** clinic lists the address, and that the last one
 * changing it takes the account with it.
 */
class PortalAccountServiceTest extends TestCase
{
    private MockInterface&PortalRepository $portal;

    private MockInterface&PortalLinkRepository $accounts;

    private PortalAccountService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->portal = Mockery::mock(PortalRepository::class);
        $this->accounts = Mockery::mock(PortalLinkRepository::class);
        $this->service = new PortalAccountService($this->portal, $this->accounts);
    }

    public function test_an_address_is_compared_as_it_is_stored(): void
    {
        $this->assertSame('maria@example.com', PortalAccountService::address('  Maria@Example.COM '));
        $this->assertSame('', PortalAccountService::address(null));
        $this->assertSame('', PortalAccountService::address(42));
    }

    public function test_who_they_are_asks_only_about_the_clinics_that_are_open(): void
    {
        $rows = [(object) ['user_id' => 1, 'owner_id' => 'O001', 'clinic' => 'A', 'clinic_email' => 'a@example.com']];
        $this->portal->shouldReceive('ownersByEmail')->once()->with('maria@example.com')->andReturn($rows);

        $who = $this->service->who(new PortalUser(['email' => 'Maria@Example.com']));

        $this->assertSame([['user_id' => 1, 'owner_id' => 'O001']], $who->pairs());
    }

    public function test_whether_anybody_lists_it_counts_every_clinic(): void
    {
        $this->portal->shouldReceive('ownersByEmail')->once()
            ->with('maria@example.com', false)->andReturn([(object) ['user_id' => 1, 'owner_id' => 'O001']]);

        $this->assertTrue($this->service->listed('maria@example.com'));
    }

    public function test_an_account_still_listed_somewhere_is_left_alone(): void
    {
        $this->portal->shouldReceive('ownersByEmail')->with('maria@example.com', false)
            ->andReturn([(object) ['user_id' => 7, 'owner_id' => 'O004']]);
        $this->accounts->shouldNotReceive('delete');
        $this->accounts->shouldNotReceive('forgetLinks');

        $this->assertFalse($this->service->forgetIfUnlisted('maria@example.com'));
    }

    public function test_an_account_nobody_lists_goes_with_its_links(): void
    {
        $user = new PortalUser(['email' => 'maria@example.com']);
        $this->portal->shouldReceive('ownersByEmail')->with('maria@example.com', false)->andReturn([]);
        $this->accounts->shouldReceive('forgetLinks')->once()->with('maria@example.com');
        $this->accounts->shouldReceive('byEmail')->once()->with('maria@example.com')->andReturn($user);
        $this->accounts->shouldReceive('delete')->once()->with($user);

        $this->assertTrue($this->service->forgetIfUnlisted('maria@example.com'));
    }

    /** A link out for an address nobody lists would make an account that could read nothing. */
    public function test_a_live_link_for_an_unlisted_address_goes_even_without_an_account(): void
    {
        $this->portal->shouldReceive('ownersByEmail')->with('maria@example.com', false)->andReturn([]);
        $this->accounts->shouldReceive('forgetLinks')->once()->with('maria@example.com');
        $this->accounts->shouldReceive('byEmail')->once()->andReturn(null);
        $this->accounts->shouldNotReceive('delete');

        $this->assertFalse($this->service->forgetIfUnlisted('maria@example.com'));
    }

    public function test_nothing_at_all_is_asked_about_an_empty_address(): void
    {
        $this->portal->shouldNotReceive('ownersByEmail');

        $this->assertFalse($this->service->forgetIfUnlisted('   '));
    }

    public function test_the_sweep_is_the_repositorys_own(): void
    {
        $this->accounts->shouldReceive('deleteOrphans')->once()->andReturn(3);

        $this->assertSame(3, $this->service->forgetOrphans());
    }
}
