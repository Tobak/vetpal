<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\PortalUser;
use App\Repositories\PortalRepository;
use App\Repositories\ProductOrderRepository;
use App\Support\PortalOwner;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\FilesystemAdapter;

/**
 * What an animal's owner reads in the portal.
 *
 * Everything here is grouped by **clinic**, because that is the shape of the
 * truth: an owner is a client of however many practices, each keeps its own
 * records, and codes and even pets' names repeat between them. So a pet is
 * «Λούνα, at Κτηνιατρείο Αθηνών», and nothing of one practice is ever shown
 * beside another's as though it were the same file.
 *
 * It reads and nothing else. There is no method here that writes into a
 * clinic's records, and the portal has no route that could: correcting a
 * phone number is the clinic's work and would have to be the clinic's
 * decision to accept.
 *
 * An owner asking for an **appointment** is that same decision, and is the
 * one thing out here they may now start: App\Services\AppointmentRequestService
 * writes a *request*, which is their ask and not a record of anything the
 * clinic did — no hour, no calendar, nothing until the clinic answers. The
 * requests are read back here, among a pet's own rows, because what an owner
 * asked for belongs beside what they were given.
 *
 * What is **not** shown is as deliberate as what is:
 *   a cancelled appointment       — they were told it is off
 *   a reminder past this week     — REMINDER_DAYS; the clinic's work list
 *                                   runs years out, an owner's does not
 *   a visit's notes               — where the clinic writes to itself
 *   a prescription's notes        — the same, and the medicines say the rest
 *   a file nobody shared          — the tick is the whole of the sharing
 *   the room an appointment is in  — an owner is told a pet, a day and an hour
 */
class PortalService
{
    /** How much of a list a page carries. An owner's records are a handful, not a report. */
    public const ROWS = 100;

    /** How much the first page shows of what is coming, across every pet. */
    public const AHEAD = 20;

    /**
     * How far ahead a reminder is read here: **a week**, today counted.
     *
     * Not a page size but the question itself. A clinic's own reminders are a
     * work list that runs years out — every booster of every animal — and the
     * owner's half of one is «what do I have to do about my pet this week»:
     * a vaccination due next March is the practice's business until the week
     * it has to be arranged, and a page of forty dates nobody can act on is
     * how a reader stops reading the page that also carries this week's. Both
     * ends are worked out here and handed to the query, so the one rule is in
     * one place for the first page and the pet's page alike, and the wording
     * on both says the week out loud («the next seven days»).
     */
    public const REMINDER_DAYS = 7;

    /**
     * How many shared **files** a page carries. It is counted in files and not
     * in documents on purpose: a DICOM study is one line of the list and many
     * hundreds of images, so a cap of twenty would hand over a third of a study
     * and the row would say «19 images» of a study that has 161. The clinic's
     * own card has no cap at all (App\Repositories\AttachmentRepository::forPatient);
     * this one is a backstop against a page of thousands, not a page size.
     */
    public const FILES = 2000;

    /**
     * How many medicines a prescription is read with. A prescription is a sheet
     * of paper — a handful of medicines — so this is a backstop against one
     * page asking for everything, not a page size: the lines read are capped at
     * this many times the number of prescriptions **that page** found.
     */
    public const MEDICINES = 20;

    public function __construct(
        private PortalRepository $portal,
        private PortalAccountService $accounts,
        private AttachmentService $attachments,
        private AppointmentRequestService $requests,
        private ProductOrderRepository $orders,
    ) {}

