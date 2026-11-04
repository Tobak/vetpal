<?php

namespace App\Support;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sending a stored file to whoever is allowed to see it — the clinic reading
 * a patient's file (App\Http\Controllers\Api\AttachmentController) and an
 * animal's owner reading one their vet shared with them
 * (App\Http\Controllers\Api\PortalController).
 *
 * The two readers are authorized in completely different ways and must be;
 * what they share is how the bytes leave, which is the whole of this trait,
 * so the rules below can't come to be kept in one of them and not the other:
 * the type is the one checked when the file was taken in and never sniffed,
 * nothing is read into memory whole, and nothing is ever served by an address
 * of its own — the file goes through the signed-in API, so an S3 bucket stays
 * private.
 */
trait SendsFiles
{
    /**
     * Shown in the browser (inline) or saved (attachment) under its original
     * name. Streamed off whichever disk holds it (App\Services\AttachmentService),
     * so the file never has to be a local one.
     *
     * $immutable: the address always means this file (an attachment's ID never
     * gets other content), so the reader's browser may keep it a year instead
     * of loading it on every view — private, so no shared cache (proxy, CDN)
     * ever stores it. Otherwise App\Http\Middleware\SecurityHeaders makes it
     * no-store, like all API data.
     *
     * @param  array{disk: FilesystemAdapter, path: string, mime: string, name: string, size: int}  $file
     */
    protected function sendFile(array $file, bool $download = false, bool $immutable = false): StreamedResponse
    {
        $response = $file['disk']->response($file['path'], $file['name'], [
            'Content-Type' => $file['mime'],
            // The plain-ASCII fallback name may not contain % / \ or quotes.
            'Content-Disposition' => HeaderUtils::makeDisposition($download ? 'attachment' : 'inline', str_replace(['/', '\\'], '_', $file['name']),
                preg_replace('/[^\x20-\x7E]|[%\/\\\\"]/', '_', Str::ascii($file['name'])) ?: 'file'),
            // The size is in the row already: on S3 it spares the bucket a HEAD per view.
            ...($file['size'] > 0 ? ['Content-Length' => (string) $file['size']] : []),
        ]);
        if ($immutable) {
            // Set after construction: a file response makes itself public by default.
            $response->setPrivate()->setMaxAge(31536000)->setImmutable();
        }

        return $response;
    }
}
