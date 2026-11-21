<?php

namespace App\Services;

use App\Repositories\HospitalizationRepository;
use App\Repositories\RecordRepository;
use App\Support\Registry;
use Carbon\CarbonImmutable;

/**
 * The rules of a stay, and the ward the dashboard draws.
 *
 * Two of the rules are **refusals** (the Registry calls this class the
 * hospitalizations' 'validator'): an animal is in hospital once, and a stay
 * that has ended has to say when. Both are about a board that would otherwise
 * lie — two cages for one dog, or an animal left standing in the ward because
 * nobody wrote the hour it went home.
 *
 * The third is only **worth a word** (the 'warner', in the shape
 * App\Services\AppointmentService uses for a room booked twice over): the cage
 * already has an animal in it. Two kittens in one cage is a real thing and a
 * clinic that is told so can decide for itself, so it is said after the save
 * and never instead of it.
 *
 * It is also what the **cages' own list** asks who is in each cage (the
 * Registry's 'occupant' on `cages`, `occupants()` below), the one table whose
 * rows are read with a question about another table's.
 *
 * There is no endpoint of its own anywhere in the feature: the three tables
 * are Registry tables, so their CRUD, lists, cards, filters and child sections
 * are the generic ones, the board rides on the dashboard's own request and
 * that column rides on the generic list's.
 */
class HospitalizationService
{
    /** How many of the open stays the dashboard's board draws. */
    public const BOARD = 20;

    public function __construct(private HospitalizationRepository $stays, private RecordRepository $records) {}

    /**
     * The refusals (the table 'validator'). It sees the stored row merged in,
     * so a partial update cannot slip past either rule — a save that only
     * changes the status is still asked for the hour it ended.
     *
     * @return string[]
     */
    public function rowErrors(array $data): array
    {
        $errors = [];
        $status = (string) ($data['status'] ?? '');
        $patient = (string) ($data['patient_id'] ?? '');
        // Empty on a create: the id is generated after the row is validated, so
        // there is nothing yet for the query below to leave out.
        $id = (string) ($data['stay_id'] ?? '');
        $open = $status === HospitalizationRepository::OPEN;

        if ($open && $patient !== '' && ($already = $this->stays->openFor($patient, $id)) !== null) {
            $said = ['since' => self::minute((string) $already->admitted_at)];
            $name = $this->records->value('patients', $patient, 'name');
            // Named as every message about a record is: by the animal, never by
            // the code of the stay the reader cannot see (section 4).
            $errors[] = $name === null
                ? __('This animal is already in hospital, since :since.', $said)
                : __(':patient is already in hospital, since :since.', $said + ['patient' => (string) $name]);
        }
        if (! $open && $status !== '' && ($data['discharged_at'] ?? null) === null) {
            $errors[] = __('«:field» is needed once the animal has left.', [
                'field' => Registry::fieldLabel('hospitalizations', 'discharged_at'),
            ]);
        }
        $expected = (string) ($data['expected_discharge'] ?? '');
        $admitted = (string) ($data['admitted_at'] ?? '');
        if ($expected !== '' && $admitted !== '' && $expected < mb_substr($admitted, 0, 10)) {
            // The very words the Registry's own 'not_before' uses, which this is:
            // a date against a date, where the other half is inside a datetime.
            $errors[] = __('«:field» can\'t be before «:other»', [
                'field' => Registry::fieldLabel('hospitalizations', 'expected_discharge'),
                'other' => mb_strtolower(Registry::fieldLabel('hospitalizations', 'admitted_at')),
            ]);
        }

        return $errors;
    }

    /**
     * What the clinic should know about a stay it has just saved (the
     * 'warner'): the cage is not empty.
     *
     * Only an **open** stay in a named cage takes one — a discharged animal
     * holds no cage, and a stay left cage-less by a deleted cage is in none to
     * share.
     *
     * @return string[]
     */
    public function rowWarnings(array $row): array
    {
        if (($row['status'] ?? null) !== HospitalizationRepository::OPEN || ($row['cage_id'] ?? null) === null) {
            return [];
        }
        $cageId = (string) $row['cage_id'];
        $cage = (string) ($this->records->value('cages', $cageId, 'name') ?? $cageId);

        $out = [];
        foreach ($this->stays->openInCage($cageId, (string) ($row['stay_id'] ?? '')) as $other) {
            $said = ['cage' => $cage, 'since' => self::minute((string) $other->admitted_at)];
            // Whose stay it is: the animal by name, or by the name the stay kept
            // of a pet since deleted. With neither, the cage is said to be taken
            // without saying by whom — never by the code of the other stay.
            $out[] = $other->patient === null
                ? __('Cage «:cage» already has an animal in it, in since :since.', $said)
                : __('Cage «:cage» already has :patient in it, in since :since.', $said + ['patient' => (string) $other->patient]);
        }

        return $out;
    }