    /**
     * The first page: their pets at every practice, what is coming for all of
     * them together, and the practices themselves.
     *
     * @return array<string, mixed>
     */
    public function home(PortalOwner $who): array
    {
        $week = $this->theWeek();
        $inHospital = $this->inHospital($who, null);

        return [
            'clinics' => $who->clinics(),
            'pets' => array_map(fn (object $pet) => $this->pet($pet, $inHospital), $this->portal->pets($who)),
            'appointments' => array_map(fn (object $row) => $this->appointment($row),
                $this->portal->appointments($who, null, ahead: true, limit: self::AHEAD)),
            'reminders' => array_map(fn (object $row) => $this->reminder($row),
                $this->portal->dueReminders($who, null, $week[0], $week[1], limit: self::AHEAD)),
            'files' => array_map(fn (object $row) => $this->file($row),
                $this->portal->sharedFiles($who, null, limit: self::FILES)),
            // What they have asked for and not yet been given: the other half of
            // «what is coming», and the only thing on this page they wrote.
            'requests' => $this->requests->theirs($who),
            // Whether any of their clinics sells anything in the portal: the
            // top's «Order» link is drawn only where there is something to order.
            'shop' => $this->orders->anyOnSale($who),
            'kinds' => AttachmentService::KINDS,
        ];
    }

    /**
     * One pet's page: the animal, what is coming for it, what has happened,
     * and the documents its vet has shared.
     *
     * @return array<string, mixed>
     *
     * @throws RecordException 404 anything that is not one of their pets
     */
    public function petPage(PortalOwner $who, int $clinicId, string $patientId): array
    {
        $pet = $this->portal->pet($who, $clinicId, $patientId) ?? throw RecordException::notFound();
        $at = $who->at($clinicId);
        $week = $this->theWeek();

        return [
            'pet' => $this->pet($pet, $this->inHospital($at, $patientId)),
            'clinic' => $this->clinicOf($who, $clinicId),
            'appointments' => array_map(fn (object $row) => $this->appointment($row),
                $this->portal->appointments($at, $patientId, ahead: true, limit: self::ROWS)),
            'past_appointments' => array_map(fn (object $row) => $this->appointment($row),
                $this->portal->appointments($at, $patientId, ahead: false, limit: self::ROWS)),
            'reminders' => array_map(fn (object $row) => $this->reminder($row),
                $this->portal->dueReminders($at, $patientId, $week[0], $week[1], limit: self::ROWS)),
            // What the animal is taking **at home right now**, which is the one
            // thing on this page the owner is not reading about but doing: the
            // same rule the clinic's own card draws (started by today, and no
            // end or an end still to come).
            'medications' => array_map(fn (object $row) => $this->medication($row),
                $this->portal->currentMedications($at, $patientId, CarbonImmutable::today()->format('Y-m-d'), limit: self::ROWS)),
            'visits' => array_map(fn (object $row) => $this->visit($row),
                $this->portal->visits($at, $patientId, limit: self::ROWS)),
            // The prescriptions their vet wrote for the animal, each with the
            // medicines on it: the one thing in here the owner is not merely
            // shown but entitled to hold.
            'prescriptions' => $this->prescriptions($at, $patientId),
            'files' => array_map(fn (object $row) => $this->file($row),
                $this->portal->sharedFiles($at, $patientId, limit: self::FILES)),
            // What has been asked for this animal and not yet answered.
            'requests' => $this->requests->theirs($at, $patientId),
            // The names of the kinds, in English as every other piece of metadata
            // leaves the server: the browser's dictionaries translate them.
            'kinds' => AttachmentService::KINDS,
        ];
    }

