<?php

namespace Tests\Concerns;

use Illuminate\Http\UploadedFile;

/**
 * Real files to upload: UploadedFile::fake() reports its type from the file
 * name, but attachments are checked by their content.
 */
trait MakesUploads
{
    /** @var string[] temporary files, removed after the test */
    private array $uploads = [];

    protected function upload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, $content);
        $this->uploads[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    protected function pdf(string $name = 'lab.pdf'): UploadedFile
    {
        return $this->upload($name, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj "
            ."3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
    }

    /** A plain PNG of the given size. */
    protected function png(int $width = 1600, int $height = 1200, string $name = 'dog.png'): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 232, 134, 42));
        ob_start();
        imagepng($image);

        return $this->upload($name, (string) ob_get_clean());
    }

    protected function tearDownUploads(): void
    {
        foreach ($this->uploads as $path) {
            @unlink($path);
        }
        $this->uploads = [];
    }
}
