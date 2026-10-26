<?php

namespace App\Services;

use App\Repositories\AttachmentRepository;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Sample patient photos from Wikimedia Commons, by species and breed:
 * the hand-picked files of database/data/breed_photos.php, given in turn to
 * patients of the same breed. Each file's licence is checked again when
 * fetched (only free ones are used) and its credit is stored with the photo.
 */
class BreedPhotoService
{
    private const API = 'https://commons.wikimedia.org/w/api.php';

    /** Wikimedia asks API clients to say who they are. */
    private const USER_AGENT = 'VetPal/1.0 (veterinary clinic app; sample patient photos)';

    /** Licences that allow the photo to be shown here with a credit. */
    private const FREE = '/^(CC0|Public domain|PD|CC BY(-SA)? \d(\.\d)?)/i';

    /**
     * Width fetched: one of Wikimedia's standard thumbnail sizes (others are rate-limited when not
     * cached); AttachmentService then stores the photo at most 800 px.
     */
    private const WIDTH = 960;

    private const SMALL_WIDTH = 500;

    /** Wikimedia rate-limits busy clients (HTTP 429): a pause between photos, and patient retries. */
    private const PAUSE_MS = 1500;

    private const RETRIES = 4;

    /** @var array<string, string[]> "Species|Breed" => Commons file titles */
    private array $photos;

    public function __construct(private AttachmentRepository $attachments, private AttachmentService $service, ?array $photos = null, private int $pauseMs = self::PAUSE_MS)
    {
        $this->photos = $photos ?? require database_path('data/breed_photos.php');
    }

    /**
     * Give patients a photo of their species and breed: those without one,
     * or every patient with $replace.
     *
     * @return array<int, array{patient: string, breed: string, file: ?string, result: string}>
     */
    public function fill(bool $replace = false): array
    {
        $report = [];
        $turn = [];      // how many patients of each list have had their turn
        $fetched = [];   // file title => downloaded photo, fetched once per run
        foreach ($this->attachments->patientsWithBreed() as $p) {
            $key = $this->listFor((string) $p->species, $p->breed);
            $breed = $p->species.($p->breed ? ' / '.$p->breed : '');
            if ($key === null) {
                $report[] = ['patient' => $p->patient_id, 'breed' => $breed, 'file' => null, 'result' => 'no photos for this species'];

                continue;
            }
            $file = $this->photos[$key][($turn[$key] = ($turn[$key] ?? -1) + 1) % count($this->photos[$key])];
            if ($p->has_photo && ! $replace) {
                $report[] = ['patient' => $p->patient_id, 'breed' => $breed, 'file' => null, 'result' => 'kept its photo'];

                continue;
            }
            try {
                if (! isset($fetched[$file]) && $fetched) {
                    usleep($this->pauseMs * 1000); // be gentle with Wikimedia
                }
                $photo = $fetched[$file] ??= $this->fetch($file);
                $this->service->setPhotoFromFile($p->patient_id, $photo['path'], $photo['name'], $photo['source'], $photo['url']);
                $report[] = ['patient' => $p->patient_id, 'breed' => $breed, 'file' => $file, 'result' => 'photo added'];
            } catch (RequestException $e) {
                $report[] = ['patient' => $p->patient_id, 'breed' => $breed, 'file' => $file, 'result' => 'failed: Wikimedia answered HTTP '.$e->response->status()];
            } catch (\Throwable $e) {
                $report[] = ['patient' => $p->patient_id, 'breed' => $breed, 'file' => $file, 'result' => 'failed: '.mb_substr($e->getMessage(), 0, 200)];
            }
        }
        foreach ($fetched as $photo) {
            @unlink($photo['path']);
        }

        return $report;
    }

    /** The list for a species and breed, else the species' "Mixed" list; null if none. */
    public function listFor(string $species, ?string $breed): ?string
    {
        foreach (["$species|$breed", "$species|Mixed"] as $key) {
            if (! empty($this->photos[$key])) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Download a Commons file at 800 px, after checking its licence.
     *
     * @return array{path: string, name: string, source: string, url: string}
     *
     * @throws RuntimeException not found, not freely licensed, or not downloadable
     */
    public function fetch(string $title): array
    {
        $info = $this->imageInfo($title, self::WIDTH) ?? throw new RuntimeException("$title not found on Wikimedia Commons");
        // A narrower image would come as its original file, which Wikimedia limits much more
        // strictly than thumbnails: take the next standard thumbnail size down instead.
        if (($info['width'] ?? 0) <= self::WIDTH) {
            $info = $this->imageInfo($title, self::SMALL_WIDTH) ?? $info;
        }
        $meta = $info['extmetadata'] ?? [];
        $licence = $this->text($meta['LicenseShortName']['value'] ?? '');
        if (! preg_match(self::FREE, $licence)) {
            throw new RuntimeException("$title is not freely licensed ($licence)");
        }
        $author = $this->text($meta['Artist']['value'] ?? '') ?: 'unknown author';
        $bytes = $this->http(60)->get($info['thumburl'] ?? $info['url'])->throw()->body();
        $path = tempnam(sys_get_temp_dir(), 'vp-photo');
        file_put_contents($path, $bytes);

        return [
            'path' => $path,
            'name' => mb_substr(preg_replace('/^File:/', '', $title), 0, 255),
            'source' => mb_substr("$author · $licence · Wikimedia Commons", 0, 255),
            'url' => $info['descriptionurl'] ?? 'https://commons.wikimedia.org/wiki/'.rawurlencode(str_replace(' ', '_', $title)),
        ];
    }

    /** Commons' details of a file, with a thumbnail of the given width; null if there's no such file. */
    private function imageInfo(string $title, int $width): ?array
    {
        return $this->http(30)->get(self::API, [
            'action' => 'query', 'format' => 'json', 'formatversion' => 2, 'titles' => $title,
            'prop' => 'imageinfo', 'iiprop' => 'url|size|extmetadata', 'iiurlwidth' => $width,
        ])->throw()->json('query.pages.0.imageinfo.0');
    }

    /**
     * A request that identifies VetPal and, when rate-limited (429) or on a
     * server error, waits — as long as Retry-After asks, else 2, 4, 8… s — and tries again.
     */
    private function http(int $timeout): PendingRequest
    {
        return Http::withUserAgent(self::USER_AGENT)->timeout($timeout)->retry(self::RETRIES, function (int $attempt, \Throwable $e) {
            $after = $e instanceof RequestException ? (int) $e->response->header('Retry-After') : 0;

            return min(60, $after ?: 2 ** $attempt) * $this->pauseMs / self::PAUSE_MS * 1000;
        }, fn (\Throwable $e) => $e instanceof RequestException && ($e->response->status() === 429 || $e->response->serverError()), throw: false);
    }

    /** Commons metadata is HTML: plain text, on one line. */
    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)) ?? '');
    }
}
