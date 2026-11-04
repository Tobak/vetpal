<?php

namespace Tests\Unit\Support;

use App\Support\SendsFiles;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * How a stored file's bytes leave, for the clinic reading a patient's file and
 * for an owner reading one their vet shared with them. The two are authorized
 * in completely different ways; this is the part they share, so neither can
 * drift from the rules below.
 */
class SendsFilesTest extends TestCase
{
    private object $sender;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::disk('local')->put('attachments/x.pdf', '%PDF-1.4');
        $this->sender = new class
        {
            use SendsFiles;

            public function send(array $file, bool $download = false, bool $immutable = false)
            {
                return $this->sendFile($file, $download, $immutable);
            }
        };
    }

    /** @return array{disk: FilesystemAdapter, path: string, mime: string, name: string, size: int} */
    private function file(string $name = 'Ούρα 20-10.pdf', int $size = 8): array
    {
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('local');

        return ['disk' => $disk, 'path' => 'attachments/x.pdf', 'mime' => 'application/pdf', 'name' => $name, 'size' => $size];
    }

    public function test_the_type_is_the_stored_one_and_the_size_comes_from_the_row(): void
    {
        $response = $this->sender->send($this->file());

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('8', $response->headers->get('Content-Length'));
    }

    public function test_it_is_shown_in_the_browser_unless_it_is_asked_for_as_a_download(): void
    {
        $this->assertStringStartsWith('inline;', (string) $this->sender->send($this->file())->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('attachment;', (string) $this->sender->send($this->file(), download: true)->headers->get('Content-Disposition'));
    }

    /** The plain-ASCII fallback name may hold no slash, percent or quote. */
    public function test_a_greek_name_travels_twice_over_and_the_fallback_is_plain(): void
    {
        $disposition = (string) $this->sender->send($this->file())->headers->get('Content-Disposition');

        $this->assertStringContainsString('filename="Oura 20-10.pdf"', $disposition);
        $this->assertStringContainsString("filename*=utf-8''%CE%9F%CF%8D%CF%81%CE%B1%2020-10.pdf", $disposition);
    }

    public function test_a_name_with_a_slash_in_it_cannot_break_the_header(): void
    {
        $disposition = (string) $this->sender->send($this->file('a/b\\c".pdf'))->headers->get('Content-Disposition');

        $this->assertStringContainsString('filename=a_b_c_.pdf', $disposition);
        $this->assertStringNotContainsString('a/b', $disposition);
    }

    /**
     * An attachment's id never gets other content, so the reader's browser may
     * keep it — privately, so no proxy or CDN ever stores somebody's lab result.
     */
    public function test_an_immutable_file_is_cached_privately_and_only_then(): void
    {
        $this->assertSame('immutable, max-age=31536000, private',
            $this->sender->send($this->file(), immutable: true)->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('max-age=31536000',
            (string) $this->sender->send($this->file())->headers->get('Cache-Control'));
    }
}
