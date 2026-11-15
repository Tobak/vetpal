<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\PrescriptionRepository;
use App\Repositories\RecordRepository;
use Carbon\CarbonImmutable;

/**
 * Prescriptions: writing one with its medicines in a single transaction,
 * working out how long it is good for, copying a medicine into what the animal
 * takes at home, and gathering what the printed sheet says.
 *
 * The document is what the law describes and not what is handy — a written
 * prescription is required whenever a prescription-only medicine is supplied
 * rather than given by the vet on the spot (Reg. (EU) 2019/6 art. 34 and 105),
 * it must carry thirteen things, and it lasts five days when it names an
 * antimicrobial and three weeks otherwise (art. 105(10)). That last rule is
 * the only arithmetic here, and it is the app's and not the clinic's: the
 * field is readonly in the Registry and this is the one place that writes it.
 *
 * Nothing in here reaches the state's platform (ΚΥΑ 407523/2024): it is for
 * food-producing animals alone and admits no software, so for one of those the
 * prescription is issued on gov.gr and only its code is written down here.
 */
class PrescriptionService
{
    /** How long a prescription naming an antimicrobial is good for (art. 105(10)). */
    public const ANTIMICROBIAL_DAYS = 5;

    /** And any other one. */
    public const OTHER_DAYS = 21;

    /**
     * What a medicine's row may hold, so that nothing else travelling with it
     * from the browser is written — its prescription included, which the
     * transaction decides and no row may move itself to.
     */
    private const ITEM_FIELDS = ['product_id', 'medicine', 'form', 'strength', 'quantity', 'dose', 'frequency',
        'route', 'days', 'antimicrobial', 'withdrawal_period', 'warnings', 'add_to_medications', 'notes'];

    public function __construct(
        private RecordService $records,
        private RecordRepository $repo,
        private PrescriptionRepository $prescriptions,
    ) {}

    /**
     * A prescription with its medicines, saved together: the rows given replace
     * the ones it has (an existing item_id is updated, a row without one is
     * added, a medicine not given any more is deleted). Each goes through
     * RecordService, so it is validated like any record; any problem — the
     * prescription's or a row's — saves nothing.
     *
     * @param  string|null  $id  null: a new prescription
     * @param  mixed  $items  [{item_id?, medicine, dose?, …}]
     * @return array{id: string, data: array}
     *
     * @throws RecordException 422 with every problem found (rows numbered from 1), 404 for an unknown prescription
     */
    public function save(?string $id, array $input, mixed $items): array
    {
        $rows = is_array($items) ? array_values(array_filter($items, 'is_array')) : [];

        return $this->repo->transaction(function () use ($id, $input, $rows) {
            if ($id === null) {
                $id = $this->records->create('prescriptions', $input)['id'];
            } else {
                $this->records->update('prescriptions', $id, $input);
            }
            $existing = $this->repo->pluckWhereIn('prescription_items', 'prescription_id', [$id], 'item_id');
            $kept = [];
            $errors = [];
            foreach ($rows as $i => $row) {
                $data = ['prescription_id' => $id] + array_intersect_key($row, array_flip(self::ITEM_FIELDS));
                $itemId = in_array($row['item_id'] ?? null, $existing, true) ? $row['item_id'] : null;
                try {
                    if ($itemId !== null) {
                        $this->records->update('prescription_items', $itemId, $data);
                        $kept[] = $itemId;
                    } else {
                        $this->records->create('prescription_items', $data);
                    }
                } catch (RecordException $e) {
                    foreach ($e->errors as $error) {
                        $errors[] = __('Medicine :n: :error', ['n' => $i + 1, 'error' => $error]);
                    }
                }
            }
            foreach (array_diff($existing, $kept) as $removed) {
                $this->records->delete('prescription_items', $removed);
            }
            if ($errors) {
                throw new RecordException($errors); // rolls the prescription and every medicine back
            }
            $written = $this->prescriptions->items($id);
            // A sheet naming no medicine is not a prescription. Only this way in
            // refuses it: the generic API and an import write a row at a time,
            // and a header whose medicines are in the next file is not a mistake.
            if (! $written) {
                throw new RecordException([__('A prescription needs at least one medicine.')]);
            }
            $this->medicate($id, $written);

            return ['id' => $id, 'data' => $this->repo->find('prescriptions', $id)];
        });
    }

    /* ------------------------------------------------- how long it is good for */

    /**
     * Work out a prescription's validity again and write it. Called for every
     * save and every delete of a prescription or one of its medicines
     * (App\Listeners\StampValidity, the Registry's 'validity'), so the date is
     * right whether the card, the generic API or an import wrote the row.
     *
     * $before is the stored row as it was, where there is one: a medicine moved
     * from one prescription to another leaves the one it came from with a
     * validity to work out as well.
     */
    public function restamp(string $table, string $id, array $before = []): void
    {
        $ids = $table === 'prescriptions'
            ? [$id]
            : [(string) ($this->repo->value('prescription_items', $id, 'prescription_id') ?? ''),
                (string) ($before['prescription_id'] ?? '')];
        foreach (array_unique(array_filter($ids)) as $prescriptionId) {
            $this->stamp($prescriptionId);
        }
    }

    /**
     * Write one prescription's `valid_until`. Through the repository and not
     * RecordService, exactly as App\Services\LedgerService writes an entry's
     * paid amount: the field is readonly, so normalize() takes it out of every
     * save and the app is the only thing that can set it.
     *
     * A prescription with no medicines on it yet has no validity to state, and
     * is left saying nothing rather than a date made up from no medicine.
     */
    private function stamp(string $prescriptionId): void
    {
        $issued = $this->repo->value('prescriptions', $prescriptionId, 'issued_on');
        if ($issued === null) {
            return; // it went with the record it hung off, or never existed
        }
        $items = $this->prescriptions->items($prescriptionId);
        $until = $items === []
            ? null
            : self::validUntil(self::day((string) $issued), self::antimicrobialAmong($items));
        $this->repo->update('prescriptions', $prescriptionId, ['valid_until' => $until]);
    }

