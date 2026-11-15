<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AttachmentService;
use App\Support\SendsFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A patient's files and photo:
 *   GET    /patients/{id}/attachments[?record_id=H001]  list (+ the photo's ID)
 *   POST   /patients/{id}/attachments                   upload one file (multipart: file, kind, title, document_date, record_id)
 *   GET    /attachments/{id}/file[?download=1]          the file, shown in the browser (or saved: download)
 *   DELETE /attachments/{id}
 *   DELETE /patients/{id}/studies/{uid}                  every image of a DICOM study
 *   POST   /patients/{id}/attachments/share             share files with the animal's owner, or stop ({ids, shared})
 *   GET|POST|DELETE /patients/{id}/photo
 */
class AttachmentController extends Controller
{
    // How the bytes leave, shared with the owners' portal (App\Support\SendsFiles).
    use SendsFiles;

    /**
     * ?only=photo asks for everything but the files: the photo, where it came
     * from and the upload limits. The photo block on a patient's card was
     * reading the **whole** list to find one id — 165 rows and 101 kB on a
     * patient with a few X-rays, every time the card opened, for a thumbnail.
     */
    public function index(Request $request, AttachmentService $attachments, string $id): JsonResponse
    {
        $record = $request->query('record_id');
        $files = $request->query('only') !== 'photo';

        return response()->json([
            'data' => $files ? $attachments->list($id, is_string($record) && $record !== '' ? $record : null) : [],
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

    public function show(Request $request, AttachmentService $attachments, int $id): StreamedResponse
    {
        return $this->sendFile($attachments->file($id), $request->boolean('download'), immutable: true);
    }

    public function destroy(AttachmentService $attachments, int $id): JsonResponse
    {
        $attachments->delete($id);

        return response()->json(['message' => __('File deleted.')]);
    }

    /** ?v=… (the photo's attachment ID, as the app links it) names one photo; without it, whichever is current. */
    public function photo(Request $request, AttachmentService $attachments, string $id): StreamedResponse
    {
        return $this->sendFile($attachments->photo($id), immutable: $request->query('v') !== null);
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
     * Share files with the animal's owner (the tick on the patient's card), or
     * stop sharing them: that tick is the only thing that puts a file in the
     * owners' portal. A list of ids, so a DICOM study — many rows, one line of
     * the list — is shared in one request.
     */
    public function share(Request $request, AttachmentService $attachments, string $id): JsonResponse
    {
        $ids = $request->input('ids');
        $shared = $request->boolean('shared');
        $count = $attachments->share($id, is_array($ids) ? $ids : [], $shared, $request->user()?->id);
        $message = $shared
            ? ($count === 1 ? __('The owner can now read this file in the portal.') : __(':count files are now in the portal.', ['count' => $count]))
            : ($count === 1 ? __('The file is no longer in the portal.') : __(':count files are no longer in the portal.', ['count' => $count]));

        return response()->json(['message' => $message, 'shared' => $shared, 'count' => $count]);
    }
}
