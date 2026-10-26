<?php

namespace Tests\Feature\Services;

use App\Models\User;
use App\Services\ReferenceDataService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReferenceDataServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_8_species_and_46_breeds_once_per_user(): void
    {
        $service = app(ReferenceDataService::class);
        [$first, $second] = [User::factory()->create()->id, User::factory()->create()->id];
        $this->assertTrue(Tenant::act($first, fn () => $service->seedIfEmpty()));
        $this->assertFalse(Tenant::act($first, fn () => $service->seedIfEmpty()));
        $this->assertTrue(Tenant::act($second, fn () => $service->seedIfEmpty()), 'a list of their own');

        foreach ([$first, $second] as $user) {
            $this->assertSame(8, DB::table('species')->where('user_id', $user)->count());
            $this->assertSame(46, DB::table('breeds')->where('user_id', $user)->count());
            $this->assertSame(['S001', 'Σκύλος', 'Dog'], array_values((array) DB::table('species')->where('user_id', $user)
                ->orderBy('species_id')->first(['species_id', 'name', 'name_en'])));
            $this->assertSame(17, DB::table('breeds')->where('user_id', $user)->where('species_id', 'S001')->count());
        }
    }
}
