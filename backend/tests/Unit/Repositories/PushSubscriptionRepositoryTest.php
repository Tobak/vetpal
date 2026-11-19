<?php

namespace Tests\Unit\Repositories;

use App\Repositories\PushSubscriptionRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

/**
 * The devices an owner is told on, as prepared.
 *
 * One read here crosses clinics — the only one this class has — and it is
 * the read the whole feature turns on, so what matters is the shape of it:
 * **both** halves of the owner's key compared, both bound, the clinic's own
 * open/closed test on the join, and the link to an account made through the
 * address on the owner's row and nothing else. Anything looser would let a
 * push reach somebody the portal would not show the row to.
 */
class PushSubscriptionRepositoryTest extends TestCase
{
    use CapturesQueries;

    private PushSubscriptionRepository $devices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->devices = new PushSubscriptionRepository;
    }

    public function test_the_devices_of_an_owner_are_found_by_the_whole_pair_bound(): void
    {
        $queries = $this->captureQueries(fn () => $this->devices->forOwner(7, 'O001'));
        $sql = $this->sqlOf($queries);

        $this->assertStringContainsString('from `portal_push_subscriptions`', $sql);
        // Both halves of the owner's key: O001 is every clinic's first owner.
        $this->assertStringContainsString('`o`.`user_id` = ?', $sql);
        $this->assertStringContainsString('`o`.`owner_id` = ?', $sql);
        $this->assertSame([7, 'O001', true], array_slice($this->bindingsOf($queries), 0, 3));
    }

    public function test_the_only_link_to_an_account_is_the_address_on_the_owners_row(): void
    {
        $sql = $this->sqlOf($this->captureQueries(fn () => $this->devices->forOwner(7, 'O001')));

        $this->assertStringContainsString('inner join `portal_users` as `pu` on `pu`.`id` = `s`.`portal_user_id`', $sql);
        $this->assertStringContainsString('inner join `owners` as `o` on `o`.`email` = `pu`.`email`', $sql);
    }

    public function test_a_closed_clinic_tells_nobody_anything(): void
    {
        $sql = $this->sqlOf($this->captureQueries(fn () => $this->devices->forOwner(7, 'O001')));

        // The same door App\Http\Middleware\EnsureClinicOpen shuts on the clinic.
        $this->assertStringContainsString('`u`.`active` = ?', $sql);
        $this->assertStringContainsString('`u`.`ends_at` is null', $sql);
        $this->assertStringContainsString('`u`.`ends_at` > ?', $sql);
    }

    public function test_the_clinics_own_name_comes_with_them_rather_than_in_a_second_query(): void
    {
        $queries = $this->captureQueries(fn () => $this->devices->forOwner(7, 'O001'));

        $this->assertCount(1, $queries);
        $this->assertStringContainsString("coalesce(nullif(`u`.`clinic_name`, ''), `u`.`name`) as `clinic`", $this->sqlOf($queries));
    }

    public function test_a_device_is_listed_by_the_hash_of_its_endpoint_so_a_second_time_replaces_it(): void
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/abc123';
        $queries = $this->captureQueries(fn () => $this->devices->put(4, $endpoint, 'p256', 'auth'));
        $sql = $this->sqlOf($queries);

        $this->assertStringContainsString('insert into `portal_push_subscriptions`', $sql);
        $this->assertStringContainsString('on duplicate key update', $sql);
        $bindings = $this->bindingsOf($queries);
        $this->assertContains($endpoint, $bindings);
        $this->assertContains(hash('sha256', $endpoint), $bindings);
        // Never the URL itself in a where: the hash is the row's identity.
        $this->assertStringNotContainsString('`endpoint` = ?', $sql);
    }

    public function test_only_the_signed_in_account_may_unlist_its_own_device(): void
    {
        $endpoint = 'https://updates.push.services.mozilla.com/wpush/v2/xyz';
        $queries = $this->captureQueries(fn () => $this->devices->forget(4, $endpoint));
        $sql = $this->sqlOf($queries);

        $this->assertStringContainsString('delete from `portal_push_subscriptions`', $sql);
        // An endpoint is not a secret, so the account is in the where as well.
        $this->assertStringContainsString('`portal_user_id` = ?', $sql);
        $this->assertStringContainsString('`endpoint_hash` = ?', $sql);
        $this->assertSame([4, hash('sha256', $endpoint)], $this->bindingsOf($queries));
    }

    public function test_every_device_of_one_account_goes_in_one_statement(): void
    {
        $queries = $this->captureQueries(fn () => $this->devices->forgetAll(4));

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('delete from `portal_push_subscriptions`', $this->sqlOf($queries));
        $this->assertSame([4], $this->bindingsOf($queries));
    }

    public function test_a_dead_device_is_dropped_by_its_own_id(): void
    {
        $queries = $this->captureQueries(fn () => $this->devices->drop(11));

        $this->assertStringContainsString('delete from `portal_push_subscriptions` where `id` = ?', $this->sqlOf($queries));
        $this->assertSame([11], $this->bindingsOf($queries));
    }

    public function test_stamping_nothing_asks_nothing(): void
    {
        $this->assertSame([], $this->captureQueries(fn () => $this->devices->stampSent([])));
    }

    public function test_what_was_sent_is_stamped_in_one_statement(): void
    {
        $queries = $this->captureQueries(fn () => $this->devices->stampSent([3, 5]));

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('update `portal_push_subscriptions` set `last_sent_at` = ?', $this->sqlOf($queries));
        $this->assertStringContainsString('`id` in (?, ?)', $this->sqlOf($queries));
    }
}
