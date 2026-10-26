<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AttachmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * A patient's files and photo:
 *   GET    /patients/{id}/attachments[?record_id=H001]  list (+ the photo's ID)
 *   POST   /patients/{id}/attachments                   upload one file (multipart: file, kind, title, document_date, record_id)
 *   GET    /attachments/{id}/file[?download=1]          the file, shown in the browser (or saved: download)
 *   DELETE /attachments/{id}
 *   DELETE /patients/{id}/studies/{uid}                  every image of a DICOM study
 *   GET|POST|DELETE /patients/{id}/photo
 */
class AttachmentController extends Controller
{
    public function index(Request $request, AttachmentService $attachments, string $id): JsonResponse
    {
        $record = $request->query('record_id');

        return response()->json([
            'data' => $attachments->list($id, is_string($record) && $record !== '' ? $record : null),
            'photo' => $attachments->photoId($id),
            'photo_source' => $attachments->photoSource($id),
            'kinds' => AttachmentService::KINDS,
            'max_mb' => intdiv(min(AttachmentService::MAX_BYTES, AttachmentService::uploadLimit()), 1024 * 1024),
            'dicom_max_mb' => intdiv(min(AttachmentService::DICOM_MAX_BYTES, AttachmentService::uploadLimit()), 1024 * 1024),
        ]);
    }

    /** DELETE /patients/{id}/studies/{uid} — all the images of a DICOM study. */
    public function destroyStudy(AttachmentService $attachments, string $id, string $uid): JsonResponse
    {
        $count = $attachments->deleteStudy($id, $uid);

        return response()->json(['message' => $count === 1 ? __('File deleted.') : __(':count files deleted.', ['count' => $count])]);
    }

    public function store(Request $request, AttachmentService $attachments, string $id): JsonResponse
    {
        $text = fn (string $key) => is_string($v = $request->input($key)) ? $v : '';
        $data = $attachments->upload($id, $request->file('file'), $text('kind'), $text('title'), $text('document_date'),
            $text('record_id'), $request->user()?->id);

        return response()->json(['message' => __('File «:name» attached.', ['name' => $data['original_name']]), 'data' => $data], 201);
    }

    public function show(Request $request, AttachmentService $attachments, int $id): BinaryFileResponse
    {
        return $this->send($attachments->file($id), $request->boolean('download'), immutable: true);
    }

    public function destroy(AttachmentService $attachments, int $id): JsonResponse
    {
        $attachments->delete($id);

        return response()->json(['message' => __('File deleted.')]);
    }

    /** ?v=… (the photo's attachment ID, as the app links it) names one photo; without it, whichever is current. */
    public function photo(Request $request, AttachmentService $attachments, string $id): BinaryFileResponse
    {
        return $this->send($attachments->photo($id), immutable: $request->query('v') !== null);
    }

    public function setPhoto(Request $request, AttachmentService $attachments, string $id): JsonResponse
    {
        $data = $attachments->setPhoto($id, $request->file('file'), $request->user()?->id);

        return response()->json(['message' => __('Photo saved.'), 'data' => $data]);
    }

    public function removePhoto(AttachmentService $attachments, string $id): JsonResponse
    {
        $attachments->removePhoto($id);

        return response()->json(['message' => __('Photo removed.')]);
    }

    /**
     * Shown in the browser (inline) or saved (attachment) under its original
     * name; the type is the checked one, never sniffed.
     * $immutable: the address always means this file (an attachment's ID never gets
     * other content), so the user's browser may keep it a year instead of loading it
     * on every view — private, so no shared cache (proxy, CDN) ever stores it.
     * Otherwise SecurityHeaders makes it no-store, like all API data.
     */
    private function send(array $file, bool $download = false, bool $immutable = false): BinaryFileResponse
    {
        $response = response()->file($file['path'], [
            'Content-Type' => $file['mime'],
            // The plain-ASCII fallback name may not contain % / \ or quotes.
            'Content-Disposition' => HeaderUtils::makeDisposition($download ? 'attachment' : 'inline', str_replace(['/', '\\'], '_', $file['name']),
                preg_replace('/[^\x20-\x7E]|[%\/\\\\"]/', '_', Str::ascii($file['name'])) ?: 'file'),
        ]);
        if ($immutable) {
            // Set after construction: a file response makes itself public by default.
            $response->setPrivate()->setMaxAge(31536000)->setImmutable();
        }

        return $response;
    }
}
