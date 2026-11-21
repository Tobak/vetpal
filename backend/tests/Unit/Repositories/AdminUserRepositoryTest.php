<?php

namespace Tests\Unit\Repositories;

use App\Repositories\AdminUserRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

class AdminUserRepositoryTest extends TestCase
{
    use CapturesQueries;

    /** What was typed travels as a binding, escaped so a % or _ is a character. */
    public function test_the_search_is_bound_and_escaped(): void
    {
        $q = $this->captureQueries(fn () => (new AdminUserRepository)->page(['q' => "50%' OR 1=1"]));

        $sql = $this->sqlOf($q);
        $this->assertStringNotContainsString('OR 1=1', $sql);
        $this->assertContains("%50\\%' OR 1=1%", $this->bindingsOf($q));
        // The holder's practice is searched as well as the login itself.
        $this->assertStringContainsString('`h`.`clinic_name` like ?', $sql);
    }

    public function test_a_page_is_capped_and_ordered_by_name_then_id(): void
    {
        $q = $this->captureQueries(fn () => (new AdminUserRepository)->page(['limit' => 5000, 'offset' => -3]));

        $this->assertStringContainsString('order by `u`.`name` asc, `u`.`id` asc limit 100 offset 0', $q[0]['query']);
        // The count is asked without the page's own subqueries.
        $this->assertStringNotContainsString('sessions', $q[1]['query']);
    }
}
