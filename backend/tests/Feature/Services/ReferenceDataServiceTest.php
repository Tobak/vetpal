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

    public function test_seeds_18_species_and_64_breeds_once_per_user(): void
    {
        $service = app(ReferenceDataService::class);
        [$first, $second] = [User::factory()->create()->id, User::factory()->create()->id];
        $this->assertTrue(Tenant::act($first, fn () => $service->seedIfEmpty()));
        $this->assertFalse(Tenant::act($first, fn () => $service->seedIfEmpty()));
        $this->assertTrue(Tenant::act($second, fn () => $service->seedIfEmpty()), 'a list of their own');

        foreach ([$first, $second] as $user) {
            $this->assertSame(18, DB::table('species')->where('user_id', $user)->count());
            $this->assertSame(64, DB::table('breeds')->where('user_id', $user)->count());
            $this->assertSame(['S001', 'Σκύλος', 'Dog'], array_values((array) DB::table('species')->where('user_id', $user)
                ->orderBy('species_id')->first(['species_id', 'name', 'name_en'])));
            $this->assertSame(17, DB::table('breeds')->where('user_id', $user)->where('species_id', 'S001')->count());
        }
    }

    /** In Italian: the same species, Italy's own dogs instead of Greece's. */
    public function test_an_italian_clinic_reads_italian_names(): void
    {
        $user = User::factory()->create()->id;
        $this->assertTrue(Tenant::act($user, fn () => app(ReferenceDataService::class)->seedIfEmpty('it')));

        $this->assertSame(18, DB::table('species')->where('user_id', $user)->count());
        $this->assertSame(['Cane', 'Dog'], array_values((array) DB::table('species')->where('user_id', $user)
            ->where('species_id', 'S001')->first(['name', 'name_en'])));
        $dogs = DB::table('breeds')->where('user_id', $user)->where('species_id', 'S001')->pluck('name')->all();
        $this->assertContains('Cane Corso', $dogs);
        $this->assertContains('Meticcio', $dogs);
        $this->assertNotContains('Segugio cretese', $dogs);
        $this->assertSame(19, count($dogs)); // 14 everybody's + 5 Italian
    }
}
