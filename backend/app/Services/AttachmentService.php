<?php

namespace App\Services;

use App\Events\Acted;
use App\Exceptions\RecordException;
use App\Repositories\AttachmentRepository;
use App\Support\DicomHeader;
use App\Support\PortalNews;
use App\Support\Registry;
use DateTime;
use GdImage;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Patients' files: lab results, imaging, letters (optionally tied to a
 * visit) and the patient's photo. Files are stored under attachments/ with
 * random names on the disk config/filesystems.php names as 'attachments'
 * (storage/app/private locally, an S3 bucket on the server) — never in a
 * public folder, and only served through the logged-in API, so an S3 bucket
 * stays private too and no file is ever reachable by its address alone.
 */
class AttachmentService
{
    public const MAX_BYTES = 20 * 1024 * 1024;

    /** DICOM images (X-ray, ultrasound, CT) are bigger: up to this per file. */
    public const DICOM_MAX_BYTES = 100 * 1024 * 1024;

    /** How DICOM modalities are named in a study's title. */
    private const MODALITIES = ['DX' => 'X-ray', 'CR' => 'X-ray', 'IO' => 'Dental X-ray', 'PX' => 'Dental X-ray', 'US' => 'Ultrasound',
        'CT' => 'CT', 'MR' => 'MRI', 'RF' => 'Fluoroscopy', 'XA' => 'Fluoroscopy', 'ES' => 'Endoscopy'];

    /** Kinds a file can be uploaded as ('photo' goes through setPhoto). */
    public const KINDS = ['lab' => 'Lab result', 'imaging' => 'Imaging', 'letter' => 'Letter / referral', 'other' => 'Other'];

    /** Accepted types, by the file's content (not its name), and the extension they're stored with. */
    private const TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** Photos are stored at most this wide/tall, as JPEG (which also drops camera metadata such as GPS). */
    private const PHOTO_SIZE = 800;

    public function __construct(private AttachmentRepository $attachments, private StorageService $storage,
        private PortalPushService $push) {}

    /** A patient's files (or one visit's), newest first, without photos. */
    public function list(string $patientId, ?string $recordId = null): array
    {
        $this->patientOrFail($patientId);

        return array_map(fn (object $a) => (array) $a, $this->attachments->forPatient($patientId, $recordId));
    }

    /** Whether the patient has a photo, and its ID (changes when replaced). */
    public function photoId(string $patientId): ?int
    {
        return ($p = $this->attachments->photo($patientId)) ? (int) $p->id : null;
    }

    /**
     * The photo's credit, when it isn't the clinic's own.
     *
     * @return array{source: string, url: ?string}|null
     */
    public function photoSource(string $patientId): ?array
    {
        $p = $this->attachments->photo($patientId);

        return $p && $p->source ? ['source' => $p->source, 'url' => $p->source_url] : null;
    }

