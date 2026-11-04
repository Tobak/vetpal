<?php

namespace App\Repositories;

use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/** Rows of the attachments table (the files themselves are handled by AttachmentService). */
class AttachmentRepository
{
    /** Columns sent to the browser: everything but the storage path and checksum. */
    private const PUBLIC_COLUMNS = ['a.id', 'a.patient_id', 'a.record_id', 'a.kind', 'a.title', 'a.document_date',
        'a.original_name', 'a.mime', 'a.size', 'a.source', 'a.source_url', 'a.created_at',
        'a.study_uid', 'a.series_uid', 'a.instance_number', 'a.modality', 'a.body_part',
        // When it was shared with the animal's owner, if it has been: the tick on
        // the patient's card, and the one thing that puts a file in the portal.
        'a.shared_at'];

    /**
     * A patient's files, newest first (by document date, then upload), with
     * the visit date of those tied to a visit; photos are left out. With
     * $recordId only that visit's files.
     *
     * @return array<int, object>
     */
    public function forPatient(string $patientId, ?string $recordId = null): array
    {
        return Tenant::table('attachments as a')
            ->leftJoin('clinical_history as h', fn ($j) => Tenant::on($j, 'h.record_id', 'a.record_id'))
            ->where('a.patient_id', $patientId)->where('a.kind', '!=', 'photo')
            ->when($recordId !== null, fn ($q) => $q->where('a.record_id', $recordId))
            ->orderByRaw('COALESCE(a.document_date, DATE(a.created_at)) DESC')->orderByDesc('a.id')
            ->select([...self::PUBLIC_COLUMNS, 'h.visit_date'])
            ->get()->all();
    }

    /** One attachment, including its storage path; null if unknown. */
    public function find(int $id): ?object
    {
        return Tenant::table('attachments')->where('id', $id)->first();
    }

    /**
     * The images of one DICOM study of a patient (with their storage paths).
     *
     * @return array<int, object>
     */
    public function study(string $patientId, string $studyUid): array
    {
        return Tenant::table('attachments')->where('patient_id', $patientId)->where('study_uid', $studyUid)->orderBy('id')->get()->all();
    }

    /** The public columns of one attachment. */
    public function findPublic(int $id): ?object
    {
        return Tenant::table('attachments as a')->where('a.id', $id)->select(self::PUBLIC_COLUMNS)->first();
    }

    /** A patient's photo row, if any. */
    public function photo(string $patientId): ?object
    {
        return Tenant::table('attachments')->where('patient_id', $patientId)->where('kind', 'photo')->orderByDesc('id')->first();
    }

    /** IDs of patients that have a photo, among the given ones. */
    public function withPhoto(array $patientIds): array
    {
        return Tenant::table('attachments')->whereIn('patient_id', $patientIds)->where('kind', 'photo')
            ->distinct()->pluck('patient_id')->all();
    }

    /**
     * Those of a patient's files among the given ids — the clinic's own, by
     * the tenant. Fewer rows than ids means one of them is not this patient's
     * (App\Services\AttachmentService::share refuses the lot then).
     *
     * @param  array<int>  $ids
     * @return array<int, object>
     */
    public function ofPatient(string $patientId, array $ids): array
    {
        return Tenant::table('attachments')->where('patient_id', $patientId)
            ->whereIn('id', $ids)->orderBy('id')->get(['id', 'kind', 'title', 'original_name'])->all();
    }

    /**
     * Share files with the animal's owner, or stop: the date is when, and who
     * did it, and null is not shared at all. Returns how many rows changed.
     *
     * By id alone, the rows having just been read through the tenant — and
     * still inside it, so a stray id of another clinic's changes nothing.
     *
     * @param  array<int>  $ids
     */
    public function setShared(array $ids, ?string $at, ?int $userId): int
    {
        return Tenant::table('attachments')->whereIn('id', $ids)
            ->update(['shared_at' => $at, 'shared_by' => $at === null ? null : $userId]);
    }

    /** Insert a row; returns its ID. */
    public function insert(array $row): int
    {
        return (int) DB::table('attachments')->insertGetId(Tenant::row('attachments', $row));
    }

    /** Bytes this clinic's files take: every row carries its own size. */
    public function usedBytes(): int
    {
        return (int) Tenant::table('attachments')->sum('size');
    }

    /**
     * Every stored file, oldest first, whatever clinic it belongs to. Moving
     * the files between disks is site-wide maintenance rather than one
     * clinic's work, so this is one of the few queries outside the tenant —
     * and it is only ever reached from the command line.
     *
     * @return array<int, object{id: int, path: string, size: int, sha256: ?string}>
     */
    public function everyFile(): array
    {
        /** @var array<int, object{id: int, path: string, size: int, sha256: ?string}> */
        return DB::table('attachments')->orderBy('id')->select('id', 'path', 'size', 'sha256')->get()->all();
    }

    /**
     * One clinic's stored files, by the clinic's id: what has to be deleted
     * from the disk before its rows go with the account
     * (php artisan vetpal:purge-ended). Outside the tenant for the reason
     * everyFile() is — it is site-wide maintenance, reached from the command
     * line alone — but narrowed to the one clinic it is about.
     *
     * @return array<int, object{id: int, path: string, size: int}>
     */
    public function filesOf(int $clinicId): array
    {
        /** @var array<int, object{id: int, path: string, size: int}> */
        return DB::table('attachments')->where('user_id', $clinicId)
            ->orderBy('id')->select('id', 'path', 'size')->get()->all();
    }

    public function delete(int $id): int
    {
        return Tenant::table('attachments')->where('id', $id)->delete();
    }

    /** Whether a visit (clinical history record) belongs to the patient. */
    public function visitBelongsTo(string $recordId, string $patientId): bool
    {
        return Tenant::table('clinical_history')->where('record_id', $recordId)->where('patient_id', $patientId)->exists();
    }

    /**
     * Every patient with the English names of its species and breed, and
     * whether it has a photo, by ID.
     *
     * @return array<int, object{patient_id: string, species: ?string, breed: ?string, has_photo: int}>
     */
    public function patientsWithBreed(): array
    {
        return Tenant::table('patients as p')
            ->join('species as s', fn ($j) => Tenant::on($j, 's.species_id', 'p.species_id'))
            ->leftJoin('breeds as b', fn ($j) => Tenant::on($j, 'b.breed_id', 'p.breed_id'))
            ->orderBy('p.patient_id')
            ->select('p.patient_id', 's.name_en as species', 'b.name_en as breed')
            ->selectRaw("EXISTS (SELECT 1 FROM attachments a WHERE a.user_id = p.user_id AND a.patient_id = p.patient_id AND a.kind = 'photo') AS has_photo")
            ->get()->all();
    }

    public function patientExists(string $patientId): bool
    {
        return Tenant::table('patients')->where('patient_id', $patientId)->exists();
    }
}
