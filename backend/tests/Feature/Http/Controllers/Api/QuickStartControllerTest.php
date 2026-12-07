<?php

namespace Tests\Feature\Http\Controllers\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class QuickStartControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_needs_a_login(): void
    {
        $this->getJson('/api/quick-start')->assertUnauthorized();
    }

    /** The account holder's: a colleague neither reads it nor adds a list from it. */
    public function test_a_colleague_is_refused(): void
    {
        $this->seedClinic();
        $nurse = $this->subUser();

        $this->actingAs($nurse, 'sanctum')->getJson('/api/quick-start')->assertForbidden();
        $this->actingAs($nurse, 'sanctum')->postJson('/api/quick-start/materials')->assertForbidden();
        $this->assertSame(0, DB::table('products')->count());
    }

    /** Adding a list in the page's language, once, logged as one act. Another name is no route. */
    public function test_adds_a_list_in_the_pages_language(): void
    {
        $this->seedClinic();

        $this->api()->getJson('/api/quick-start', ['X-Locale' => 'el'])->assertOk()
            ->assertJsonPath('steps.services', false)->assertJsonPath('kits.services', 32);
        $this->api()->postJson('/api/quick-start/services', [], ['X-Locale' => 'el'])->assertOk()->assertJsonPath('added', 32);
        $this->api()->postJson('/api/quick-start/services', [], ['X-Locale' => 'el'])->assertOk()->assertJsonPath('added', 0);
        $this->assertTrue(DB::table('services')->where('name', 'Εξέταση')->where('price', 0)->where('vat_rate', 24)->exists());
        $this->api()->getJson('/api/quick-start', ['X-Locale' => 'el'])->assertJsonPath('steps.services', true)->assertJsonPath('kits.services', 0);
        $this->assertSame(1, DB::table('activity_log')->where('action', 'starter_added')->where('subject_table', 'services')->count());

        $this->api()->postJson('/api/quick-start/controlled')->assertNotFound();
        $this->api()->postJson('/api/quick-start/owners')->assertNotFound();
    }

    /** Put away and brought back, as /api/user says it. */
    public function test_hide_and_show_follow_on_the_user(): void
    {
        $this->seedClinic();
        $this->api()->getJson('/api/user', ['Referer' => 'http://localhost/'])->assertJsonPath('user.quick_start', true);

        $this->api()->postJson('/api/quick-start/hide')->assertOk()->assertJsonPath('quick_start', false);
        $this->user->refresh(); // api() signs in as this model, which the write did not touch
        $this->api()->getJson('/api/user', ['Referer' => 'http://localhost/'])->assertJsonPath('user.quick_start', false);

        $this->api()->postJson('/api/quick-start/show')->assertOk();
        $this->user->refresh(); // api() signs in as this model, which the write did not touch
        $this->api()->getJson('/api/user', ['Referer' => 'http://localhost/'])->assertJsonPath('user.quick_start', true);
    }
}