    /**
     * What is in each of these cages **now** (the Registry's 'occupant' on
     * `cages`): [cage => the animals in it, longest in first].
     *
     * «Is it free?» is the question a cage list is read with, and before this
     * the list could not answer it — the board on the dashboard could, and the
     * warning when a second animal is put in a cage could, but the list of the
     * cages themselves said only what each one is called. The column is worked
     * out on every read the way a describer's word is and stored nowhere: a
     * cage is not changed by an animal being put in it.
     *
     * **Names, not a sentence**: a cage holding two kittens says both, and a
     * stay whose pet has been deleted without even leaving a name says the
     * empty string, which the browser draws in its own language. Nothing here
     * is translated on this side, so the column follows a change of language
     * like every other thing a list draws (the `described` flag is for exactly
     * the columns that do not).
     *
     * @param  string[]  $ids
     * @return array<string, string[]>
     */
    public function occupants(array $ids): array
    {
        $out = [];
        foreach ($this->stays->openInCages($ids) as $stay) {
            $out[(string) $stay->cage_id][] = (string) ($stay->patient ?? '');
        }

        return $out;
    }

    /**
     * The ward, for the dashboard: how many animals are in, and the longest
     * stay first. The pet, the cage and the vet come by name, as every list
     * reads them, with the name the stay kept where the record itself has gone.
     *
     * How long each has been in is **not** here: the browser works it out from
     * the admission time the way it works an animal's age out from its date of
     * birth (shared/age-text.ts), a day counted in the reader's own clock.
     *
     * @return array{count: int, overdue: int, rows: array<int, array<string, string|null>>}
     */
    public function board(): array
    {
        return [
            'count' => $this->stays->openCount(),
            // Of those, still in after their expected day: counted apart, since
            // the rows are capped at BOARD.
            'overdue' => $this->stays->overdueCount(CarbonImmutable::now()->toDateString()),
            'rows' => array_map(fn (object $s) => [
                'id' => (string) $s->stay_id,
                // By code **and** by name: the board links to the animal's card,
                // and has no code to link to where the pet has been deleted and
                // only the name the stay kept is left (as the dashboard's
                // appointments already do).
                'patient_id' => self::text($s->patient_id),
                'patient' => self::text($s->patient),
                'owner' => self::text($s->owner),
                'cage_id' => self::text($s->cage_id),
                'cage' => self::text($s->cage),
                'vet' => self::text($s->vet),
                'reason' => self::text($s->reason),
                'admitted_at' => self::minute((string) $s->admitted_at),
                'expected_discharge' => self::text($s->expected_discharge),
                'last_checked_at' => $s->last_checked_at === null ? null : self::minute((string) $s->last_checked_at),
            ], $this->stays->current(self::BOARD)),
        ];
    }

    /**
     * How many animals are in the ward **now** — the number on the navbar's
     * own menu item (App\Http\Controllers\Api\NavCountController).
     *
     * Apart from board() above on purpose, exactly as the requests' count is
     * apart from their queue: that one is a page's worth of rows with the pet,
     * the owner, the cage and the vet joined on and capped at BOARD, and this
     * is asked by **every** page the clinic has open on a slow timer. It is
     * one indexed COUNT over (user_id, status), which is what makes asking it
     * that often honest. The dashboard, having board() already, hands its own
     * figure to the badge rather than asking this twice.
     */
    public function inWard(): int
    {
        return $this->stays->openCount();
    }

    /**
     * How many animals **still in hospital** were in on one day [242] — the
     * dashboard's fifth figure, beside the visits written on that day.
     *
     * Only stays still open: one that has ended is no longer the ward's
     * business, whichever day is read. And a stay is a **span**, so «on that
     * day» is not the admissions of the day — an animal in since Monday is in
     * on Thursday. The span is the one the calendar draws: to today, or on to
     * the day it is expected out, so a day still to come counts the animals
     * planned to be in on it (HospitalizationRepository::countInOn).
     */
    public function onDay(string $day): int
    {
        $from = CarbonImmutable::parse($day)->startOfDay();
        $ahead = $from->toDateString() > CarbonImmutable::now()->toDateString();

        return $this->stays->countInOn($from->addDay()->format('Y-m-d H:i:s'), $ahead ? $from->toDateString() : null);
    }

    /** A stored datetime as the app says one: to the minute, never to the second. */
    private static function minute(string $value): string
    {
        return mb_substr($value, 0, 16);
    }

    private static function text(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
