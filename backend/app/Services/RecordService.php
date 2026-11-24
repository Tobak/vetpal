<?php

namespace App\Services;

use App\Events\RecordDeleted;
use App\Events\RecordSaved;
use App\Exceptions\RecordException;
use App\Http\Middleware\SetLocale;
use App\Repositories\RecordRepository;
use App\Support\DbErrors;
use App\Support\Greeklish;
use App\Support\Registry;
use App\Support\Tenant;
use App\Support\VatNumber;
use DateTime;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Lang;

/**
 * Generic record logic for the tables in App\Support\Registry: listing
 * (search, filters, sort, paging), names of linked records, dropdown
 * options, validation, and create / update / delete. Data access is
 * delegated to RecordRepository.
 */
class RecordService
{
    public const PAGE_SIZE = 25;

    /** How each UI language sorts text (Greek, Spanish ñ after n…). */
    private const COLLATIONS = ['en' => 'en_US', 'el' => 'el_GR', 'es' => 'es_ES', 'it' => 'it_IT'];

    /** @var array<string, array<string, string>> dropdown labels per user and table ("1:owners"), cached for the request */
    private array $labelCache = [];

    /** @var array<string, string> the default record per user and table ("1:rooms"), cached for the request */
    private array $firstCache = [];

    public function __construct(private RecordRepository $records) {}

    /* ----------------------------------------------------------- listing */

    /**
     * Read list options from request parameters. Sort column and direction
     * are validated against the Registry; only string values are accepted.
     */
    public function listOptions(string $table, array $params): array
    {
        $m = Registry::get($table);
        $filters = [];
        foreach ($m['fields'] as $c => $f) {
            $value = $params[$c] ?? null;
            if (! is_string($value) || $value === '') {
                continue;
            }
            // A linked record by its ID, or one of an enum's own codes — so a list
            // can be asked for one owner's entries, or only the ones still owed.
            // Anything else is not a filter: a free-text column is what ?q= is for.
            if ($f['type'] === 'fk') {
                $filters[$c] = $value;

                continue;
            }
            if ($f['type'] !== 'enum') {
                continue;
            }
            // **Or several of its codes**, comma-separated [244]: a list asked
            // for everything but one choice, which is the lower half of a queue
            // (Registry 'queue' — what is no longer waiting). Every code has to
            // be one of the field's own or there is no filter at all: a single
            // unknown name would otherwise quietly widen the list to all of it.
            $codes = explode(',', $value);
            if (array_filter($codes, fn (string $code) => ! isset($f['options'][$code])) === []) {
                $filters[$c] = count($codes) === 1 ? $codes[0] : $codes;
            }
        }
        $sort = is_string($params['sort'] ?? null) ? $params['sort'] : '';
        $asked = isset($m['fields'][$sort]);
        // Asked for nothing, the list falls back to the table's own order — by name,
        // or newest first — because it no longer draws the code column that used to
        // explain why the rows were in the order they were. A column that was asked
        // for is read ascending unless the request says otherwise, as it always was.
        [$column, $dir] = $m['order'] ?? [$m['pk'], 'asc'];

        return [
            'q' => mb_substr(trim(is_string($params['q'] ?? null) ? $params['q'] : ''), 0, 100),
            'filters' => $filters,
            'period' => self::period($table, $params),
            'overdue' => self::overdue($table, $params),
            'sort' => $asked ? $sort : $column,
            'dir' => match (true) {
                ($params['dir'] ?? '') === 'desc' => 'desc',
                ($params['dir'] ?? '') === 'asc', $asked => 'asc',
                default => $dir,
            },
        ];
    }

    /**
     * The days a list is narrowed to, from `?from=` and `?to=` (either alone is
     * a half-open period, and both missing is no period at all). Only for a
     * table read by a date (Registry::periodColumn), and only a real
     * `Y-m-d` — anything else is no period rather than an error, as a filter
     * naming no record is.
     *
     * `until` is the column a row of this table **stops** at where its rows
     * last rather than happen (Registry::periodEnd — a stay's discharge): the
     * period is then read as an overlap [284] and not as «which day did it
     * start on». Null for every other table, and the repository is what works
     * one end or two into SQL.
     *
     * @param  array<string, mixed>  $params
     * @return array{column: string, from: ?string, to: ?string, until: ?string}|null
     */
    private static function period(string $table, array $params): ?array
    {
        $column = Registry::periodColumn($table);
        if ($column === null) {
            return null;
        }
        $day = function (mixed $v): ?string {
            if (! is_string($v) || $v === '') {
                return null;
            }
            $d = DateTime::createFromFormat('!Y-m-d', $v);

            return $d && $d->format('Y-m-d') === $v ? $v : null;
        };
        [$from, $to] = [$day($params['from'] ?? null), $day($params['to'] ?? null)];

        return $from === null && $to === null
            ? null
            : ['column' => $column, 'from' => $from, 'to' => $to, 'until' => Registry::periodEnd($table)];
    }

    /**
     * `?overdue=1` or `?overdue=0`: the rows whose due day (the queue's
     * 'overdue' column — a stay's «Expected out») is before today, or the rest,
     * an empty day being never overdue. Only for a table whose queue names
     * one, and only those two answers; anything else is no narrowing at all.
     *
     * @param  array<string, mixed>  $params
     * @return array{column: string, before: string, past: bool}|null
     */
    private static function overdue(string $table, array $params): ?array
    {
        $column = Registry::get($table)['queue']['overdue']['column'] ?? null;
        $asked = $params['overdue'] ?? null;

        return $column !== null && in_array($asked, ['0', '1'], true)
            ? ['column' => $column, 'before' => now()->toDateString(), 'past' => $asked === '1']
            : null;
    }

    /** One page of a list: rows, total, linked-record labels and child counts. */
    public function list(string $table, array $opt, int $offset, int $limit): array
    {
        $page = $this->records->paginate($table, $opt['filters'], $this->searchCriteria($table, $opt['q']),
            $this->sortOrder($table, $opt['sort'], $opt['dir']), $offset, min(100, max(1, $limit)), $opt['period'] ?? null,
            $opt['overdue'] ?? null);

        $rows = $this->describeRows($table, $page['rows']);
        $ids = array_column($rows, Registry::get($table)['pk']);

        return [
            'data' => $rows,
            'total' => $page['total'],
            'labels' => $this->labelsFor($table, $rows),
            'counts' => $this->childCounts($table, $ids),
            'occupants' => $this->occupants($table, $ids),
        ];
    }

    /**
     * What is in each of these records **now** (the Registry's 'occupant'):
     * [id => the names of what is in it] — the animals in a cage. Worked out
     * on every read like a describer's word and stored nowhere, since nothing
     * on the record itself can say it.
     *
     * A table without an 'occupant', which is every table but the cages, asks
     * nothing: no class, no query, an empty answer.
     *
     * @param  string[]  $ids
     * @return array<string, string[]>
     */
    public function occupants(string $table, array $ids): array
    {
        $by = Registry::get($table)['occupant']['by'] ?? null;

        return $by && $ids ? app($by)->occupants($ids) : [];
    }

