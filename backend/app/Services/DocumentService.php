<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\DocumentRepository;
use App\Repositories\RecordRepository;

/**
 * The three sheets the clinic prints and hands over, beside the prescription:
 * the **statements an owner signs** — the GDPR information and consent, and
 * the consents to treatment, to anaesthesia and to euthanasia — an animal's
 * **clinical history**, and the **report of one hospitalization**, which is
 * what goes home with an owner at the door and with a referral.
 *
 * Both are documents and not forms, which is the rule those sheets follow
 * (§4 in `skills/ui.md`): a card is what the clinic types into, a sheet is
 * laid out for the reader and for paper, says only what the clinic has, and
 * never invents any of it. So this service **reads and writes nothing**. A
 * signed statement is paper the practice files, exactly as a signed
 * prescription is, and VetPal keeps no record of it: what the law asks a
 * controller to be able to show is the statement itself, with the owner's
 * hand on it.
 *
 * The wording of the statements is the **browser's**, not the server's: every
 * sentence of them is drawn by `pages/statements-page.ts` and so is in the
 * three dictionaries like any other string the app says, in the clinic's own
 * language. Nothing of it is here, because none of it is data.
 *
 * What is here is what each sheet is made of, in one read each:
 *  - a statement: the owner, the animals the clinic holds for them, and the
 *    practice's letterhead — the controller the statement is about;
 *  - a history: the animal with its identification and what the national
 *    registry records, its visits, its stays, the prescriptions written for it
 *    and what it takes at home;
 *  - a stay's report: the stay, the animal it was about, and every line of the
 *    monitoring sheet written during it — the figures the sheet's diagrams are
 *    drawn from.
 */
class DocumentService
{
    /**
     * How many rows of each part of a history are printed. A history is read
     * newest first, so what a cut leaves off is the **oldest** — never the
     * last thing that was done — and the page says on screen (never on the
     * paper) that it was cut, since a clinical record that quietly stops is
     * worse than a long one.
     */
    public const MAX_ROWS = 400;

    /**
     * What a statement says about the owner. Their row holds more than that
     * (what address they have confirmed, when a link was last sent them), and
     * none of it belongs on a sheet they sign.
     */
    private const OWNER_FIELDS = ['owner_id', 'name', 'address', 'municipality', 'postal_code',
        'phone', 'landline', 'email', 'vat_number'];

    public function __construct(
        private DocumentRepository $documents,
        private RecordRepository $records,
    ) {}

    /**
     * Everything the statements an owner signs are headed with: the owner, the
     * animals the clinic holds for them — a consent to treatment names them,
     * and the GDPR statement is about their records too — and the practice as
     * the controller the statement is about.
     *
     * One payload for all four sheets, because the four say the same things
     * about the same two parties and differ only in their words: the browser
     * draws whichever one the clinic asked for.
     *
     * @return array<string, mixed>
     *
     * @throws RecordException 404 for an owner who is not this clinic's
     */
    public function consent(string $ownerId, User $clinic): array
    {
        $owner = $this->records->find('owners', $ownerId) ?? throw RecordException::notFound();

        $theirs = [];
        // Named one by one and in the sheet's own order, so the payload holds
        // exactly these keys whatever the stored row has gained since.
        foreach (self::OWNER_FIELDS as $field) {
            $theirs[$field] = $owner[$field] ?? null;
        }

        return [
            'owner' => $theirs,
            'patients' => $this->documents->petsOf($ownerId),
            'practice' => $clinic->letterhead(),
        ];
    }

