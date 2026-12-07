<?php

namespace Tests\Feature\Services;

use App\Services\QuickStartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class QuickStartServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    /** A new clinic: nothing done but the lists to offer, and each list added once however often it is pressed. */
    public function test_a_new_clinic_adds_each_list_once(): void
    {
        $this->seedClinic();
        $other = $this->otherClinic();
        $service = app(QuickStartService::class);

        $state = $service->state('it', $this->user->id);
        $this->assertSame(['vets' => false, 'patients' => false, 'appointments' => false, 'visits' => false,
            'materials' => false, 'services' => false, 'people' => false, 'forum' => false, 'breeds' => false], $state['steps']);
        $this->assertSame(12, $state['kits']['breeds'], 'the Spanish and the Italian dogs and horses a Greek clinic has not got');

        $materials = $service->add('materials', 'it');
        $this->assertSame($state['kits']['materials'], $materials);
        $this->assertSame(0, $service->add('materials', 'it'));
        $this->assertSame(0, $service->add('materials', 'it'), 'nor a third time');
        $this->assertSame($materials, DB::table('products')->where('user_id', $this->user->id)->count());
        $this->assertSame(0, DB::table('products')->where('user_id', $other->id)->count(), 'the other clinic is untouched');
        $this->assertSame(['vaccine', 'dose', 22], array_values((array) DB::table('products')
            ->where('user_id', $this->user->id)->where('name', 'Vaccino antirabbico')->first(['category', 'unit', 'vat_rate'])));
        $this->assertSame(0, DB::table('products')->where('category', 'controlled')->count());

        $this->assertSame(12, $service->add('breeds', 'it'));
        $this->assertTrue(DB::table('breeds')->where('user_id', $this->user->id)->where('name', 'Galgo spagnolo')->doesntExist());
        $this->assertTrue(DB::table('breeds')->where('user_id', $this->user->id)->where('name', 'Levriero spagnolo')
            ->where('name_en', 'Spanish Greyhound')->where('species_id', 'S001')->exists());
        $this->assertSame(0, $service->add('breeds', 'el'), 'there now, whatever language asks');

        $state = $service->state('it', $this->user->id);
        $this->assertTrue($state['steps']['materials']);
        $this->assertSame(['materials' => 0, 'services' => 32, 'breeds' => 0], $state['kits']);
    }

    /**
     * A clinic opened before a species was on the list gets it from the same
     * button, with its breeds, in the page's language.
     */
    public function test_an_older_clinic_gets_the_species_added_since(): void
    {
        $this->seedClinic();
        DB::table('species')->where('user_id', $this->user->id)->whereIn('name_en', ['Horse', 'Snake'])->delete();

        $this->assertSame(10 + (1 + 7) + (1 + 2), app(QuickStartService::class)->add('breeds', 'es'));
        $horse = (array) DB::table('species')->where('user_id', $this->user->id)->where('name_en', 'Horse')->first();
        $this->assertSame('Caballo', $horse['name'] ?? null);
        $this->assertSame(7, DB::table('breeds')->where('user_id', $this->user->id)->where('species_id', $horse['species_id'] ?? null)->count());
        $this->assertTrue(DB::table('breeds')->where('user_id', $this->user->id)->where('name', 'Pitón real')->exists());
    }

    /** A colleague, or an invitation still waiting, ticks off the people step. */
    public function test_people_is_done_by_a_colleague(): void
    {
        $this->seedClinic();
        $this->subUser();

        $this->assertTrue(app(QuickStartService::class)->state('el', $this->user->id)['steps']['people']);
    }
}