    /**
     * Sort by what the column shows: a linked column (owner, species…) by the
     * linked record's name, an option column (status, sex) by its label in the
     * current language, sorted the Greek/English way; others by their value.
     */
    private function sortOrder(string $table, string $column, string $dir): array
    {
        $f = Registry::get($table)['fields'][$column];
        $order = ['column' => $column, 'dir' => $dir];
        if ($f['type'] === 'fk') {
            $order['linked'] = $f['ref'];
        } elseif ($f['type'] === 'enum') {
            $labels = [];
            foreach (array_keys($f['options']) as $code) {
                $labels[(string) $code] = Registry::enumLabel($f, (string) $code);
            }
            $collator = class_exists(\Collator::class) ? new \Collator(self::COLLATIONS[app()->getLocale()] ?? 'en_US') : null;
            uasort($labels, fn ($a, $b) => $collator ? $collator->compare($a, $b) : strcmp(self::fold($a), self::fold($b)));
            $order['codes'] = array_map('strval', array_keys($labels));
        }

        return $order;
    }

    /**
     * Search text across the columns the list **draws**: LIKE on text columns
     * (with % and _ taken literally); option columns match their labels in any
     * UI language; linked columns also match the linked record's name (patients
     * by owner). Text that looks like a number ("+30 690 000", "EL 105 599 184")
     * also matches phone and VAT columns by its digits, as those are stored.
     *
     * A field kept off the list ('list' => false) is not searched: a row coming
     * back with nothing in it matching what was typed — the word was in a note,
     * or in an address — reads as a wrong answer, and the reader has no way to
     * see why it is there. What a clinic cannot see it searches on the record's
     * own card, or by the column it does see. The **code** is the one exception:
     * its column is drawn on no list any more (SKILLS §4) but typing P001 is how
     * people look a record up, and nothing about that answer is puzzling.
     *
     * Latin letters also match the Greek they were typed for — «louna» finds
     * Λούνα, «thiliko» Θηλυκό (App\Support\Greeklish): a REGEXP of the Greek
     * shapes those letters can stand for, OR-ed with everything above, on the
     * columns that hold words (a code and a date are Latin and a number, and a
     * Greek pattern could only ever not match them). It adds rows and takes
     * none away, and a query with a Greek letter in it is not translated at
     * all — the LIKE answers that one, accents and all.
     */
    private function searchCriteria(string $table, string $q): ?array
    {
        if ($q === '') {
            return null;
        }
        $criteria = ['pattern' => '%'.addcslashes($q, '\\%_').'%', 'like' => [], 'in' => [], 'linked' => []];
        $digits = preg_match('/^(EL|GR)?[\d\s+\-.()]+$/i', $q) ? preg_replace('/\D/', '', $q) : '';
        $greeklish = Greeklish::pattern($q);
        if ($greeklish !== null) {
            $criteria['regexp'] = ['pattern' => $greeklish, 'columns' => []];
        }
        $pk = Registry::get($table)['pk'];
        foreach (Registry::get($table)['fields'] as $c => $f) {
            if (($f['list'] ?? true) === false) {
                continue;
            }
            if ($f['type'] === 'fk') {
                $criteria['linked'][$c] = $f['ref']; // the linked record's name (a patient's owner)
                $with = ! empty($f['label_with_parent']) ? (Registry::get($f['ref'])['option_with'] ?? null) : null;
                if ($with) {
                    $criteria['linked_parent'][$c] = [$f['ref'], $with]; // its parent's name (a patient's owner)
                }
                // A deleted record is in no table left to join to, and the name the row
                // kept of it is the only place its name still is — so «Λούνα» finds the
                // appointments of a pet that has gone as well as of one that has not.
                if (! empty($f['keeps_name'])) {
                    $criteria['like'][] = Registry::keptName($c);
                    $this->alsoGreeklish($criteria, Registry::keptName($c));
                }
            }
            if (in_array($f['type'], ['phone', 'vat'], true) && $digits !== '') {
                $criteria['digits'][$c] = '%'.$digits.'%';
            }
            if ($f['type'] !== 'enum') {
                $criteria['like'][] = $c;
                if (in_array($f['type'], ['text', 'textarea'], true) && $c !== $pk) {
                    $this->alsoGreeklish($criteria, $c);
                }

                continue;
            }
            $codes = [];
            foreach ($f['options'] as $code => $label) {
                foreach ([$code, ...$this->labelsInAllLocales($label)] as $text) {
                    if (str_contains(self::fold($text), self::fold($q)) || Greeklish::matching($greeklish, $text)) {
                        $codes[] = (string) $code;
                        break;
                    }
                }
            }
            if ($codes) {
                $criteria['in'][$c] = $codes;
            }
        }

        return $criteria;
    }

    /**
     * This column is searched by the Greeklish pattern too, when what was
     * typed had one (`$criteria['regexp']` is only there if it did).
     *
     * @param  array<string, mixed>  $criteria
     */
    private function alsoGreeklish(array &$criteria, string $column): void
    {
        if (isset($criteria['regexp'])) {
            $criteria['regexp']['columns'][] = $column;
        }
    }

    /**
     * Names of linked records shown in the rows: [fkColumn => [id => label]].
     * With 'label_with_parent' the linked record's parent follows its name
     * ("Λούνα — Μαρία Παπαδοπούλου").
     */
    /**
     * The first few records of one table matching what somebody typed, as a
     * search box reads them: the id, and the name a list would show for it —
     * «Λούνα — Μαρία Παπαδοπούλου», «2026-11-02 11:00:00 — Λούνα».
     *
     * Neither of the two things that already name records would do here.
     * list() carries childCounts(), a COUNT … GROUP BY per child table, which
     * over four tables on every keystroke is the one thing that would make
     * this slow; and optionLabels() reads **every** row of the table to label
     * a dropdown, which is right for a dropdown and hopeless for a question
     * asked letter by letter. So this works from the ids it found and no
     * others: one page of rows, their labels, and one hop to whatever the
     * table says names it (`option_names`, else `option_with`) — the pet an
     * appointment is for, the owner a patient belongs to.
     *
     * @return list<array{id: string, label: string}>
     */
    public function search(string $table, string $q, int $limit): array
    {
        $criteria = $this->searchCriteria($table, $q);
        if ($criteria === null) {
            return [];
        }
        $m = Registry::get($table);
        [$column, $dir] = $m['order'] ?? [$m['pk'], 'asc'];
        $page = $this->records->paginate($table, [], $criteria, $this->sortOrder($table, $column, $dir), 0, $limit);
        $ids = array_map('strval', array_column($page['rows'], $m['pk']));
        $shown = $this->shownNames($table, $ids);

        return array_map(fn (string $id) => ['id' => $id, 'label' => $shown[$id] ?? $id], $ids);
    }