    /**
     * An animal's clinical history in one read: the animal and whose it is,
     * then what was done to it — the visits, the times it was kept in, the
     * prescriptions with the medicines on them, and what it takes at home.
     *
     * Each part is asked for one row past the cap, so that `cut` can name the
     * parts whose oldest rows are not on the paper without a second count.
     *
     * @return array<string, mixed>
     *
     * @throws RecordException 404 for an animal that is not this clinic's
     */
    public function history(string $patientId, User $clinic): array
    {
        $patient = $this->documents->patient($patientId) ?? throw RecordException::notFound();
        $cut = [];
        $visits = $this->cut($this->documents->visits($patientId, self::MAX_ROWS + 1), 'visits', $cut);
        $stays = $this->cut($this->documents->stays($patientId, self::MAX_ROWS + 1), 'stays', $cut);
        $medications = $this->cut($this->documents->medications($patientId, self::MAX_ROWS + 1), 'medications', $cut);
        $prescriptions = $this->cut($this->documents->prescriptions($patientId, self::MAX_ROWS + 1), 'prescriptions', $cut);

        return [
            'patient' => (array) $patient,
            'visits' => $visits,
            'stays' => $stays,
            'medications' => $medications,
            'prescriptions' => $this->withMedicines($prescriptions),
            // The parts the cap has shortened, and the cap itself, so the page
            // can say what it is not printing without knowing the figure.
            'cut' => $cut,
            'limit' => self::MAX_ROWS,
            'practice' => $clinic->letterhead(),
        ];
    }

    /**
     * One hospitalization as the report printed of it: the stay itself, the
     * animal it was about, and the whole of its monitoring sheet — which is
     * what the diagrams on that sheet are drawn from (shared/vitals-chart.ts).
     *
     * The animal is read **only** where the stay still points at one: a stay
     * whose pet has since been deleted keeps the name it had (the Registry's
     * 'keeps_name', [186]) and the report heads itself with that, because what
     * the clinic did to an animal outlives the animal's own row.
     *
     * The checks come back **oldest first**, where everything else here is
     * newest first: a sheet on paper is read down its own hours, and a diagram
     * reads left to right. The cut is still taken off the newest end of the
     * read (App\Repositories\DocumentRepository::checks), so what a long stay
     * loses is its oldest checks and never this morning's.
     *
     * There is **no money on it**. The charges, the materials used and the bill
     * are the stay's **visit's** — one episode, one bill — and are read and
     * printed there; a report of the ward that totted up its own figures would
     * be a second place a clinic could read what a stay cost.
     *
     * @return array<string, mixed>
     *
     * @throws RecordException 404 for a stay that is not this clinic's
     */
    public function stay(string $stayId, User $clinic): array
    {
        $stay = $this->documents->stay($stayId) ?? throw RecordException::notFound();
        $patient = $stay->patient_id === null ? null : $this->documents->patient((string) $stay->patient_id);

        $cut = [];
        $checks = $this->cut($this->documents->checks($stayId, self::MAX_ROWS + 1), 'checks', $cut);

        return [
            'stay' => (array) $stay,
            'patient' => $patient === null ? null : (array) $patient,
            'checks' => array_values(array_reverse($checks)),
            'cut' => $cut,
            'limit' => self::MAX_ROWS,
            'practice' => $clinic->letterhead(),
        ];
    }

    /**
     * One part of a history, cut to the cap — and named in $cut when there was
     * more of it than the sheet prints.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, string>  $cut
     * @return array<int, array<string, mixed>>
     */
    private function cut(array $rows, string $part, array &$cut): array
    {
        if (count($rows) <= self::MAX_ROWS) {
            return $rows;
        }
        $cut[] = $part;

        return array_slice($rows, 0, self::MAX_ROWS);
    }

    /**
     * The prescriptions with their medicines under them: one read for all of
     * them rather than one per prescription, and a prescription whose medicines
     * were all deleted keeps an empty list rather than disappearing from the
     * history — it was written, which is the thing the history records.
     *
     * @param  array<int, array<string, mixed>>  $prescriptions
     * @return array<int, array<string, mixed>>
     */
    private function withMedicines(array $prescriptions): array
    {
        $ids = array_map(fn (array $row) => (string) $row['prescription_id'], $prescriptions);
        $byPrescription = [];
        foreach ($this->documents->prescribedMedicines($ids) as $item) {
            $byPrescription[(string) $item['prescription_id']][] = $item;
        }

        return array_map(fn (array $row) => $row + ['medicines' => $byPrescription[(string) $row['prescription_id']] ?? []],
            $prescriptions);
    }
}