    /**
     * One pet's **clinical history**, as a sheet the owner prints: the animal,
     * the practice's letterhead, and then what was done — the visits, the
     * times it was kept in, every medication it has been on and the
     * prescriptions written for it, newest first.
     *
     * It is the document App\Services\DocumentService::history builds for the
     * clinic, read the portal's way: every part comes from a
     * PortalRepository query narrowed to the (clinic, owner) pair, so an
     * animal that is not theirs is a 404 like any other unknown code, and
     * **nothing the clinic writes to itself is in it** — no visit, medication
     * or prescription notes, no care instructions, no cage. What is here and
     * is not on the portal's own pages is the stays, every medication rather
     * than today's, and the discharge summary: a history is what was done over
     * the years, which is the one question those pages do not answer.
     *
     * The cap is the clinic's sheet's own (`DocumentService::MAX_ROWS`),
     * because it is the same paper: each part is asked for one row past it, so
     * `cut` can name the parts whose oldest rows are not on the sheet, and the
     * page says so on screen and never on the paper.
     *
     * @return array<string, mixed>
     *
     * @throws RecordException 404 anything that is not one of their pets
     */
    public function history(PortalOwner $who, int $clinicId, string $patientId): array
    {
        $pet = $this->portal->pet($who, $clinicId, $patientId) ?? throw RecordException::notFound();
        $at = $who->at($clinicId);
        $cap = DocumentService::MAX_ROWS;
        $cut = [];

        return [
            'pet' => $this->pet($pet),
            'clinic' => $this->clinicOf($who, $clinicId),
            // Whom the sheet is about, in the words of the practice that
            // printed it, and the address it reaches them at — the one the
            // reader signed in with, which is what put them on this page.
            'owner' => ['name' => $who->nameAt($clinicId) ?? '', 'email' => $who->email],
            'practice' => $this->letterhead($who, $clinicId),
            'visits' => $this->cut(array_map(fn (object $row) => $this->visit($row),
                $this->portal->visits($at, $patientId, limit: $cap + 1)), 'visits', $cut),
            'stays' => $this->cut(array_map(fn (object $row) => $this->stay($row),
                $this->portal->stays($at, $patientId, limit: $cap + 1)), 'stays', $cut),
            'medications' => $this->cut(array_map(fn (object $row) => $this->medication($row),
                $this->portal->medications($at, $patientId, limit: $cap + 1)), 'medications', $cut),
            'prescriptions' => $this->cut($this->prescriptions($at, $patientId, limit: $cap + 1),
                'prescriptions', $cut),
            'cut' => $cut,
            'limit' => $cap,
        ];
    }

    /**
     * A file a vet shared, to send it. Found by the portal's own rules and by
     * nothing else: the finding **is** the authorization, so the row goes
     * straight to the disk rather than being looked up again in a clinic's
     * tenant, which the portal is not in.
     *
     * @return array{disk: FilesystemAdapter, path: string, mime: string, name: string, size: int}
     *
     * @throws RecordException 404 not theirs, not shared any more, or missing from the disk
     */
    public function sharedFile(PortalOwner $who, int $id): array
    {
        return $this->attachments->fileOf($this->portal->findSharedFile($who, $id) ?? throw RecordException::notFound());
    }

    /**
     * One of their pets' photo, to show beside its name. Not a shared file:
     * the picture of the animal is the animal's, so the tick has no say in it.
     *
     * @return array{disk: FilesystemAdapter, path: string, mime: string, name: string, size: int}
     *
     * @throws RecordException 404 not their pet, or it has no photo
     */
    public function petPhoto(PortalOwner $who, int $clinicId, string $patientId): array
    {
        return $this->attachments->fileOf(
            $this->portal->petPhoto($who, $clinicId, $patientId) ?? throw RecordException::notFound());
    }

    /** Who the signed-in reader is in the clinics' terms (App\Support\PortalOwner). */
    public function who(PortalUser $user): PortalOwner
    {
        return $this->accounts->who($user);
    }

    /**
     * The stays still going, by animal: the newest one of each, keyed as a pet
     * is (clinic and code together — every practice numbers from P001).
     *
     * @return array<string, array<string, mixed>>
     */
    private function inHospital(PortalOwner $who, ?string $patientId): array
    {
        $out = [];
        foreach ($this->portal->currentStays($who, $patientId, limit: self::ROWS) as $row) {
            $out[$row->user_id.':'.$row->patient_id] ??= [
                'id' => (string) $row->stay_id,
                'admitted_at' => (string) $row->admitted_at,
                'reason' => $row->reason === null ? null : (string) $row->reason,
                'expected_discharge' => $row->expected_discharge === null ? null : (string) $row->expected_discharge,
                'vet' => $row->vet === null ? null : (string) $row->vet,
            ];
        }

        return $out;
    }