    /**
     * What these records of $table are **called**: their label and, after it,
     * whatever the table says names one — the pet an appointment or a visit is
     * for, the owner a pet belongs to, the material a lot is of ('option_names',
     * else 'option_with'). «Λούνα — Μαρία Παπαδοπούλου», «LOT-7 —
     * Αμοξικιλλίνη»: the words a dropdown offers, which is how the clinic picked
     * the record in the first place.
     *
     * It is what the search box answers with, and what a row keeps of a record
     * being deleted (keepNames) — the same words in both, so what a list showed
     * yesterday is what the row says tomorrow.
     *
     * @param  string[]  $ids
     * @return array<string, string>
     */
    private function shownNames(string $table, array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $m = Registry::get($table);
        $labels = $this->labelsOf($table, $ids);
        $names = $m['option_names'] ?? $m['option_with'] ?? null;
        $parents = $names ? $this->records->parentLabels($table, $names, $ids) : [];
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ($labels[$id] ?? $id).(isset($parents[$id]) ? ' — '.$parents[$id] : '');
        }

        return $out;
    }

    public function labelsFor(string $table, array $rows): array
    {
        $out = [];
        foreach (Registry::get($table)['fields'] as $c => $f) {
            if ($f['type'] !== 'fk') {
                continue;
            }
            $ids = array_values(array_unique(array_filter(array_column($rows, $c), fn ($v) => $v !== null)));
            $all = $this->labelsOf($f['ref'], $ids);
            $with = ! empty($f['label_with_parent']) ? (Registry::get($f['ref'])['option_with'] ?? null) : null;
            $parents = $with && $ids ? $this->records->parentLabels($f['ref'], $with, $ids) : [];
            foreach ($ids as $id) {
                $out[$c][$id] = ($all[$id] ?? (string) $id).(isset($parents[$id]) ? ' — '.$parents[$id] : '');
            }
        }

        return $out;
    }

    /**
     * The labels optionLabels gives these records of $table, read for them
     * alone (a page of patients needs 25 owners' names, not every owner's).
     */
    /**
     * What a table's names are cached under for this read: the clinic and the
     * table — and **the language** [294], since a species and a breed are
     * named in it (Registry `display_en`). One request is one language, so
     * the language is the same for the whole of a cache's life; what it keeps
     * out is a second one in the same process (an import, which sets the
     * locale to the clinic's to write its report, and a test reading both).
     */
    private function labelKey(string $table): string
    {
        return Tenant::id().':'.app()->getLocale().':'.$table;
    }

    public function labelsOf(string $table, array $ids): array
    {
        if (isset($this->labelCache[$this->labelKey($table)])) {
            return array_intersect_key($this->labelCache[$this->labelKey($table)], array_flip($ids));
        }
        $said = $this->described($table, $ids);
        $labels = [];
        foreach ($ids ? $this->records->labelRowsFor($table, $ids) : [] as $r) {
            $label = $said[(string) $r->id] ?? (string) $r->label;
            if ($r->namesakes > 1 && ($r->detail ?? '') !== '') {
                $label .= ' ('.$r->detail.')';
            }
            $labels[$r->id] = $label;
        }

        return $labels;
    }

    /** Number of related records per row: [childTable => [id => count]]. */
    public function childCounts(string $table, array $ids): array
    {
        // Only the children the list really links to (the Registry's 'related'):
        // each of the others would be one COUNT … GROUP BY per page for a column
        // nobody is shown.
        $out = [];
        foreach (Registry::relatedChildren($table) as $child => $fk) {
            $out[$child] = $this->records->countsBy($child, $fk, $ids);
        }

        return $out;
    }

    /**
     * A record with the names of its linked records; RecordException 404 if
     * unknown. With $children, how many records hang off it per table as well
     * — see cardCounts().
     */
    public function show(string $table, string $id, bool $children = false): array
    {
        $row = $this->records->find($table, $id) ?? throw RecordException::notFound();
        $row = $this->describeRows($table, [$row])[0];

        $locked = $this->lockedFields($table, $id);

        return ['data' => $row, 'labels' => $this->labelsFor($table, [$row]),
            ...($children ? ['children' => $this->cardCounts($table, $id)] : []),
            ...($locked ? ['locked' => $locked] : [])];
    }

    /**
     * The fields of a saved row that may not change now, and why (the
     * Registry's 'locker' [454]): the card draws them as boxes nothing can be
     * typed into, and normalize() refuses a change to them however it comes.
     *
     * @return array<string, string>
     */
    public function lockedFields(string $table, string $id): array
    {
        $locker = Registry::get($table)['locker'] ?? null;

        return $locker === null ? [] : app($locker)->lockedFields($id);
    }

    /**
     * How many records hang off this one, per table — what the folding
     * headlines of its card say («Ραντεβού (6)») before anything is opened.
     *
     * The card used to learn each number by **loading** that list: a page of
     * rows, their labels and their own counts, for a part of the page nobody
     * had unfolded yet — five such requests on a patient's card, against one
     * COUNT each here. Asked for only where a card is being drawn (`?children=1`):
     * the same route answers the background question «has this owner confirmed
     * their address yet», which wants the row and nothing else.
     *
     * Every child, not only the ones the «Σχετικά» column names — which is
     * what childCounts() above answers, for a whole page of rows at once: a
     * card shows its own list of parts and decides which of them to draw, and
     * a headline with no number is worse than one request too many.
     *
     * @return array<string, int>
     */
    public function cardCounts(string $table, string $id): array
    {
        $out = [];
        foreach (Registry::children($table) as $child => $fk) {
            $out[$child] = $this->records->countsBy($child, $fk, [$id])[$id] ?? 0;
        }

        return $out;
    }

    public function nextId(string $table): string
    {
        return $this->records->nextId($table);
    }

    /* ------------------------------------------- create, update, delete */

    /**
     * Create a record from user input; the ID is always generated.
     *
     * @return array{id: string, data: array}
     *
     * @throws RecordException 422 with the validation or database messages
     */
    public function create(string $table, array $input): array
    {
        $m = Registry::get($table);
        if (($m['insertable'] ?? true) === false) {
            // Written from elsewhere (an owner's portal order): the clinic answers these, it never types one.
            throw new RecordException([__('These are placed by owners from the portal.')], 403);
        }
        $input = array_intersect_key($input, $m['fields']);
        $input[$m['pk']] = 'auto'; // placeholder so validation passes; never chosen by the client
        $data = $this->validated($table, $input);
        unset($data[$m['pk']]);
        try {
            $id = $this->records->insertWithNewId($table, $data);
        } catch (QueryException $e) {
            throw new RecordException([DbErrors::message($e)]);
        }
        RecordSaved::dispatch($table, $id, created: true);

        return ['id' => $id, 'data' => $this->records->find($table, $id)];
    }

    /**
     * Update a record; its ID can't change.
     *
     * @throws RecordException 404 if unknown, 422 for invalid data
     */
    public function update(string $table, string $id, array $input): array
    {
        $m = Registry::get($table);
        $stored = $this->records->find($table, $id) ?? throw RecordException::notFound();
        $input = array_intersect_key($input, $m['fields']);
        $input[$m['pk']] = $id;
        $data = $this->validated($table, $input, $stored);
        try {
            $this->records->update($table, $id, array_diff_key($data, [$m['pk'] => true]));
        } catch (QueryException $e) {
            throw new RecordException([DbErrors::message($e)]);
        }
        // The stored row goes to the listeners that compare against it: stock
        // movements, a charge or payment moved to another record (both entries
        // have to be worked out again), a prescribed medicine moved to another
        // prescription (both validities likewise), a changed time or patient
        // that makes a told owner untold, and the address an owner's portal
        // account hangs off ('confirm': only the row as it was says which
        // address to look for elsewhere — App\Listeners\ForgetPortalAccount).
        $compared = ! empty($m['moves_stock']) || ! empty($m['ledger']) || ! empty($m['notify']['retell'])
            || ! empty($m['validity']) || Registry::confirmField($table) !== null;
        RecordSaved::dispatch($table, $id, $compared ? $stored : [], changed: self::differs($data, $stored, $m['pk']));

        return $this->records->find($table, $id);
    }

    /**
     * What is worth saying about a row that has been saved, without having
     * refused it: a room booked twice over (App\Services\AppointmentService).
     *
     * Asked of the written row and after the write, for two reasons: during
     * validation the ID of a new record is still a placeholder, so "every other
     * appointment but this one" could not be asked; and a warning is not a
     * reason to undo anything. The three answers that carry it are
     * RecordController's store and update and CalendarController's move — an
     * import says nothing, going through normalize() and the repository
     * directly, which is as deliberate as RecordSaved::$bulk: a file of 20 000
     * appointments would answer with 20 000 remarks nobody asked for.
     *
     * @return string[]
     */
    public function warnings(string $table, array $row): array
    {
        $warner = Registry::get($table)['warner'] ?? null;

        return $warner ? app($warner)->rowWarnings($row) : [];
    }

    /**
     * Delete a record — and, through the database's ON DELETE CASCADE, what
     * belongs to it (see deletePreview); the stored files of the patients
     * deleted with it are removed afterwards (RecordDeleted).
     *
     * @throws RecordException 409 when the table's 'deletable' or 'keep_first' rule forbids it, 404 if unknown
     */
    public function delete(string $table, string $id): void
    {
        $m = Registry::get($table);
        $rule = $m['deletable'] ?? null;
        $keep = $m['keep_first'] ?? null;
        $row = [];
        if ($rule || $keep || ! empty($m['moves_stock']) || ! empty($m['ledger']) || ! empty($m['validity'])) {
            $row = $this->records->find($table, $id) ?? throw RecordException::notFound();
            if ($rule && ! self::isDeletable($rule, $row)) {
                throw new RecordException([__($rule['message'])], 409);
            }
            // The record a 'default_first' field falls back to stays: it is the
            // room every appointment saved with an empty box is in, and the one
            // the next empty box will take, so it is the single record of the
            // list a clinic can't be without — the rooms added after it go as
            // usual. The row is read first, so an unknown ID is still a 404.
            if ($keep && $this->isKept($table, $id)) {
                throw new RecordException([__($keep['message'])], 409);
            }
        }
        // What it was called, for the activity log [342] — read now, while it is there.
        $name = $this->records->nameOf($table, $id);
        $affected = $this->cascade($table, $id);
        $this->refuseWhileHeld($affected);
        $files = $this->filesOf($affected);
        $this->keepNames($affected);
        try {
            $deleted = $this->records->delete($table, $id);
        } catch (QueryException $e) {
            throw new RecordException([DbErrors::message($e)], DbErrors::isReferenced($e) ? 409 : 422);
        }
        if (! $deleted) {
            throw RecordException::notFound();
        }
        // The deleted row itself for the listeners that need it: stock to give
        // back, the books to work out again, the prescription a deleted medicine
        // leaves behind (its validity may now be three weeks and not five days),
        // the address a portal account hangs off — a deleted owner takes their
        // way in with them — and a record the owner is told about ('notify'),
        // since once an appointment is gone there is no owner left to find it
        // by (App\Listeners\PushToOwner, and App\Services\NotifyService::before
        // reads it early for the same reason).
        $wanted = ! empty($m['moves_stock']) || ! empty($m['ledger']) || ! empty($m['validity'])
            || ! empty($m['notify']) || Registry::confirmField($table) !== null;
        RecordDeleted::dispatch($table, $id, $files, $wanted ? $row : [], $name);
    }

    /**
     * Whether a save writes anything that was not already stored [342]. The
     * validated values are in the stored row's own formats (a moment with its
     * seconds, a decimal with its places), so a string comparison answers it,
     * empty and null being the same nothing.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $stored
     */
    private static function differs(array $data, array $stored, string $pk): bool
    {
        foreach ($data as $field => $value) {
            if ($field !== $pk && (string) ($value ?? '') !== (string) ($stored[$field] ?? '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * What deleting a record also deletes: how many records of each table
     * (owners → patients → appointments, history, reminders…) and how many
     * of the deleted patients' files.
     *
     * @return array{counts: array<string, int>, files: int}
     */
    public function deletePreview(string $table, string $id): array
    {
        $affected = $this->cascade($table, $id);
        unset($affected[$table][array_search($id, $affected[$table], true)]);

        return [
            'counts' => array_filter(array_map('count', $affected)),
            'files' => count($this->filesOf($affected)),
        ];
    }

    /**
     * Before a delete: every row that links to one of the records about to go
     * and keeps its name (the Registry's 'keeps_name') is given that name, in
     * the words a dropdown would have offered it in (shownNames). What was done
     * and what was charged outlive the pet, the vet, the room or the material
     * they were about, and go on saying what they were about — «Λούνα — Μαρία
     * Παπαδοπούλου» on an appointment whose pet has gone, where the bare nulled
     * link would leave a day's work unreadable.
     *
     * $affected is the whole cascade and not the one record, because a deleted
     * owner takes their pets with them and those pets' appointments must keep
     * the pets' names all the same — nothing fires for a row the database
     * deletes.
     *
     * It is written **before** the delete, which is what makes it safe: a name
     * is only ever read while the link is empty, so a delete refused after this
     * (a 409) leaves a name nothing shows, and the save that fills the link in
     * again clears it (App\Support\Tenant::links).
     *
     * @param  array<string, string[]>  $affected
     */
    private function keepNames(array $affected): void
    {
        foreach ($affected as $parent => $ids) {
            $keepers = [];
            foreach (Registry::children($parent) as $child => $fk) {
                if (isset(Registry::keptNames($child)[$fk])) {
                    $keepers[$child] = $fk;
                }
            }
            if (! $keepers || ! $ids) {
                continue;
            }
            $names = $this->shownNames($parent, $ids);
            foreach ($keepers as $child => $fk) {
                $this->records->keepNames($child, $fk, Registry::keptName($fk), $names);
            }
        }
    }

    /**
     * A 409 where any record the delete reaches is **held** (the Registry's
     * 'held_by'): an animal still in hospital, deleted by itself or with its
     * owner. Asked before anything is written, and naming the record.
     *
     * @param  array<string, list<string>>  $affected
     */
    private function refuseWhileHeld(array $affected): void
    {
        foreach ($affected as $table => $ids) {
            $rule = Registry::get($table)['held_by'] ?? null;
            if ($rule === null) {
                continue;
            }
            $held = $this->records->linkedIds($rule['table'], $rule['fk'], $ids, $rule['where']);
            if ($held) {
                throw new RecordException([__($rule['message'], ['name' => $this->records->nameOf($table, $held[0]) ?? $held[0]])], 409);
            }
        }
    }

    /**
     * The record and everything its deletion cascades to, by table:
     * [table => ids], following every link but the 'set null' ones.
     */
    private function cascade(string $table, string $id): array
    {
        $affected = [$table => [$id]];
        $queue = [[$table, [$id]]];
        while ($queue) {
            [$parent, $ids] = array_shift($queue);
            foreach (Registry::children($parent) as $child => $fk) {
                if ((Registry::get($child)['fields'][$fk]['on_delete'] ?? 'cascade') !== 'cascade') {
                    continue;
                }
                $new = array_values(array_diff(
                    $this->records->pluckWhereIn($child, $fk, $ids, Registry::get($child)['pk']), $affected[$child] ?? []));
                if ($new) {
                    $affected[$child] = array_merge($affected[$child] ?? [], $new);
                    $queue[] = [$child, $new];
                }
            }
        }

        return $affected;
    }

    /** The stored files (paths) of the patients among the affected records. */
    private function filesOf(array $affected): array
    {
        return $this->records->pluckWhereIn('attachments', 'patient_id', $affected['patients'] ?? [], 'path');
    }

    /**
     * A 'deletable' rule: the row has the given status — and, where the rule
     * names a 'future' field, its time (stored as local "Y-m-d H:i:s") is
     * still ahead. The time half is **optional** [249]: an appointment is
     * deletable while it is merely scheduled, whenever it was, since an hour
     * that has gone by does not turn a booking nobody kept into a record of
     * anything. A rule that does want it only has to name the field.
     */
    public static function isDeletable(array $rule, array $row): bool
    {
        return ($row['status'] ?? null) === $rule['status']
            && (! isset($rule['future']) || (string) ($row[$rule['future']] ?? '') > now()->format('Y-m-d H:i:s'));
    }

    /** Normalised data, or RecordException 422 with every problem found. */
    private function validated(string $table, array $input, array $stored = []): array
    {
        [$data, $errors] = $this->normalize($table, $input, $stored);
        if ($errors) {
            throw new RecordException($errors);
        }

        return $data;
    }

    /* ------------------------------------------------- dropdown options */

    /**
     * What a table says about its own rows on read, where no stored value can
     * answer for every reader: [id => the words]. The books' entries name a
     * visit, an appointment or a delivery, and that word has to be the
     * reader's own language rather than the one the row was written in
     * (Registry 'describer'; App\Services\LedgerService::descriptions). $ids
     * null asks for every row of the table, which is what a dropdown reads.
     * Empty for every other table, so nothing else pays anything for it.
     *
     * @param  string[]|null  $ids
     * @return array<string, string>
     */
    private function described(string $table, ?array $ids): array
    {
        $describer = Registry::get($table)['describer'] ?? null;

        return $describer === null ? [] : app($describer)->descriptions($ids);
    }

    /**
     * Those rows with their display column written again by the table's
     * describer. The stored value stands where it has nothing to say — an
     * entry whose visit has been tidied up keeps the words it was written
     * with, there being nothing left to name it from.
     */
    private function describeRows(string $table, array $rows): array
    {
        $m = Registry::get($table);
        if (! isset($m['describer']) || ! $rows) {
            return $rows;
        }
        $said = $this->described($table, array_map('strval', array_column($rows, $m['pk'])));

        return array_map(function (array $row) use ($said, $m) {
            $text = $said[(string) $row[$m['pk']]] ?? null;

            return $text === null ? $row : [...$row, $m['display'] => $text];
        }, $rows);
    }

    /**
     * Labels for a table's records, sorted by name (or date). Records sharing
     * a label are told apart by their 'detail' column: "Φωτεινή Βλάχου (30690…)"
     * — and a table saying 'detail_always' puts it on every one of them (an
     * owner's phone, which is how the clinic picks the owner out).
     *
     * That wordier label belongs to the dropdowns alone, so it is kept under a
     * cache key of its own: labelsOf() — the names a *list* shows in a linked
     * column — reads the plain one and must not pick this up.
     */
    public function optionLabels(string $table): array
    {
        $always = ! empty(Registry::get($table)['detail_always']);
        $key = $this->labelKey($table).($always ? ':detail' : '');
        if (isset($this->labelCache[$key])) {
            return $this->labelCache[$key];
        }
        $rows = $this->records->labelRows($table);
        // What the table says about its own rows comes first, the count of
        // namesakes being over the words the dropdown actually shows.
        $said = $this->described($table, null);
        $name = fn (object $r): string => $said[(string) $r->id] ?? (string) $r->label;
        $seen = array_count_values(array_map($name, $rows));
        $labels = [];
        foreach ($rows as $r) {
            $label = $name($r);
            if (($always || $seen[$label] > 1) && ($r->detail ?? '') !== '') {
                $label .= ' ('.$r->detail.')';
            }
            $labels[$r->id] = $label;
        }

        return $this->labelCache[$key] = $labels;
    }

    /**
     * Options for a dropdown of $table: [{id, label, parent?, info?}].
     * 'parent' is set for dependent lists (a breed's species); 'info' carries
     * the record shown under the field — the one behind a 'show_parent' field
     * (a patient's owner + contact), or the option itself where the field asks
     * for 'show_contact' (the owner under a patient's own owner field).
     */
    public function options(string $table): array
    {
        $parentCols = [];
        $infoCols = [];
        $itself = false;
        foreach (Registry::tables() as $m) {
            foreach ($m['fields'] as $f) {
                if (($f['ref'] ?? null) === $table && isset($f['depends'])) {
                    $parentCols[$f['depends']] = true;
                }
                if (($f['ref'] ?? null) === $table && isset($f['show_parent'])) {
                    $infoCols[$f['show_parent']] = true;
                }
                $itself = $itself || (($f['ref'] ?? null) === $table && ! empty($f['show_contact']));
            }
        }
        $own = $itself ? $this->ownDetails($table) : [];
        $parents = $parentCols ? $this->records->columnsById($table, array_keys($parentCols)) : [];
        $details = [];
        foreach (array_keys($infoCols) as $col) {
            $details[$col] = $this->parentDetails($table, $col);
        }
        // e.g. patients: the owner's name follows the patient's ("Λούνα — Μαρία Παπαδοπούλου"),
        // so pets are recognisable — and findable by typing the owner's name.
        $with = $this->optionNames($table, $details);

        $out = [];
        foreach ($this->optionLabels($table) as $id => $label) {
            if (isset($with[$id])) {
                $label .= ' — '.$with[$id];
            }
            $o = ['id' => (string) $id, 'label' => $label];
            foreach (array_keys($parentCols) as $col) {
                $o['parent'] = $parents[$id][$col] ?? null;
            }
            foreach (array_keys($infoCols) as $col) {
                $o['info'] = $details[$col][$id] ?? null;
            }
            // A field showing the option itself fills the same slot; no table is
            // asked for both, and a parent named for it would be the one meant.
            if ($own && ! isset($o['info'])) {
                $o['info'] = $own[$id] ?? null;
            }
            $out[] = $o;
        }

        return $out;
    }

    /**
     * The names that follow a record's own in a dropdown: the record its
     * 'option_names' (dropdowns only) or 'option_with' field points to, and
     * that record's own in turn — an appointment is "2026-11-02 11:00 — Λούνα
     * — Μαρία Παπαδοπούλου", the hour alone saying nothing about whose it is.
     * The chain ends by itself: a link always points at a table listed before
     * this one (Tests\Unit\Support\RegistryTest), so it cannot come back here.
     *
     * $known: parentDetails already read for this table, by column.
     *
     * @param  array<string, array<string, array{id: string, table: string, label: string, contact: list<string>}>>  $known
     * @return array<string, string>
     */
    private function optionNames(string $table, array $known = []): array
    {
        $m = Registry::get($table);
        $col = $m['option_names'] ?? $m['option_with'] ?? null;
        if ($col === null) {
            return [];
        }
        $deeper = $this->optionNames($m['fields'][$col]['ref']);
        $out = [];
        foreach ($known[$col] ?? $this->parentDetails($table, $col) as $id => $parent) {
            $out[$id] = $parent['label'].(isset($deeper[$parent['id']]) ? ' — '.$deeper[$parent['id']] : '');
        }

        return $out;
    }

    /**
     * Each row of $table as the block under a field shows it — itself, rather
     * than something it links to: [id, table, label, contact[]]. The name is
     * the plain one (the contact details follow it, and tell namesakes apart
     * on their own), and a row with nothing to show is left out.
     *
     * @return array<string, array{id: string, table: string, label: string, contact: list<string>}>
     */
    public function ownDetails(string $table): array
    {
        $m = Registry::get($table);
        $contact = $m['contact'] ?? [];
        $out = [];
        foreach ($this->records->columnsById($table, array_merge([$m['display']], $contact)) as $id => $row) {
            $out[(string) $id] = [
                'id' => (string) $id,
                'table' => $table,
                'label' => (string) ($row[$m['display']] ?? ''),
                'contact' => array_values(array_filter(array_map(fn ($c) => (string) ($row[$c] ?? ''), $contact), fn (string $c) => $c !== '')),
            ];
        }

        return $out;
    }

    /**
     * The record linked from each row of $table through $col, with contact
     * details: each patient's owner → [id, table, label, contact[]].
     */
    public function parentDetails(string $table, string $col): array
    {
        $parentTable = Registry::get($table)['fields'][$col]['ref'];
        $contact = Registry::get($parentTable)['contact'] ?? [];
        $out = [];
        foreach ($this->records->withParent($table, $col, $contact) as $r) {
            $out[$r->row_id] = [
                'id' => (string) $r->parent_id,
                'table' => $parentTable,
                'label' => (string) $r->parent_label, // plain name; contact details follow
                'contact' => array_values(array_filter(array_map(fn ($c) => (string) ($r->$c ?? ''), $contact), fn (string $c) => $c !== '')),
            ];
        }

        return $out;
    }

    /* -------------------------------------------------------- validation */

    /**
     * Validate and normalise a row. Returns [data, errors]. CSV rows may give
     * a lookup by name ('alias', e.g. species "Dog") instead of an ID.
     * $stored: the record being updated, whose values stand in for fields
     * not given when checking rules across fields.
     */
    public function normalize(string $table, array $input, array $stored = []): array
    {
        $m = Registry::get($table);
        $data = [];
        $errors = [];
        foreach ($m['fields'] as $name => $field) {
            // A field the clinic only reads is never taken from the request,
            // whatever the request says: the loop below writes back what the
            // row already had. Skipped here and not merely dropped there, or a
            // value nobody may type would still be refused as invalid.
            if (! empty($field['readonly'])) {
                continue;
            }
            if (isset($field['alias']) && ! array_key_exists($name, $input) && array_key_exists($field['alias'], $input)) {
                $lookup = trim((string) $input[$field['alias']]);
                $input[$name] = '';
                if ($lookup !== '') {
                    $scope = isset($field['depends']) ? [$field['depends'] => $data[$field['depends']] ?? ''] : [];
                    $id = $this->records->findIdByName($field['ref'], $lookup, $scope);
                    if ($id === null) {
                        $errors[] = __("Unknown :field ':value'", ['field' => mb_strtolower(Registry::fieldLabel($table, $name)), 'value' => $lookup]);
                    } else {
                        $input[$name] = $id;
                    }
                }
            }
            if (! array_key_exists($name, $input)) {
                continue;
            }
            [$data[$name], $err] = $this->normalizeValue($field, Registry::fieldLabel($table, $name), $input[$name]);
            if (! $err && ($name === $m['pk'] || $field['type'] === 'fk') && mb_strlen((string) $data[$name]) > Registry::ID_LENGTH) {
                $err = __(':field: too long (max :max characters)', ['field' => Registry::fieldLabel($table, $name), 'max' => Registry::ID_LENGTH]);
                $data[$name] = null;
            }
            if ($err) {
                $errors[] = $err;
            }
        }
        // A link left empty means "the one it has, or else the clinic's first":
        // every clinic has at least one room and that is the one it books into,
        // so a form, a drag and an import need not name it, and a partial update
        // of another field can't move a saved appointment to another room. A loop
        // of its own, because the one above only sees fields the input has a key
        // for — an import row or an API call usually has none — and before the
        // one below, where 'required' fires.
        foreach ($m['fields'] as $name => $field) {
            if (empty($field['default_first']) || (array_key_exists($name, $data) && $data[$name] !== null)) {
                continue;
            }
            $fill = $stored[$name] ?? $this->firstId($field['ref']);
            if ($fill === null) {
                unset($data[$name]); // nothing to take: 'required' below says so

                continue;
            }
            $data[$name] = $fill;
        }
        // What the app keeps for itself (an entry's paid amount and status, moved
        // by a payment alone — App\Services\LedgerService::recount): the row keeps
        // what it had, and a new record takes the field's 'default'. Here rather
        // than in a controller so that every way in is the same one — the card,
        // the API, an import — and before 'required' fires, which such a field
        // would otherwise trip by never being in the input at all.
        foreach ($m['fields'] as $name => $field) {
            if (empty($field['readonly'])) {
                continue;
            }
            $keep = $stored[$name] ?? $field['default'] ?? null;
            if ($keep === null) {
                unset($data[$name]);

                continue;
            }
            $data[$name] = $keep;
        }
        // A field another one decides (the Registry's 'forced'): while that one
        // holds the value named — in this save, or as stored where the save
        // leaves it out — this one is that value, whatever was sent. An owner
        // who wants no messages is invited to nothing (owners.portal_invite).
        foreach ($m['fields'] as $name => $field) {
            $forced = $field['forced'] ?? null;
            if ($forced !== null && ($data[$forced['by']] ?? $stored[$forced['by']] ?? null) === $forced['when']) {
                $data[$name] = $forced['value'];
            }
        }
        foreach ($m['fields'] as $name => $field) {
            if (! empty($field['required']) && ! array_key_exists($name, $data)) {
                $errors[] = __('The field «:field» is required', ['field' => Registry::fieldLabel($table, $name)]);
            }
            // A dependent choice (breed) must belong to its parent (species).
            if (isset($field['depends']) && ($data[$name] ?? null) !== null) {
                $parent = $this->records->value($field['ref'], $data[$name], $field['depends']);
                if ($parent !== null && $parent !== ($data[$field['depends']] ?? null)) {
                    $errors[] = __('«:field» does not belong to the selected «:parent»', [
                        'field' => Registry::fieldLabel($table, $name), 'parent' => mb_strtolower(Registry::fieldLabel($table, $field['depends'])),
                    ]);
                }
            }
            // A later time (an appointment's end) must come after the other one (its start).
            // Normalised values are "Y-m-d H:i:s", so they compare as strings.
            if (isset($field['after']) && ($data[$name] ?? null) !== null && ($data[$field['after']] ?? null) !== null
                && $data[$name] <= $data[$field['after']]) {
                $errors[] = __('«:field» must be after «:other»', [
                    'field' => Registry::fieldLabel($table, $name), 'other' => mb_strtolower(Registry::fieldLabel($table, $field['after'])),
                ]);
            }
            // Options allowed only while a time is ahead (a future appointment: scheduled or cancelled).
            $when = isset($field['future']) ? ($data[$field['future']['when']] ?? $stored[$field['future']['when']] ?? null) : null;
            if ($when !== null && ($data[$name] ?? null) !== null && (string) $when > now()->format('Y-m-d H:i:s')
                && ! in_array($data[$name], $field['future']['options'], true)) {
                $errors[] = __('«:field» can only be :choices while «:when» is in the future', [
                    'field' => Registry::fieldLabel($table, $name),
                    'choices' => implode(' / ', array_map(fn ($c) => Registry::enumLabel($field, $c), $field['future']['options'])),
                    'when' => mb_strtolower(Registry::fieldLabel($table, $field['future']['when'])),
                ]);
            }
        }
        // A detail only kept while another field has a value (a sterilization date while "sterilized" is Yes).
        foreach ($m['fields'] as $name => $field) {
            if (! isset($field['only_if'])) {
                continue;
            }
            [$other, $wanted] = [array_key_first($field['only_if']), (array) reset($field['only_if'])];
            $current = array_key_exists($other, $data) ? $data[$other] : ($stored[$other] ?? null);
            if (! in_array($current, $wanted, true) && (array_key_exists($name, $data) || ($stored[$name] ?? null) !== null)) {
                $data[$name] = null;
            }
        }
        // A date that can't be in the future (sterilized, died); Y-m-d compares as a string.
        foreach ($m['fields'] as $name => $field) {
            if (! empty($field['past']) && ($data[$name] ?? null) !== null && $data[$name] > now()->format('Y-m-d')) {
                $errors[] = __('«:field» can\'t be in the future', ['field' => Registry::fieldLabel($table, $name)]);
            }
        }
        // A date that can't be earlier than another (sterilized after birth). Whichever of the two
        // was just changed is the one the message names; values are Y-m-d, so they compare as strings.
        foreach ($m['fields'] as $name => $field) {
            if (! isset($field['not_before'])) {
                continue;
            }
            $other = $field['not_before'];
            $value = fn (string $f) => array_key_exists($f, $data) ? $data[$f] : ($stored[$f] ?? null);
            $changed = fn (string $f) => array_key_exists($f, $data) && $data[$f] !== ($stored[$f] ?? null);
            if ($value($name) !== null && $value($other) !== null && $value($name) < $value($other)) {
                [$later, $earlier] = [Registry::fieldLabel($table, $name), Registry::fieldLabel($table, $other)];
                $errors[] = $changed($other) && ! $changed($name)
                    ? __('«:field» can\'t be after «:other»', ['field' => $earlier, 'other' => mb_strtolower($later)])
                    : __('«:field» can\'t be before «:other»', ['field' => $later, 'other' => mb_strtolower($earlier)]);
            }
        }
        // Rules across fields (a reminder's interval and end date).
        if (isset($m['validator']) && ! $errors) {
            array_push($errors, ...app($m['validator'])->rowErrors($data + $stored));
        }
        // A field something outside the row hangs off (the Registry's 'locker':
        // a vet's address while an invitation waits on it [454]) keeps its value.
        // Here, so the card, the API and an import are one door; an update only,
        // a new row having nothing hanging off it yet.
        if ($stored !== [] && isset($m['locker'])) {
            foreach ($this->lockedFields($table, (string) $stored[$m['pk']]) as $name => $why) {
                if (array_key_exists($name, $data) && (string) $data[$name] !== (string) ($stored[$name] ?? '')) {
                    $errors[] = $why;
                }
            }
        }

        return [$data, $errors];
    }

    /** One field: [value|null, error|null]. Empty strings become NULL. */
    public function normalizeValue(array $field, string $name, mixed $raw): array
    {
        if ($raw !== null && ! is_scalar($raw)) {
            return [null, __(':field: invalid value', ['field' => $name])];
        }
        // Strip control characters (NUL, escape sequences...) but keep tabs and newlines.
        $v = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) ($raw ?? '')) ?? '');
        $max = $field['type'] === 'textarea' ? 10000 : 255;
        if (mb_strlen($v) > $max) {
            return [null, __(':field: too long (max :max characters)', ['field' => $name, 'max' => $max])];
        }
        if ($v === '') {
            if (array_key_exists('default', $field)) {
                return [$field['default'], null];
            }
            // A link that takes the table's first record when it is left empty
            // (an appointment's room): nothing to say here, the answer being in
            // the database, which this method reads none of. normalize() fills
            // it in, and says it is required only if there is no record at all.
            if (! empty($field['default_first'])) {
                return [null, null];
            }

            return [null, ! empty($field['required']) ? __('The field «:field» is required', ['field' => $name]) : null];
        }
        switch ($field['type']) {
            case 'integer':
                if (! preg_match('/^\d{1,9}$/', $v)) {
                    return [null, __(':field: must be a whole number', ['field' => $name])];
                }
                $v = (int) $v;
                if ($v < ($field['min'] ?? 0) || (isset($field['max']) && $v > $field['max'])) {
                    return [null, __(':field: must be between :min and :max', ['field' => $name, 'min' => $field['min'] ?? 0, 'max' => $field['max'] ?? PHP_INT_MAX])];
                }
                break;
            case 'decimal':
                // A point or a comma before the decimals; kept with exactly that many (12,5 → 12.50).
                $places = $field['decimals'] ?? 2;
                if (! preg_match('/^\d{1,9}(?:[.,]\d{1,'.$places.'})?$/', $v)) {
                    return [null, __(':field: must be a number with at most :decimals decimals', ['field' => $name, 'decimals' => $places])];
                }
                $n = (float) str_replace(',', '.', $v);
                if ($n < ($field['min'] ?? 0) || (isset($field['max']) && $n > $field['max'])) {
                    return [null, __(':field: must be between :min and :max', ['field' => $name, 'min' => $field['min'] ?? 0, 'max' => $field['max'] ?? PHP_INT_MAX])];
                }
                $v = number_format($n, $places, '.', '');
                break;
            case 'phone':
                // Digits only; spaces, dashes, dots, brackets and a leading + are dropped.
                $digits = preg_replace('/[\s\-.()]/', '', preg_replace('/^\+/', '', $v));
                if (! preg_match('/^\d{3,20}$/', $digits)) {
                    return [null, __(":field: invalid phone number ':value' (digits only)", ['field' => $name, 'value' => $v])];
                }
                $v = $digits;
                break;
            case 'vat':
                // ΑΦΜ: spaces, dots, dashes and an EL/GR prefix are dropped.
                $digits = preg_replace('/^(EL|GR)/i', '', preg_replace('/[\s\-.]/', '', $v));
                if (! VatNumber::isValid($digits)) {
                    return [null, __(":field: invalid VAT number ':value' (9 digits)", ['field' => $name, 'value' => $v])];
                }
                $v = $digits;
                break;
            case 'email':
                if (! filter_var($v, FILTER_VALIDATE_EMAIL)) {
                    return [null, __(":field: invalid email ':value'", ['field' => $name, 'value' => $v])];
                }
                break;
            case 'date':
                $d = DateTime::createFromFormat('!Y-m-d', $v);
                if (! $d || $d->format('Y-m-d') !== $v) {
                    return [null, __(":field: invalid date ':value' (expected YYYY-MM-DD)", ['field' => $name, 'value' => $v])];
                }
                break;
            case 'datetime':
                // ISO 8601 with offset (CSV) or datetime-local (form); stored as the local clock time given.
                try {
                    $v = (new DateTime($v))->format('Y-m-d H:i:s');
                } catch (Exception) {
                    return [null, __(":field: invalid date/time ':value'", ['field' => $name, 'value' => $v])];
                }
                break;
            case 'enum':
                // Stored as codes; accept the code or its label in any UI language.
                $match = null;
                foreach ($field['options'] as $code => $label) {
                    $labels = array_map([self::class, 'fold'], $this->labelsInAllLocales($label));
                    if (strcasecmp((string) $code, $v) === 0 || in_array(self::fold($v), $labels, true)) {
                        $match = (string) $code;
                    }
                }
                if ($match === null) {
                    $choices = implode(', ', array_map(fn ($c) => Registry::enumLabel($field, (string) $c), array_keys($field['options'])));

                    return [null, __(":field: ':value' is not one of :choices", ['field' => $name, 'value' => $v, 'choices' => $choices])];
                }
                $v = $match;
                break;
        }

        return [$v, null];
    }

    /**
     * Whether this is the record its table may never lose: the first one of a
     * 'keep_first' list. Asked by delete() and by App\Services\MergeService,
     * which deletes a record of its own accord — the rule is about the record
     * going, not about the way it goes.
     */
    public function isKept(string $table, string $id): bool
    {
        return isset(Registry::get($table)['keep_first']) && $this->firstId($table) === $id;
    }

    /**
     * The default record: lowest ID, preferring 'active' ones when the table has
     * a status. Asked once per table for the request — a 'default_first' field
     * asks it per row, and an import normalizes thousands of them.
     */
    public function firstId(string $table): ?string
    {
        $key = Tenant::id().':'.$table;
        if (isset($this->firstCache[$key])) {
            return $this->firstCache[$key];
        }
        $id = $this->records->firstId($table, isset(Registry::get($table)['fields']['status']['options']['active']));

        // Only an answer is kept: a table that was empty may get its first record
        // in this very request (a clinic being created), and a cached null would
        // outlive that.
        return $id === null ? null : $this->firstCache[$key] = $id;
    }

    /** An English UI string in every supported locale. */
    private function labelsInAllLocales(string $label): array
    {
        return array_unique(array_map(fn ($l) => Lang::get($label, [], $l), SetLocale::LOCALES));
    }

    /**
     * Lowercase and strip Greek, Spanish and Italian accents, for comparing typed
     * values: Greek capitals are written without accents, so 'ΘΗΛΥΚΟ' must
     * match 'Θηλυκό' (and 'CANCELADA' 'cancelada', 'Medico' 'Médico').
     */
    public static function fold(string $s): string
    {
        return strtr(mb_strtolower($s), [
            'ά' => 'α', 'έ' => 'ε', 'ή' => 'η', 'ί' => 'ι', 'ϊ' => 'ι', 'ΐ' => 'ι',
            'ό' => 'ο', 'ύ' => 'υ', 'ϋ' => 'υ', 'ΰ' => 'υ', 'ώ' => 'ω', 'ς' => 'σ',
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u',
            'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
        ]);
    }
}