    /**
     * Store an uploaded file for a patient.
     *
     * @return array the new attachment (public columns)
     *
     * @throws RecordException 404 unknown patient, 422 with the problems found
     */
    public function upload(string $patientId, mixed $file, string $kind, string $title = '', string $documentDate = '', string $recordId = '', ?int $userId = null): array
    {
        $this->patientOrFail($patientId);
        $file = $this->validFile($file, self::DICOM_MAX_BYTES);
        $name = $this->displayName($file);
        // DICOM by its content (the "DICM" marker): export folders often name files without an extension.
        $dicom = DicomHeader::read($file->getRealPath());
        $mime = $dicom !== null ? 'application/dicom' : (string) $file->getMimeType();
        $errors = [];
        if ($dicom === null && $file->getSize() > self::MAX_BYTES) {
            $errors[] = __(':file: the file is larger than :max MB', ['file' => $name, 'max' => self::MAX_BYTES / 1024 / 1024]);
        } elseif (($dicom['sop_class'] ?? null) === DicomHeader::DIRECTORY_SOP_CLASS) {
            $errors[] = __(':file: this is the disc\'s index (DICOMDIR), not an image: choose the image files', ['file' => $name]);
        } elseif ($dicom === null && ! isset(self::TYPES[$mime])) {
            $errors[] = __(':file: only PDF, JPEG, PNG, WebP or DICOM files can be attached', ['file' => $name]);
        }
        if ($dicom !== null) {
            $kind = 'imaging';
        } elseif (! isset(self::KINDS[$kind])) {
            $errors[] = __(':field: invalid value', ['field' => __('Type')]);
        }
        $title = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $title) ?? '');
        if ($title === '') {
            $title = $dicom !== null ? $this->dicomTitle($dicom, $name) : mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 150);
        } elseif (mb_strlen($title) > 150) {
            $errors[] = __(':field: too long (max :max characters)', ['field' => __('Title'), 'max' => 150]);
        }
        $date = trim($documentDate);
        if ($date === '' && $dicom !== null) {
            $date = self::dicomDate((string) ($dicom['study_date'] ?? '')) ?? ''; // the date the images were taken
        }
        if ($date !== '' && (! ($d = DateTime::createFromFormat('!Y-m-d', $date)) || $d->format('Y-m-d') !== $date)) {
            $errors[] = __(":field: invalid date ':value' (expected YYYY-MM-DD)", ['field' => __('Document date'), 'value' => $date]);
        }
        $recordId = trim($recordId);
        if ($recordId !== '' && ! $this->attachments->visitBelongsTo($recordId, $patientId)) {
            $errors[] = __('«:field» does not belong to the selected «:parent»', [
                'field' => __('Visit'), 'parent' => mb_strtolower(Registry::singular('patients')),
            ]);
        }
        if ($errors) {
            throw new RecordException($errors);
        }

        // A DICOM study comes as one upload per image, often a hundred and more:
        // it is one act in the activity log [342], so only its first image says so.
        $firstOfItsStudy = $dicom === null || ($dicom['study_uid'] ?? '') === ''
            || $this->attachments->study($patientId, mb_substr((string) $dicom['study_uid'], 0, 64)) === [];
        $stored = $this->store($patientId, $kind, $title, $date ?: null, $recordId ?: null, $name, $mime,
            (string) file_get_contents($file->getRealPath()), $dicom !== null ? 'dcm' : self::TYPES[$mime], $userId, dicom: $dicom);
        if ($firstOfItsStudy) {
            Acted::dispatch('file_added', 'patients', $patientId, detail: $title);
        }

        return $stored;
    }

    /** "X-ray · THORAX", from the image's own details (its file name if it has none). */
    private function dicomTitle(array $dicom, string $name): string
    {
        $what = isset(self::MODALITIES[$dicom['modality'] ?? '']) ? __(self::MODALITIES[$dicom['modality']]) : ($dicom['modality'] ?? '');
        $where = $dicom['body_part'] ?? $dicom['study_description'] ?? $dicom['series_description'] ?? '';
        $title = implode(' · ', array_filter([(string) $what, (string) $where], fn (string $s) => $s !== ''));

        return mb_substr($title !== '' ? $title : pathinfo($name, PATHINFO_FILENAME), 0, 150);
    }

    /** A DICOM date (YYYYMMDD) as Y-m-d; null if it isn't a real date. */
    private static function dicomDate(string $value): ?string
    {
        $d = DateTime::createFromFormat('!Ymd', $value);

        return $d && $d->format('Ymd') === $value ? $d->format('Y-m-d') : null;
    }

    /**
     * Delete all the images of a DICOM study of a patient.
     *
     * @return int how many files were deleted
     *
     * @throws RecordException 404 if the patient has no such study
     */
    public function deleteStudy(string $patientId, string $studyUid): int
    {
        $rows = $this->attachments->study($patientId, $studyUid);
        if (! $rows) {
            throw RecordException::notFound();
        }
        foreach ($rows as $row) {
            $this->remove($row);
        }
        Acted::dispatch('study_deleted', 'patients', $patientId, detail: (string) ($rows[0]->title ?? ''));

        return count($rows);
    }

    /**
     * The patient's photo: an image, shrunk to at most 800 px and saved as
     * JPEG; it replaces the previous one.
     *
     * @throws RecordException 404 unknown patient, 422 not an image
     */
    public function setPhoto(string $patientId, mixed $file, ?int $userId = null): array
    {
        $this->patientOrFail($patientId);
        $file = $this->validFile($file);
        $name = $this->displayName($file);
        $mime = (string) $file->getMimeType();
        if (! in_array($mime, self::IMAGE_TYPES, true)) {
            throw new RecordException([__(':file: only JPEG, PNG or WebP images can be a photo', ['file' => $name])]);
        }

        $saved = $this->savePhoto($patientId, $file->getRealPath(), $mime, $name, $userId);
        Acted::dispatch('photo_set', 'patients', $patientId);

        return $saved;
    }

    /**
     * A photo from a file on this server (e.g. downloaded from Wikimedia
     * Commons), with its credit: shrunk and stored like an uploaded one.
     *
     * @throws RecordException 404 unknown patient, 422 not an image
     */
    public function setPhotoFromFile(string $patientId, string $path, string $name, ?string $source = null, ?string $sourceUrl = null): array
    {
        $this->patientOrFail($patientId);
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (! in_array($mime, self::IMAGE_TYPES, true)) {
            throw new RecordException([__(':file: only JPEG, PNG or WebP images can be a photo', ['file' => $name])]);
        }

        return $this->savePhoto($patientId, $path, $mime, $name, null, $source, $sourceUrl);
    }

    /** Store a new photo (shrunk to a JPEG), then drop the previous one. */
    private function savePhoto(string $patientId, string $path, string $mime, string $name, ?int $userId, ?string $source = null, ?string $sourceUrl = null): array
    {
        $jpeg = $this->photoJpeg($path, $mime) ?? throw new RecordException([__(':file: not a readable image', ['file' => $name])]);
        $old = $this->attachments->photo($patientId);
        $photo = $this->store($patientId, 'photo', __('Photo'), null, null, $name, 'image/jpeg', $jpeg, 'jpg', $userId, $source, $sourceUrl);
        if ($old) {
            $this->remove($old);
        }

        return $photo;
    }

    /** @throws RecordException 404 if the patient has no photo */
    public function removePhoto(string $patientId): void
    {
        $this->remove($this->attachments->photo($patientId) ?? throw RecordException::notFound());
        Acted::dispatch('photo_removed', 'patients', $patientId);
    }

    /**
     * Share a patient's files with the animal's owner, or stop sharing them:
     * the tick on the patient's card, which is the only thing that puts a file
     * in the owners' portal (App\Services\PortalService).
     *
     * A list of ids rather than one, because a DICOM study is many rows and one
     * line of the list: the clinic shares the study it sees, in one request.
     *
     * The patient is checked, and so is every id against that patient — a file
     * of another of the clinic's patients is not this owner's business, and an
     * id of another clinic's is not in the tenant at all.
     *
     * A photo is never shared: the animal's picture is shown in the portal as
     * its picture, so a tick on it would promise something it doesn't do.
     *
     * @param  array<int|string>  $ids
     * @return int how many files changed hands
     *
     * @throws RecordException 404 unknown patient or file, 422 nothing to share
     */
    public function share(string $patientId, array $ids, bool $shared, ?int $userId = null): int
    {
        $this->patientOrFail($patientId);
        $wanted = array_values(array_unique(array_map('intval', array_filter($ids, 'is_numeric'))));
        if ($wanted === []) {
            throw new RecordException([__('No file was chosen.')]);
        }
        $rows = $this->attachments->ofPatient($patientId, $wanted);
        if (count($rows) !== count($wanted)) {
            throw RecordException::notFound();
        }
        foreach ($rows as $row) {
            if ($row->kind === 'photo') {
                throw new RecordException([__('The animal\'s photo is shown in the portal by itself; it is not shared as a file.')]);
            }
        }

        $changed = $this->attachments->setShared($wanted, $shared ? now()->format('Y-m-d H:i:s') : null, $shared ? $userId : null);

        // Sharing is the one thing here the owner would want to hear about, so
        // it is the one thing that tells them (App\Services\PortalPushService):
        // once per tick of the box and not once per file, a DICOM study being
        // one document and a hundred and sixty-one rows. Un-sharing says
        // nothing — a document quietly taken back is not news to send anybody.
        if ($shared && $changed > 0) {
            $this->push->aboutPet($patientId, PortalNews::FILE, '', 'attachments:'.$patientId);
        }
        if ($changed > 0) {
            Acted::dispatch($shared ? 'files_shared' : 'files_unshared', 'patients', $patientId, detail: (string) $changed);
        }

        return $changed;
    }

    /** Remove stored files whose rows are already gone (deleted with their patient). */
    public function removeStoredFiles(array $paths): void
    {
        if ($paths) {
            $this->disk()->delete(array_values(array_filter($paths, fn ($p) => str_starts_with((string) $p, 'attachments/'))));
        }
    }

    /** @throws RecordException 404 if unknown */
    public function delete(int $id): void
    {
        $row = $this->attachments->find($id) ?? throw RecordException::notFound();
        $this->remove($row);
        Acted::dispatch('file_deleted', 'patients', (string) ($row->patient_id ?? ''), detail: (string) ($row->title ?? ''));
    }

    /**
     * Where an attachment's file is, to send it: the disk holding it and its
     * path on that disk — not a local file name, since the disk may be S3.
     *
     * @return array{disk: FilesystemAdapter, path: string, mime: string, name: string, size: int}
     *
     * @throws RecordException 404 if unknown or the file is missing
     */
    public function file(int $id): array
    {
        return $this->located($this->attachments->find($id));
    }

    /** @throws RecordException 404 if the patient has no photo */
    public function photo(string $patientId): array
    {
        return $this->located($this->attachments->photo($patientId));
    }

    /**
     * Where a row's file is, when the row has already been found and the
     * finding was the authorization: the owners' portal reads a shared file by
     * its own rules (App\Services\PortalService), and must not then look the
     * row up again through a clinic's tenant, which it is not in.
     *
     * @return array{disk: FilesystemAdapter, path: string, mime: string, name: string, size: int}
     *
     * @throws RecordException 404 if the file is missing from the disk
     */
    public function fileOf(object $row): array
    {
        return $this->located($row);
    }

    /** @return array{disk: FilesystemAdapter, path: string, mime: string, name: string, size: int} */
    private function located(?object $row): array
    {
        if (! $row || ! $this->disk()->exists($row->path)) {
            throw RecordException::notFound();
        }

        return ['disk' => $this->disk(), 'path' => $row->path, 'mime' => $row->mime,
            'name' => $row->original_name, 'size' => (int) ($row->size ?? 0)];
    }

    /** @param  array<string, string|int>|null  $dicom  a DICOM image's details (DicomHeader) */
    private function store(string $patientId, string $kind, string $title, ?string $date, ?string $recordId, string $name, string $mime, string $bytes, string $ext, ?int $userId, ?string $source = null, ?string $sourceUrl = null, ?array $dicom = null): array
    {
        $path = 'attachments/'.Str::uuid()->toString().'.'.$ext;
        // Every file the clinic keeps passes through here, so this is where its space is checked.
        $this->storage->checkRoomFor(strlen($bytes));
        $this->disk()->put($path, $bytes);
        try {
            $id = $this->attachments->insert([
                'patient_id' => $patientId, 'record_id' => $recordId, 'kind' => $kind, 'title' => $title,
                'document_date' => $date, 'original_name' => mb_substr($name, 0, 255), 'mime' => $mime,
                'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'path' => $path, 'uploaded_by' => $userId,
                'source' => $source === null ? null : mb_substr($source, 0, 255), 'source_url' => $sourceUrl === null ? null : mb_substr($sourceUrl, 0, 500),
                ...($dicom === null ? [] : [
                    // Images without a study UID still go together: one "study" per uploaded file.
                    'study_uid' => mb_substr((string) ($dicom['study_uid'] ?? '') ?: 'file-'.Str::uuid()->toString(), 0, 64),
                    'series_uid' => isset($dicom['series_uid']) ? mb_substr((string) $dicom['series_uid'], 0, 64) : null,
                    'instance_number' => isset($dicom['instance_number']) ? max(0, (int) $dicom['instance_number']) : null,
                    'modality' => isset($dicom['modality']) ? mb_substr((string) $dicom['modality'], 0, 16) : null,
                    'body_part' => isset($dicom['body_part']) ? mb_substr((string) $dicom['body_part'], 0, 64) : null,
                ]),
            ]);
        } catch (\Throwable $e) {
            $this->disk()->delete($path); // no file without its row

            throw $e;
        }

        return (array) $this->attachments->findPublic($id);
    }

    private function remove(object $row): void
    {
        $this->attachments->delete((int) $row->id);
        $this->disk()->delete($row->path);
    }

    /**
     * The uploaded file, or RecordException 422: none, failed, or larger than
     * $max (20 MB; DICOM uploads are checked against their own limit) or than
     * the server's own upload limit (php.ini), whichever is smaller.
     */
    private function validFile(mixed $file, int $max = self::MAX_BYTES): UploadedFile
    {
        if (! $file instanceof UploadedFile) {
            throw new RecordException([__('Choose a file to upload.')]);
        }
        $name = $this->displayName($file);
        $max = min($max, self::uploadLimit());
        if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ($file->isValid() && $file->getSize() > $max)) {
            throw new RecordException([__(':file: the file is larger than :max MB', ['file' => $name, 'max' => intdiv($max, 1024 * 1024)])]);
        }
        if (! $file->isValid()) {
            throw new RecordException([__(':file: upload failed', ['file' => $name])]);
        }

        return $file;
    }

    /** The name the user gave the file, without any path or control characters. */
    private function displayName(UploadedFile $file): string
    {
        return mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', basename(str_replace('\\', '/', $file->getClientOriginalName()))) ?: 'file', 0, 255);
    }

    /** A JPEG of at most PHOTO_SIZE px, upright and on white; null if the image can't be read. */
    private function photoJpeg(string $path, string $mime): ?string
    {
        $image = @match ($mime) {
            'image/jpeg' => imagecreatefromjpeg($path),
            'image/png' => imagecreatefrompng($path),
            'image/webp' => imagecreatefromwebp($path),
            default => false,
        };
        if (! $image instanceof GdImage) {
            return null;
        }
        // Phone photos are stored sideways with an orientation tag: turn them upright.
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $angle = [3 => 180, 6 => -90, 8 => 90][(int) (@exif_read_data($path)['Orientation'] ?? 1)] ?? 0;
            if ($angle && ($rotated = imagerotate($image, $angle, 0)) instanceof GdImage) {
                $image = $rotated;
            }
        }
        [$w, $h] = [imagesx($image), imagesy($image)];
        $scale = min(1, self::PHOTO_SIZE / max($w, $h));
        [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
        $out = imagecreatetruecolor($nw, $nh);
        imagefill($out, 0, 0, (int) imagecolorallocate($out, 255, 255, 255)); // transparent PNG/WebP → white
        imagecopyresampled($out, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagejpeg($out, null, 85);

        return (string) ob_get_clean();
    }

    /** The largest upload PHP accepts (upload_max_filesize and post_max_size, e.g. "40M"), in bytes. */
    public static function uploadLimit(): int
    {
        $bytes = function (string $setting): int {
            $v = trim((string) ini_get($setting));
            $n = (int) $v;

            return match (strtoupper(substr($v, -1))) {
                'G' => $n * 1024 ** 3, 'M' => $n * 1024 ** 2, 'K' => $n * 1024, default => $n,
            } ?: PHP_INT_MAX; // 0: no limit
        };

        return min($bytes('upload_max_filesize'), $bytes('post_max_size'));
    }

    private function patientOrFail(string $patientId): void
    {
        if (! $this->attachments->patientExists($patientId)) {
            throw RecordException::notFound();
        }
    }

    /** The disk patients' files are kept on: storage/app/private, or S3 (config/filesystems.php). */
    private function disk(): FilesystemAdapter
    {
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(config('filesystems.attachments'));

        return $disk;
    }
}
