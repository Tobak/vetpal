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
 *
 * And **nothing is shown from the browser's cache without asking**: a file is
 * `no-cache` with an ETag, so the browser may keep the bytes but must check
 * with us before each view, and we answer 304 only after the reader has been
 * authorized again (the caller found the row first). A file kept for a year
 * unasked (`max-age`, `immutable`) was shown to whoever used that browser
 * next — signed out, or signed in as somebody else.
 */
trait SendsFiles
{
    /**
     * Shown in the browser (inline) or saved (attachment) under its original
     * name. Streamed off whichever disk holds it (App\Services\AttachmentService),
     * so the file never has to be a local one.
     *
     * Kept by the reader's browser only to be asked about: the ETag is the
     * stored path's hash (every stored file has a path of its own and never
     * other content), so an unchanged file costs a 304 and no read of the
     * disk — private, so no shared cache (proxy, CDN) ever stores it.
     *
     * @param  array{disk: FilesystemAdapter, path: string, mime: string, name: string, size: int}  $file
     */
    protected function sendFile(array $file, bool $download = false): StreamedResponse
    {
        $etag = '"'.substr(hash('sha256', $file['path']), 0, 32).'"';
        if (in_array($etag, request()->getETags(), true)) {
            return $this->revalidated(new StreamedResponse(null, 304), $etag);
        }

        $response = $file['disk']->response($file['path'], $file['name'], [
            'Content-Type' => $file['mime'],
            // The plain-ASCII fallback name may not contain % / \ or quotes.
            'Content-Disposition' => HeaderUtils::makeDisposition($download ? 'attachment' : 'inline', str_replace(['/', '\\'], '_', $file['name']),
                preg_replace('/[^\x20-\x7E]|[%\/\\\\"]/', '_', Str::ascii($file['name'])) ?: 'file'),
            // The size is in the row already: on S3 it spares the bucket a HEAD per view.
            ...($file['size'] > 0 ? ['Content-Length' => (string) $file['size']] : []),
        ]);

        return $this->revalidated($response, $etag);
    }

    /** Set after construction: a file response makes itself public by default. */
    private function revalidated(StreamedResponse $response, string $etag): StreamedResponse
    {
        $response->headers->set('Cache-Control', 'private, no-cache');
        $response->headers->set('ETag', $etag);

        return $response;
    }
}