    /**
     * One pet, as the portal names it. `in_hospital` is its stay still going
     * [367] — when it came in, why, when it is expected home and who is looking
     * after it — or null; the history sheet, which reads every stay, passes none.
     *
     * @param  array<string, array<string, mixed>>  $inHospital  inHospital()'s answer
     * @return array<string, mixed>
     */
    private function pet(object $row, array $inHospital = []): array
    {
        return [
            'in_hospital' => $inHospital[$row->user_id.':'.$row->patient_id] ?? null,
            'clinic_id' => (int) $row->user_id,
            'id' => (string) $row->patient_id,
            'name' => (string) $row->name,
            'species' => (string) ($row->species ?? ''),
            'breed' => (string) ($row->breed ?? ''),
            'breed_note' => isset($row->breed_note) ? (string) $row->breed_note : null,
            'sex' => $row->sex === null ? null : (string) $row->sex,
            'date_of_birth' => $row->date_of_birth === null ? null : (string) $row->date_of_birth,
            'microchip' => $row->microchip === null ? null : (string) $row->microchip,
            'color' => $row->color === null ? null : (string) $row->color,
            'sterilized' => $row->sterilized === null ? null : (string) $row->sterilized,
            'rabies_vaccinated_on' => $row->rabies_vaccinated_on === null ? null : (string) $row->rabies_vaccinated_on,
            'passport_number' => $row->passport_number === null ? null : (string) $row->passport_number,
            // A pet that has died is still read — its records are its owner's — and
            // the date is what says so rather than the list quietly leaving it out.
            'died_on' => $row->died_on === null ? null : (string) $row->died_on,
            'photo_id' => $row->photo_id === null ? null : (int) $row->photo_id,
        ];
    }

    /** @return array<string, mixed> */
    private function appointment(object $row): array
    {
        return [
            'clinic_id' => (int) $row->user_id,
            'id' => (string) $row->appointment_id,
            'patient_id' => (string) $row->patient_id,
            'patient' => (string) $row->patient,
            'start_time' => (string) $row->start_time,
            'end_time' => $row->end_time === null ? null : (string) $row->end_time,
            'status' => (string) $row->status,
            'reason' => $row->reason === null ? null : (string) $row->reason,
            'vet' => $row->vet === null ? null : (string) $row->vet,
        ];
    }

    /**
     * The days a reminder is read for: today and the six after it, which is
     * how every «N days» in this app is counted (App\Services\NotifyService's
     * own `until`). Worked out once per page, so the first page and a pet's
     * page cannot answer the question differently.
     *
     * @return array{string, string}
     */
    private function theWeek(): array
    {
        $today = CarbonImmutable::today();

        return [$today->format('Y-m-d'), $today->addDays(self::REMINDER_DAYS - 1)->format('Y-m-d')];
    }

    /** @return array<string, mixed> */
    private function reminder(object $row): array
    {
        return [
            'clinic_id' => (int) $row->user_id,
            'id' => (int) $row->id,
            'patient_id' => (string) $row->patient_id,
            'patient' => (string) $row->patient,
            'due_date' => (string) $row->due_date,
            'title' => (string) $row->title,
        ];
    }

    /**
     * One part of the history sheet, cut to the cap and named in $cut when
     * there was more of it than the sheet prints. The rows are already the
     * payload's own arrays, so this counts what the reader will see.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, string>  $cut
     * @return array<int, array<string, mixed>>
     */
    private function cut(array $rows, string $part, array &$cut): array
    {
        if (count($rows) <= DocumentService::MAX_ROWS) {
            return $rows;
        }
        $cut[] = $part;

        return array_slice($rows, 0, DocumentService::MAX_ROWS);
    }

