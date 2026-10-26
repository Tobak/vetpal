<?php

namespace Tests\Unit\Services;

use App\Repositories\AttachmentRepository;
use App\Services\AttachmentService;
use App\Services\BreedPhotoService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/** BreedPhotoService with Wikimedia faked (no network) and mocked storage. */
class BreedPhotoServiceTest extends TestCase
{
    private MockInterface&AttachmentRepository $repo;

    private MockInterface&AttachmentService $attachments;

    private const PHOTOS = [
        'Dog|Labrador' => ['File:Lab one.jpg', 'File:Lab two.jpg'],
        'Dog|Mixed' => ['File:Mutt.jpg'],
        'Cat|Persian' => ['File:Non-free.jpg'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = Mockery::mock(AttachmentRepository::class);
        $this->attachments = Mockery::mock(AttachmentService::class);
    }

    private function service(): BreedPhotoService
    {
        return new BreedPhotoService($this->repo, $this->attachments, self::PHOTOS, pauseMs: 0);
    }

    /** Commons answers: imageinfo per title (width, licence, author), and a small JPEG for every download. */
    private function fakeCommons(array $widths = []): void
    {
        $image = imagecreatetruecolor(20, 10);
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();
        Http::fake(function (Request $request) use ($widths, $jpeg) {
            if (! str_contains($request->url(), 'api.php')) {
                return Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg']);
            }
            $title = $request->data()['titles'];
            $free = $title !== 'File:Non-free.jpg';

            return Http::response(['query' => ['pages' => [['title' => $title, 'imageinfo' => [[
                'width' => $widths[$title] ?? 3000,
                'thumburl' => 'https://upload.wikimedia.org/thumb/'.rawurlencode($title).'/'.$request->data()['iiurlwidth'].'px.jpg',
                'url' => 'https://upload.wikimedia.org/original.jpg',
                'descriptionurl' => 'https://commons.wikimedia.org/wiki/'.rawurlencode($title),
                'extmetadata' => [
                    'LicenseShortName' => ['value' => $free ? 'CC BY-SA 4.0' : 'Fair use'],
                    'Artist' => ['value' => '<a href="//commons.wikimedia.org/wiki/User:Ann">Ann &amp; Bo</a>'],
                ],
            ]]]]]]);
        });
    }

    public function test_patients_of_a_breed_get_its_photos_in_turn_with_their_credit(): void
    {
        $this->fakeCommons();
        $this->repo->shouldReceive('patientsWithBreed')->andReturn([
            (object) ['patient_id' => 'P001', 'species' => 'Dog', 'breed' => 'Labrador', 'has_photo' => 0],
            (object) ['patient_id' => 'P002', 'species' => 'Dog', 'breed' => 'Labrador', 'has_photo' => 0],
            (object) ['patient_id' => 'P003', 'species' => 'Dog', 'breed' => 'Labrador', 'has_photo' => 0],
            (object) ['patient_id' => 'P004', 'species' => 'Dog', 'breed' => null, 'has_photo' => 0],          // → Dog|Mixed
            (object) ['patient_id' => 'P005', 'species' => 'Dog', 'breed' => 'Labrador', 'has_photo' => 1],    // kept
            (object) ['patient_id' => 'P006', 'species' => 'Hamster', 'breed' => 'Russian Dwarf', 'has_photo' => 0],
        ]);
        $given = [];
        $this->attachments->shouldReceive('setPhotoFromFile')->times(4)->andReturnUsing(function ($id, $path, $name, $source, $url) use (&$given) {
            $this->assertFileExists($path);
            $given[$id] = [$name, $source, $url];

            return [];
        });

        $report = $this->service()->fill();
        $this->assertSame(['photo added', 'photo added', 'photo added', 'photo added', 'kept its photo', 'no photos for this species'], array_column($report, 'result'));
        $this->assertSame(['Lab one.jpg', 'Lab two.jpg', 'Lab one.jpg', 'Mutt.jpg'], array_column($given, 0));
        $this->assertSame('Ann & Bo · CC BY-SA 4.0 · Wikimedia Commons', $given['P001'][1]);
        $this->assertSame('https://commons.wikimedia.org/wiki/File%3ALab%20one.jpg', $given['P001'][2]);
        // Each file is fetched once per run; Wikimedia is told who's asking.
        Http::assertSentCount(3 * 2);
        Http::assertSent(fn (Request $r) => $r->hasHeader('User-Agent', 'VetPal/1.0 (veterinary clinic app; sample patient photos)'));
    }

    public function test_replace_also_gives_patients_with_a_photo_a_new_one(): void
    {
        $this->fakeCommons();
        $this->repo->shouldReceive('patientsWithBreed')->andReturn([(object) ['patient_id' => 'P005', 'species' => 'Dog', 'breed' => 'Labrador', 'has_photo' => 1]]);
        $this->attachments->shouldReceive('setPhotoFromFile')->once()->andReturn([]);
        $this->assertSame('photo added', $this->service()->fill(replace: true)[0]['result']);
    }

    public function test_only_freely_licensed_files_are_used(): void
    {
        $this->fakeCommons();
        $this->repo->shouldReceive('patientsWithBreed')->andReturn([(object) ['patient_id' => 'P007', 'species' => 'Cat', 'breed' => 'Persian', 'has_photo' => 0]]);
        $this->attachments->shouldNotReceive('setPhotoFromFile');
        $this->assertSame('failed: File:Non-free.jpg is not freely licensed (Fair use)', $this->service()->fill()[0]['result']);
    }

    public function test_small_images_come_as_a_standard_thumbnail_not_the_original(): void
    {
        $this->fakeCommons(['File:Lab one.jpg' => 944]);
        $photo = $this->service()->fetch('File:Lab one.jpg');
        @unlink($photo['path']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/500px.jpg'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'original.jpg'));
    }

    public function test_rate_limits_are_waited_out_and_retried(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            return ++$calls < 3 ? Http::response('slow down', 429, ['Retry-After' => '1']) : Http::response(['query' => ['pages' => [['missing' => true]]]]);
        });
        try {
            $this->service()->fetch('File:Gone.jpg');
            $this->fail('expected not found');
        } catch (RuntimeException $e) {
            $this->assertSame('File:Gone.jpg not found on Wikimedia Commons', $e->getMessage());
        }
        $this->assertSame(3, $calls);
    }

    public function test_which_list_a_patient_uses(): void
    {
        $service = $this->service();
        $this->assertSame('Dog|Labrador', $service->listFor('Dog', 'Labrador'));
        $this->assertSame('Dog|Mixed', $service->listFor('Dog', 'Beagle'));
        $this->assertNull($service->listFor('Snake', null));
    }
}