    /** The day a prescription issued on $issuedOn stops being good for anything. */
    public static function validUntil(string $issuedOn, bool $antimicrobial): string
    {
        return CarbonImmutable::parse($issuedOn)
            ->addDays($antimicrobial ? self::ANTIMICROBIAL_DAYS : self::OTHER_DAYS)
            ->format('Y-m-d');
    }

    /** @param  array<int, array<string, mixed>>  $items */
    private static function antimicrobialAmong(array $items): bool
    {
        foreach ($items as $item) {
            if (($item['antimicrobial'] ?? 'no') === 'yes') {
                return true;
            }
        }

        return false;
    }

    /* ------------------------------------------------------------ the warning */

    /**
     * What is worth saying about a prescription that has been saved: how long
     * it is good for, and why that is the answer — the clinic never types the
     * date, so the save is where it reads it. Never a refusal (the Registry's
     * 'warner'), and nothing at all for one with no medicines on it yet, which
     * the card cannot save anyway.
     *
     * @return string[]
     */
    public function rowWarnings(array $row): array
    {
        $until = $row['valid_until'] ?? null;
        if (! $until) {
            return [];
        }
        $said = ['date' => self::day((string) $until)];

        return [$this->prescriptions->hasAntimicrobial((string) $row['prescription_id'])
            ? __('Valid until :date — five days, because it names an antimicrobial.', $said)
            : __('Valid until :date — three weeks.', $said)];
    }

    /* ------------------------------------- what the animal takes at home */

    /**
     * The medicines ticked «add to the medications» written into what the
     * animal takes at home, and the medication each made kept on its own row
     * (`medication_id`) — so saving the prescription again makes no second one,
     * and the link is there to read. A tick on a medicine that already has one
     * does nothing; deleting the medication clears the link, and the next save
     * makes another, the tick still saying yes.
     *
     * Nothing is created for a prescription whose pet has been deleted: a
     * medication belongs to an animal, and there is no longer one to give it to.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function medicate(string $prescriptionId, array $items): void
    {
        $prescription = $this->repo->find('prescriptions', $prescriptionId);
        $patient = $prescription['patient_id'] ?? null;
        if ($patient === null) {
            return;
        }
        foreach ($items as $item) {
            if (($item['add_to_medications'] ?? 'no') !== 'yes' || ($item['medication_id'] ?? null) !== null) {
                continue;
            }
            $made = $this->records->create('medications', self::asMedication($prescription, $item));
            $this->repo->update('prescription_items', (string) $item['item_id'], ['medication_id' => $made['id']]);
        }
    }

    /**
     * One prescribed medicine as a medication: what it is, how much and how
     * often, from the day it was prescribed.
     *
     * The end date is the last day of the course — and is left **empty** for a
     * course of a single day, because a medication must end after it starts
     * (App\Services\MedicationService) and the project's own answer for one
     * that stops the day it starts is to leave it ongoing.
     *
     * @param  array<string, mixed>  $prescription
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private static function asMedication(array $prescription, array $item): array
    {
        $issued = self::day((string) $prescription['issued_on']);
        $days = (int) ($item['days'] ?? 0);

        return [
            'patient_id' => $prescription['patient_id'],
            'record_id' => $prescription['record_id'],
            'drug' => self::drugName($item),
            'dose' => $item['dose'] ?? null,
            'frequency' => $item['frequency'] ?? null,
            'route' => $item['route'] ?? null,
            'start_date' => $issued,
            'end_date' => $days > 1 ? CarbonImmutable::parse($issued)->addDays($days - 1)->format('Y-m-d') : null,
            'notes' => $item['warnings'] ?? null,
        ];
    }

    /** «Αμοξικιλλίνη 250 mg»: the medicine with its strength, cut to the column's length. */
    private static function drugName(array $item): string
    {
        $name = trim((string) $item['medicine'].' '.(string) ($item['strength'] ?? ''));

        return mb_substr($name, 0, 150);
    }

    /* --------------------------------------------------- the printed sheet */

    /**
     * Everything the printed prescription says, in one read: the prescription
     * itself, its medicines, the animal and its owner, the vet who signed it
     * and the practice's own letterhead.
     *
     * The practice is the **clinic's** row and not the signed-in one, so a
     * colleague invited into a clinic prints the clinic's letterhead
     * (App\Models\User::clinicRow(), handed in by the controller as
     * App\Services\NotifyService is handed one).
     *
     * @return array<string, mixed>
     *
     * @throws RecordException 404 for a prescription that is not this clinic's
     */
    public function document(string $id, User $clinic): array
    {
        $prescription = $this->prescriptions->document($id) ?? throw RecordException::notFound();
        $items = $this->prescriptions->items($id);

        return [
            'prescription' => (array) $prescription,
            // The rows as they stand, the route among them as its own code: the
            // browser has the table definitions and says every option in the
            // reader's language, as it does for every other piece of metadata.
            'items' => $items,
            'practice' => [
                'name' => (string) $clinic->name,
                'address' => $clinic->address,
                'town' => $clinic->town,
                'postal_code' => $clinic->postal_code,
                'phone' => $clinic->phone,
                'vat_number' => $clinic->vat_number,
                'email' => (string) $clinic->email,
            ],
        ];
    }

    /** A date column as Y-m-d, whatever shape the driver handed it over in. */
    private static function day(string $value): string
    {
        return substr($value, 0, 10);
    }
}