    /**
     * One stay, as the history sheet says it: when it came in, when it went
     * home, why, how it ended and who looked after it — with the **discharge
     * summary**, which the Registry describes as what the owner is told at the
     * door. Neither the cage nor the ward's standing orders are here
     * (PortalRepository::stays says why).
     *
     * @return array<string, mixed>
     */
    private function stay(object $row): array
    {
        return [
            'clinic_id' => (int) $row->user_id,
            'id' => (string) $row->stay_id,
            'patient_id' => (string) $row->patient_id,
            'admitted_at' => (string) $row->admitted_at,
            'discharged_at' => $row->discharged_at === null ? null : (string) $row->discharged_at,
            'status' => (string) $row->status,
            'reason' => $row->reason === null ? null : (string) $row->reason,
            'discharge_notes' => $row->discharge_notes === null ? null : (string) $row->discharge_notes,
            'vet' => $row->vet === null ? null : (string) $row->vet,
        ];
    }

    /**
     * The practice a sheet is headed with: its five letterhead columns as
     * App\Models\User::letterhead names them, so the browser draws the
     * portal's sheet with exactly the rules it draws the clinic's by. A
     * practice that has filled none of them in prints its name alone — a sheet
     * says what the clinic has and never invents it.
     *
     * @return array<string, string|null>
     */
    private function letterhead(PortalOwner $who, int $clinicId): array
    {
        $row = $this->portal->letterhead($who, $clinicId);

        return [
            'name' => (string) ($row->name ?? ''),
            'address' => isset($row->address) ? (string) $row->address : null,
            'town' => isset($row->town) ? (string) $row->town : null,
            'postal_code' => isset($row->postal_code) ? (string) $row->postal_code : null,
            'phone' => isset($row->phone) ? (string) $row->phone : null,
            'vat_number' => isset($row->vat_number) ? (string) $row->vat_number : null,
            'email' => (string) ($row->email ?? ''),
        ];
    }

    /** @return array<string, mixed> */
    private function visit(object $row): array
    {
        return [
            'clinic_id' => (int) $row->user_id,
            'id' => (string) $row->record_id,
            'patient_id' => (string) $row->patient_id,
            'patient' => (string) $row->patient,
            'visit_date' => (string) $row->visit_date,
            'weight_kg' => $row->weight_kg === null ? null : (string) $row->weight_kg,
            'complaint' => $row->complaint === null ? null : (string) $row->complaint,
            'diagnosis' => $row->diagnosis === null ? null : (string) $row->diagnosis,
            'treatment' => $row->treatment === null ? null : (string) $row->treatment,
        ];
    }

    /**
     * One medication of theirs, as the portal says it: what it is, how much,
     * how often, how, and until when. Not what the clinic wrote to itself
     * about it, and not the visit it came off — the reader is being told
     * what to give, not read the file.
     *
     * @return array<string, mixed>
     */
    private function medication(object $row): array
    {
        return [
            'clinic_id' => (int) $row->user_id,
            'id' => (string) $row->medication_id,
            'patient_id' => (string) $row->patient_id,
            'drug' => (string) $row->drug,
            'dose' => $row->dose === null ? null : (string) $row->dose,
            'frequency' => $row->frequency === null ? null : (string) $row->frequency,
            'route' => $row->route === null ? null : (string) $row->route,
            'start_date' => (string) $row->start_date,
            'end_date' => $row->end_date === null ? null : (string) $row->end_date,
        ];
    }

