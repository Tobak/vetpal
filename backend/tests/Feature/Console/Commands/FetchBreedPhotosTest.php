<?php

namespace Tests\Feature\Console\Commands;

use App\Repositories\AttachmentRepository;
use App\Services\AttachmentService;
use App\Services\BreedPhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** php artisan vetpal:breed-photos on the test database, with Wikimedia faked. */
class FetchBreedPhotosTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_patients_get_a_credited_photo_of_their_breed(): void
    {
        Storage::fake('local');
        $this->seedClinic();
        $luna = $this->makePatient(['breed_id' => $this->breedId('Dog', 'Labrador')]);
        $image = imagecreatetruecolor(1200, 900);
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();
        Http::fake(fn (Request $r) => str_contains($r->url(), 'api.php')
            ? Http::response(['query' => ['pages' => [['imageinfo' => [[
                'width' => 4000, 'thumburl' => 'https://upload.wikimedia.org/x/960px-lab.jpg', 'descriptionurl' => 'https://commons.wikimedia.org/wiki/File:Lab.jpg',
                'extmetadata' => ['LicenseShortName' => ['value' => 'CC BY 2.0'], 'Artist' => ['value' => 'Jo']],
            ]]]]]])
            : Http::response($jpeg));
        $this->app->bind(BreedPhotoService::class, fn ($app) => new BreedPhotoService(
            $app->make(AttachmentRepository::class), $app->make(AttachmentService::class), ['Dog|Labrador' => ['File:Lab.jpg']], pauseMs: 0));

        $this->artisan('vetpal:breed-photos')->expectsOutputToContain('photo added')->expectsOutputToContain('1 photos added.')->assertSuccessful();
        $photo = DB::table('attachments')->where('patient_id', $luna->patient_id)->where('kind', 'photo')->first();
        $this->assertSame(['Jo · CC BY 2.0 · Wikimedia Commons', 'https://commons.wikimedia.org/wiki/File:Lab.jpg', 'Lab.jpg'], [$photo->source, $photo->source_url, $photo->original_name]);
        $this->assertSame([800, 600], array_slice(getimagesizefromstring(Storage::disk('local')->get($photo->path)), 0, 2));
        $this->api()->getJson("/api/patients/$luna->patient_id/attachments")
            ->assertJsonPath('photo_source.source', 'Jo · CC BY 2.0 · Wikimedia Commons');

        // Run again: kept, not fetched twice.
        $this->artisan('vetpal:breed-photos')->expectsOutputToContain('kept its photo')->expectsOutputToContain('0 photos added.');
        $this->assertSame(1, DB::table('attachments')->where('kind', 'photo')->count());
    }

    public function test_the_curated_list_names_commons_files_for_every_breed_in_the_reference_data(): void
    {
        $photos = require database_path('data/breed_photos.php');
        foreach ($photos as $key => $files) {
            $this->assertMatchesRegularExpression('/^[A-Z][a-z]+\|.+$/', $key);
            foreach ($files as $file) {
                $this->assertMatchesRegularExpression('/^File:.+\.(jpe?g|JPE?G)$/', $file, $key);
            }
        }
        foreach (['Dog', 'Cat'] as $species) {
            $this->assertArrayHasKey("$species|Mixed", $photos, 'fallback for breeds without a list');
        }
    }
}