    /**
     * One pet's prescriptions, each carrying its own medicines. Two reads and
     * not one per prescription: the lines are asked for by the (clinic,
     * prescription) keys of the rows just read — documents whose owner has
     * already been proved — and handed back under the prescription they belong
     * to, so the page needs no matching of its own.
     *
     * A prescription with no medicines on it (one a clinic began through the
     * generic API and left) is left out: there is nothing of it to read.
     *
     * @return array<int, array<string, mixed>>
     */
    private function prescriptions(PortalOwner $at, string $patientId, ?int $limit = null): array
    {
        $rows = $this->portal->prescriptions($at, $patientId, limit: $limit ?? self::ROWS);
        $keys = array_map(fn (object $row) => ['user_id' => (int) $row->user_id,
            'prescription_id' => (string) $row->prescription_id], $rows);
        $byPrescription = [];
        // The backstop follows the documents actually read (none: one page's
        // worth of nothing), so the sheet — which reads more prescriptions than
        // a page does — cannot lose a medicine off the last of them.
        foreach ($this->portal->prescriptionItems($keys, limit: max(count($keys), 1) * self::MEDICINES) as $item) {
            $byPrescription[$item->user_id.':'.$item->prescription_id][] = $this->medicine($item);
        }

        $out = [];
        foreach ($rows as $row) {
            $medicines = $byPrescription[$row->user_id.':'.$row->prescription_id] ?? [];
            if ($medicines === []) {
                continue;
            }
            $out[] = [
                'clinic_id' => (int) $row->user_id,
                'id' => (string) $row->prescription_id,
                'patient_id' => (string) $row->patient_id,
                'patient' => (string) $row->patient,
                'issued_on' => (string) $row->issued_on,
                'valid_until' => $row->valid_until === null ? null : (string) $row->valid_until,
                'cascade_use' => (string) $row->cascade_use,
                'vet' => $row->vet === null ? null : (string) $row->vet,
                'medicines' => $medicines,
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function medicine(object $row): array
    {
        return [
            'id' => (string) $row->item_id,
            'medicine' => (string) $row->medicine,
            'form' => $row->form === null ? null : (string) $row->form,
            'strength' => $row->strength === null ? null : (string) $row->strength,
            'quantity' => $row->quantity === null ? null : (string) $row->quantity,
            'dose' => $row->dose === null ? null : (string) $row->dose,
            'frequency' => $row->frequency === null ? null : (string) $row->frequency,
            'route' => $row->route === null ? null : (string) $row->route,
            'days' => $row->days === null ? null : (int) $row->days,
            'warnings' => $row->warnings === null ? null : (string) $row->warnings,
            'withdrawal_period' => $row->withdrawal_period === null ? null : (string) $row->withdrawal_period,
        ];
    }

    /** @return array<string, mixed> */
    private function file(object $row): array
    {
        return [
            'clinic_id' => (int) $row->user_id,
            'id' => (int) $row->id,
            'patient_id' => (string) $row->patient_id,
            'patient' => (string) $row->patient,
            'kind' => (string) $row->kind,
            'title' => (string) $row->title,
            'document_date' => $row->document_date === null ? null : (string) $row->document_date,
            'original_name' => (string) $row->original_name,
            'mime' => (string) $row->mime,
            'size' => (int) $row->size,
            'shared_at' => (string) $row->shared_at,
            // What makes a DICOM study one line of the list and one viewer-load,
            // as it is on the clinic's own card.
            'study_uid' => $row->study_uid === null ? null : (string) $row->study_uid,
            'series_uid' => $row->series_uid === null ? null : (string) $row->series_uid,
            'instance_number' => $row->instance_number === null ? null : (int) $row->instance_number,
            'modality' => $row->modality === null ? null : (string) $row->modality,
            'body_part' => $row->body_part === null ? null : (string) $row->body_part,
        ];
    }

    /**
     * The practice a page is about, by its id.
     *
     * @return array{id: int, name: string, email: string}
     */
    private function clinicOf(PortalOwner $who, int $clinicId): array
    {
        foreach ($who->clinics() as $clinic) {
            if ($clinic['id'] === $clinicId) {
                return $clinic;
            }
        }

        throw RecordException::notFound();
    }
}
