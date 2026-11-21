<?php

namespace App\Repositories;

use App\Support\Notifiable;
use App\Support\Registry;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Data access for the clinic tables described in App\Support\Registry.
 *
 * Every query on those tables goes through here, and is about the current
 * user's clinic only (App\Support\Tenant): their rows, joined on the code
 * and the user. Values are always bound parameters; table and column names
 * come only from the Registry (checked at boot by Registry::checkIdentifiers()).
 * Rows come back without the user columns.
 */
class RecordRepository
{
    /**
     * One page of rows plus the total number of matches.
     *
     * @param  array<string, string|list<string>>  $filters  column => exact value, or any of several
     * @param  array{pattern: string, like: string[], in: array<string, string[]>, linked?: array<string, string>, linked_parent?: array<string, array{string, string}>, digits?: array<string, string>, regexp?: array{pattern: string, columns: string[]}}|null  $search
     *                                                                                                                                                                                                                                                                      text search: LIKE $pattern on the 'like' columns, OR the column's value in the
     *                                                                                                                                                                                                                                                                      given codes, OR (linked: column => table) the linked record's name LIKE $pattern,
     *                                                                                                                                                                                                                                                                      OR (digits: column => pattern) the column LIKE its digits-only pattern, OR
     *                                                                                                                                                                                                                                                                      (regexp) the Greeklish pattern on the columns that hold words
     * @param  array{column: string, dir: string, linked?: string, codes?: string[]}  $order
     *                                                                                        sort by the column; with 'linked' (a table) by the linked record's name instead of its ID;
     *                                                                                        with 'codes' in that order (option codes listed by their translated label)
     * @param  array{column: string, from: ?string, to: ?string, until?: ?string}|null  $period
     *                                                                                           the days the list is narrowed to (`Y-m-d`), either bound on its own;
     *                                                                                           with 'until' (a column) the row lasts and the period is an overlap
     * @param  array{column: string, before: string, past: bool}|null  $overdue
     *                                                                           past: the column's day is before 'before'; otherwise it is not, or is empty
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function paginate(string $table, array $filters, ?array $search, array $order, int $offset, int $limit, ?array $period = null, ?array $overdue = null): array
    {
        $pk = Registry::get($table)['pk'];
        $query = Tenant::table($table);
        self::narrow($query, $filters);
        if ($overdue) {
            // An empty due day is never overdue, so it falls in the other half.
            if ($overdue['past']) {
                $query->where($overdue['column'], '<', $overdue['before']);
            } else {
                $query->where(fn (Builder $w) => $w->whereNull($overdue['column'])
                    ->orWhere($overdue['column'], '>=', $overdue['before']));
            }
        }
        if ($period) {
            // The whole of both days. A datetime column is compared against the
            // **moments** that bound them — `>= from 00:00:00` and `< the day
            // after to` — rather than DATE(column), which no index can help
            // with: an appointment at 18:30 belongs to its own day.
            $fields = Registry::get($table)['fields'];
            $datetime = $fields[$period['column']]['type'] === 'datetime';
            // **A row that lasts is in the period if it overlaps it** [284]:
            // «από» is then asked of the column the row **stops** at (the
            // Registry's `period_end`: a stay's discharge) rather than of the
            // one it starts at — it had not ended before the period began — and
            // a row that has **not** stopped passes that by itself, which is
            // how an animal admitted in October and still in is in every month
            // since. Without it a ward asked for last month lost exactly the
            // animals that had been in longest. «έως» is the same question
            // either way: whatever lasts, it had to have begun by then.
            $until = $period['until'] ?? null;
            if ($period['from'] !== null && $until !== null) {
                $ended = $fields[$until]['type'] === 'datetime' ? $period['from'].' 00:00:00' : $period['from'];
                $query->where(fn (Builder $w) => $w->whereNull($until)->orWhere($until, '>=', $ended));
            } elseif ($period['from'] !== null) {
                $query->where($period['column'], '>=', $datetime ? $period['from'].' 00:00:00' : $period['from']);
            }
            if ($period['to'] !== null && $datetime) {
                $query->where($period['column'], '<', CarbonImmutable::parse($period['to'])->addDay()->format('Y-m-d').' 00:00:00');
            } elseif ($period['to'] !== null) {
                $query->where($period['column'], '<=', $period['to']);
            }
        }
        if ($search) {
            $query->where(function (Builder $w) use ($search) {
                foreach ($search['like'] as $column) {
                    $w->orWhere($column, 'like', $search['pattern']);
                }
                foreach ($search['in'] as $column => $codes) {
                    $w->orWhereIn($column, $codes);
                }
                // Phone / VAT columns by the digits of a number typed with spaces, + or a prefix.
                foreach ($search['digits'] ?? [] as $column => $pattern) {
                    $w->orWhere($column, 'like', $pattern);
                }
                // The Greek that Latin letters were typed for: «louna» finds Λούνα
                // (App\Support\Greeklish). The pattern is a binding like any other
                // value; the columns are the Registry's, as every identifier here is.
                foreach ($search['regexp']['columns'] ?? [] as $column) {
                    $w->orWhereRaw('`'.$column.'` regexp ?', [$search['regexp']['pattern']]);
                }
                // Linked records by their parent's name, e.g. clinical history whose patient's owner matches.
                foreach ($search['linked_parent'] ?? [] as $column => [$refTable, $parentColumn]) {
                    $ref = Registry::get($refTable);
                    $parentTable = $ref['fields'][$parentColumn]['ref'];
                    $parent = Registry::get($parentTable);
                    $w->orWhereIn($column, fn (Builder $sub) => $sub->select($ref['pk'])->from($refTable)->where('user_id', Tenant::id())
                        ->whereIn($parentColumn, fn (Builder $p) => $p->select($parent['pk'])->from($parentTable)->where('user_id', Tenant::id())
                            ->where(fn (Builder $n) => self::named($n, $parent, $search))));
                }
                // Linked records by name, e.g. patients whose owner's name matches.
                foreach ($search['linked'] ?? [] as $column => $refTable) {
                    $ref = Registry::get($refTable);
                    $w->orWhereIn($column, fn (Builder $sub) => $sub->select($ref['pk'])->from($refTable)->where('user_id', Tenant::id())
                        ->where(fn (Builder $n) => self::named($n, $ref, $search)));
                }
            });
        }
        $total = (clone $query)->count();
        [$column, $dir] = [$order['column'], $order['dir'] === 'desc' ? 'desc' : 'asc'];
        if (isset($order['linked'])) {
            // By the name shown (owner's name), not the hidden ID (O001); the collation orders Greek correctly.
            $ref = Registry::get($order['linked']);
            // By the name **shown** [294] — which for a species or a breed is
            // the English one where the reader is reading English — and never
            // the hidden ID (O001); the collation orders Greek correctly.
            $linked = DB::table($order['linked']);
            $query->orderBy((Registry::englishName($order['linked']) === null
                ? $linked->select($ref['display'])
                : $linked->selectRaw(Registry::nameSql($order['linked'])))
                ->whereColumn($order['linked'].'.'.$ref['pk'], "$table.$column")->whereColumn($order['linked'].'.user_id', "$table.user_id"), $dir);
        } elseif (! empty($order['codes'])) {
            // Option codes in the order of their labels: FIELD() gives each code its position.
            $query->orderByRaw('FIELD(`'.$column.'`, '.implode(',', array_fill(0, count($order['codes']), '?')).') '.$dir, $order['codes']);
        } else {
            $query->orderBy($column, $dir);
        }
        if ($column !== $pk) {
            $query->orderBy($pk, $dir); // stable paging when sort values repeat
        }

        return [
            'rows' => $query->offset(max(0, $offset))->limit($limit)->get()->map(fn ($r) => self::strip($table, (array) $r))->all(),
            'total' => $total,
        ];
    }

    /**
     * The name a linked record is found by: LIKE what was typed, or — when
     * Latin letters were typed for Greek ones — the Greeklish pattern as well,
     * so «papadopoulou» finds the owner's pets and not only the owner. Only a
     * name made of words is asked that: a table named by an hour or a day
     * («2026-11-02 11:00:00») has no Greek in it to find.
     *
     * @param  array<string, mixed>  $meta  the Registry entry of the table the name is in
     * @param  array<string, mixed>  $search
     */
    private static function named(Builder $w, array $meta, array $search): void
    {
        $display = $meta['display'];
        $w->where($display, 'like', $search['pattern']);
        if (isset($search['regexp']) && in_array($meta['fields'][$display]['type'] ?? '', ['text', 'textarea'], true)) {
            $w->orWhereRaw('`'.$display.'` regexp ?', [$search['regexp']['pattern']]);
        }
        // **Either name finds it** [294]: a species and a breed keep an English
        // name beside the stored one (Registry 'display_en'), and whichever of
        // the two the reader is being shown, the other is still what somebody
        // might type. Asked whatever the language is, so a Greek clinic typing
        // «labrador» finds it too.
        if (isset($meta['display_en'])) {
            $w->orWhere($meta['display_en'], 'like', $search['pattern']);
        }
    }

    /**
     * What a record is called **to a person** [342] — the activity log's
     * name for it: its display (`Registry::nameSql`, so a species or breed in
     * the reader's language), a moment to the minute, and the animal's name in
     * front where the record belongs to one («Λούνα · 2026-11-20 09:00»), a
     * date alone saying nothing about whose appointment it was. Null for a
     * record this clinic has not got.
     */
    public function nameOf(string $table, string $id): ?string
    {
        $m = Registry::get($table);
        $hasPatient = isset($m['fields']['patient_id']) && $table !== 'patients';
        $q = Tenant::table("$table as r")->where("r.{$m['pk']}", $id)
            ->selectRaw(Registry::nameSql($table, 'r').' as name');
        if ($hasPatient) {
            $q->leftJoin('patients as p', fn ($j) => Tenant::on($j, 'p.patient_id', 'r.patient_id'))
                ->addSelect('p.name as patient');
        }
        $row = $q->first();
        if ($row === null) {
            return null;
        }
        $name = (string) ($row->name ?? '');
        // A stored moment to the minute: «2026-11-20 09:00», not «…09:00:00».
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $name)) {
            $name = substr($name, 0, 16);
        }
        $patient = $hasPatient ? trim((string) ($row->patient ?? '')) : '';

        return $patient === '' ? $name : ($name === '' ? $patient : "$patient · $name");
    }

    /**
     * Which of these ids are still records of this clinic's — one query, the
     * ids bound — so the activity log [342] can link to what is there and
     * leave as plain words what has since been deleted.
     *
     * @param  string[]  $ids
     * @return array<string, true>
     */
    public function existing(string $table, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $pk = Registry::get($table)['pk'];

        return array_fill_keys(array_map('strval', Tenant::table($table)->whereIn($pk, array_values($ids))->pluck($pk)->all()), true);
    }

    public function find(string $table, string $id): ?array
    {
        $row = Tenant::table($table)->where(Registry::get($table)['pk'], $id)->first();

        return $row ? self::strip($table, (array) $row) : null;
    }

    /**
     * A row as the app knows it: without its user and the user copies of its
     * links, without the hash of a pending confirmation link (the one secret
     * among these columns, and of no use to the app), and — for a table with
     * an address to confirm (owners.email) — with the plain answer to whether
     * the address in the row is confirmed, worked out in the one place that
     * rule lives (App\Support\Notifiable), so a list, a card and the decision
     * to send all read it the same way.
     */
    private static function strip(string $table, array $row): array
    {
        unset($row['user_id'], $row['email_token']);
        foreach (array_keys(Tenant::CLEARED_LINKS[$table] ?? []) as $column) {
            unset($row[Tenant::linkUser($column)]);
        }
        $confirm = Registry::confirmField($table);
        if ($confirm !== null) {
            $email = $row[$confirm] ?? null;
            $row[$confirm.'_confirmed'] = Notifiable::byEmail(is_string($email) ? $email : null,
                is_string($as = $row[$confirm.'_confirmed_as'] ?? null) ? $as : null);
        }

        return $row;
    }

    /** One column of one record, or null. */
    public function value(string $table, string $id, string $column): mixed
    {
        return Tenant::table($table)->where(Registry::get($table)['pk'], $id)->value($column);
    }

    /**
     * How many rows the table holds, or how many of them a column's exact
     * value — the dashboard counts the materials of one category this way.
     *
     * @param  array<string, string|list<string>>  $filters  column => exact value, as paginate() takes them
     */
    public function count(string $table, array $filters = []): int
    {
        $query = Tenant::table($table);
        self::narrow($query, $filters);

        return $query->count();
    }

    /**
     * The filters a list or a count is narrowed by: a column's exact value, or
     * **any of several** of them [244] — an enum asked for every code but one,
     * which is what a queue's lower half is (Registry 'queue'). The columns are
     * the Registry's, as every identifier here is, and the values are bindings
     * either way.
     *
     * @param  array<string, string|list<string>>  $filters
     */
    private static function narrow(Builder $query, array $filters): void
    {
        foreach ($filters as $column => $value) {
            if (is_array($value)) {
                $query->whereIn($column, $value);
            } else {
                $query->where($column, $value);
            }
        }
    }

    /* ---------------------------------------------------------- writes */

    /** The next free ID, e.g. 'P035' after 'P034' (the table's Registry prefix plus 3+ digits). */
    public function nextId(string $table): string
    {
        $m = Registry::get($table);
        $max = Tenant::table($table)
            ->whereRaw('`'.$m['pk'].'` REGEXP ?', ['^'.$m['prefix'].'[0-9]+$'])
            ->selectRaw('MAX(CAST(SUBSTRING(`'.$m['pk'].'`, ?) AS UNSIGNED)) AS n', [strlen($m['prefix']) + 1])
            ->value('n');

        return $m['prefix'].str_pad((string) ((int) $max + 1), 3, '0', STR_PAD_LEFT);
    }

    /**
     * Insert with a newly generated ID; if another request took the same ID
     * meanwhile, try the next one. Returns the ID.
     */
    public function insertWithNewId(string $table, array $data): string
    {
        $pk = Registry::get($table)['pk'];
        for ($attempt = 0; ; $attempt++) {
            $id = $this->nextId($table);
            try {
                DB::table($table)->insert(Tenant::row($table, [$pk => $id] + $data));

                return $id;
            } catch (UniqueConstraintViolationException $e) {
                // Only retry clashes on the primary key, not e.g. a duplicate microchip.
                if ($attempt >= 3 || ! str_contains($e->getMessage(), "'PRIMARY'")) {
                    throw $e;
                }
            }
        }
    }

    /** Returns the number of rows changed (0 when nothing differed or the ID is unknown). */
    public function update(string $table, string $id, array $data): int
    {
        return Tenant::table($table)->where(Registry::get($table)['pk'], $id)->update(Tenant::links($table, $data));
    }

    /** Returns the number of rows deleted. */
    public function delete(string $table, string $id): int
    {
        return Tenant::table($table)->where(Registry::get($table)['pk'], $id)->delete();
    }

    /**
     * One column of the rows whose $column is one of $values: the records
     * linked to some others (the patients of an owner…), or their files.
     * Table and column names come from the Registry or the code, never input.
     */
    public function pluckWhereIn(string $table, string $column, array $values, string $pluck): array
    {
        return $values ? Tenant::table($table)->whereIn($column, $values)->pluck($pluck)->map(fn ($v) => (string) $v)->all() : [];
    }

    /**
     * The names of records about to be deleted, written onto the rows that
     * link to them and keep that name (the Registry's 'keeps_name'):
     * $names is [id => the words], $column the link and $into the column the
     * name goes in. One UPDATE per distinct name — one statement for deleting
     * one record, however many rows point at it — and the name is cut to the
     * column's length (Registry::NAME_LENGTH) rather than letting a long one
     * turn a delete into a 422. Returns how many rows kept a name.
     *
     * @param  array<string, string>  $names
     */
    /**
     * Which of $ids a row of $child links to by $column while holding the
     * $where values — the records a delete is refused over (the Registry's
     * 'held_by': an animal in hospital). Columns are the Registry's, values
     * bindings; nothing asked for an empty $ids.
     *
     * @param  list<string>  $ids
     * @param  array<string, string>  $where
     * @return list<string>
     */
    public function linkedIds(string $child, string $column, array $ids, array $where): array
    {
        if (! $ids) {
            return [];
        }
        $query = Tenant::table($child)->whereIn($column, $ids);
        foreach ($where as $field => $value) {
            $query->where($field, $value);
        }

        return array_map('strval', $query->distinct()->pluck($column)->all());
    }

    public function keepNames(string $child, string $column, string $into, array $names): int
    {
        $ids = [];
        foreach ($names as $id => $name) {
            $ids[$name][] = (string) $id;
        }
        $rows = 0;
        foreach ($ids as $name => $forThatName) {
            $rows += Tenant::table($child)->whereIn($column, $forThatName)
                ->update([$into => mb_substr((string) $name, 0, Registry::NAME_LENGTH)]);
        }

        return $rows;
    }

    /** Insert or update by primary key: 'inserted' | 'updated' | 'unchanged'. */
    public function upsert(string $table, array $data): string
    {
        $pk = Registry::get($table)['pk'];
        if (! Tenant::table($table)->where($pk, $data[$pk])->exists()) {
            DB::table($table)->insert(Tenant::row($table, $data));

            return 'inserted';
        }

        return $this->update($table, $data[$pk], array_diff_key($data, [$pk => true])) ? 'updated' : 'unchanged';
    }

    /** Insert or update many rows at once by primary key. */
    public function upsertMany(string $table, array $rows): void
    {
        $pk = Registry::get($table)['pk'];
        $rows = array_map(fn ($r) => Tenant::row($table, $r), $rows);
        DB::table($table)->upsert($rows, ['user_id', $pk], array_values(array_diff(array_keys($rows[0] ?? []), [$pk, 'user_id'])));
    }

    /** Insert unless the ID exists. Returns true if a row was inserted. */
    public function insertIfMissing(string $table, array $data): bool
    {
        return DB::table($table)->insertOrIgnore(Tenant::row($table, $data)) > 0;
    }

    /** Run $work in a database transaction. */
    public function transaction(Closure $work): mixed
    {
        return DB::transaction($work);
    }

    /* ------------------------------------------- lookups and labels */

    /**
     * id, label (display column) and detail column of every record, sorted by
     * label: the raw material for dropdowns and linked-record names.
     *
     * @return array<int, object{id: string, label: mixed, detail?: mixed}>
     */
    public function labelRows(string $table): array
    {
        $m = Registry::get($table);
        // The name this reader is shown, which is also what the dropdown is
        // **sorted** by [294]: a list of species read in English and ordered by
        // their Greek names would be in no order the reader can see.
        $english = Registry::englishName($table) !== null;
        $name = Registry::nameSql($table);
        $cols = [$m['pk'].' as id', $english ? DB::raw("$name as `label`") : $m['display'].' as label'];
        if (isset($m['detail'])) {
            $cols[] = $m['detail'].' as detail';
        }
        $query = Tenant::table($table)->select($cols);

        return ($english ? $query->orderByRaw("$name asc") : $query->orderBy($m['display']))->orderBy($m['pk'])->get()->all();
    }

    /**
     * labelRows for some records only (those shown on a page), each with
     * `namesakes`: how many records in the whole table share its label, so
     * namesakes are still told apart without loading every row.
     */
    public function labelRowsFor(string $table, array $ids): array
    {
        $m = Registry::get($table);
        $english = Registry::englishName($table) !== null;
        $cols = ['r.'.$m['pk'].' as id',
            $english ? DB::raw(Registry::nameSql($table, 'r').' as `label`') : 'r.'.$m['display'].' as label'];
        if (isset($m['detail'])) {
            $cols[] = 'r.'.$m['detail'].' as detail';
        }

        return Tenant::table("$table as r")->select($cols)->whereIn('r.'.$m['pk'], $ids)
            ->selectSub(fn ($q) => $q->from("$table as s")->selectRaw('count(*)')->whereColumn('s.user_id', 'r.user_id')
                ->whereColumn('s.'.$m['display'], 'r.'.$m['display']), 'namesakes')
            ->get()->all();
    }

    /** Every record of $table in ID order (O2 before O10), as arrays. */
    public function allRows(string $table): array
    {
        $pk = Registry::get($table)['pk'];

        return Tenant::table($table)->orderByRaw("LENGTH(`$pk`), `$pk`")->get()->map(fn ($r) => self::strip($table, (array) $r))->all();
    }

    /** Some columns of every record, keyed by ID: [id => [column => value]]. */
    public function columnsById(string $table, array $columns): array
    {
        $pk = Registry::get($table)['pk'];

        return Tenant::table($table)->select(array_merge([$pk], $columns))->get()
            ->keyBy($pk)->map(fn ($r) => (array) $r)->all();
    }

    /** Number of rows of $child per value of its $fk column, for the given IDs: [id => count]. */
    public function countsBy(string $child, string $fk, array $ids): array
    {
        if (! $ids) {
            return [];
        }

        return Tenant::table($child)->whereIn($fk, $ids)->groupBy($fk)
            ->selectRaw('`'.$fk.'` AS id, COUNT(*) AS n')->pluck('n', 'id')->map(fn ($n) => (int) $n)->all();
    }

    /**
     * Each row of $table joined with the record its $column points to:
     * row_id, parent_id, parent_label and the parent's $contact columns.
     *
     * @return array<int, \stdClass>
     */
    public function withParent(string $table, string $column, array $contact): array
    {
        $parentTable = Registry::get($table)['fields'][$column]['ref'];
        $pm = Registry::get($parentTable);

        return Tenant::table("$table as r")
            ->join("$parentTable as p", fn ($j) => Tenant::on($j, 'p.'.$pm['pk'], 'r.'.$column))
            ->select(array_merge(
                ['r.'.Registry::get($table)['pk'].' as row_id', 'p.'.$pm['pk'].' as parent_id', 'p.'.$pm['display'].' as parent_label'],
                array_map(fn ($c) => "p.$c", $contact),
            ))
            ->get()->all();
    }

    /**
     * For the given records of $table, the name of the record their $column
     * points to: patients → their owner's name, [patient_id => name].
     *
     * @return array<string, string>
     */
    public function parentLabels(string $table, string $column, array $ids): array
    {
        $m = Registry::get($table);
        $parentTable = $m['fields'][$column]['ref'];
        $pm = Registry::get($parentTable);
        // Left joined, and falling back to the name the row **kept** of a record that
        // has been deleted (the Registry's 'keeps_name'): a visit of a pet that has
        // gone is still «2026-10-20 — Λούνα», here as in the dropdown it was picked
        // from. A row with neither is left out, and the name it has of its own stands
        // alone — which is what the inner join used to do for all of them.
        $kept = Registry::keptNames($table)[$column] ?? null;
        $label = $kept === null ? '`p`.`'.$pm['display'].'`' : 'COALESCE(`p`.`'.$pm['display']."`, `r`.`$kept`)";

        $rows = Tenant::table("$table as r")
            ->leftJoin("$parentTable as p", fn ($j) => Tenant::on($j, 'p.'.$pm['pk'], 'r.'.$column))
            ->whereIn('r.'.$m['pk'], $ids)
            ->selectRaw("$label as label")->addSelect('r.'.$m['pk'].' as id')
            ->get();
        $out = [];
        foreach ($rows as $r) {
            if ($r->label !== null && $r->label !== '') {
                $out[(string) $r->id] = (string) $r->label;
            }
        }

        return $out;
    }

    /** ID of a reference record (species, breed) by Greek or English name; the collation ignores case and accents. */
    public function findIdByName(string $table, string $name, array $scope = []): ?string
    {
        $query = Tenant::table($table)->where(fn ($w) => $w->where('name', $name)->orWhere('name_en', $name));
        foreach ($scope as $column => $value) {
            $query->where($column, $value);
        }
        $id = $query->value(Registry::get($table)['pk']);

        return $id === null ? null : (string) $id;
    }

    /** The lowest ID, optionally preferring records whose status is 'active'. */
    public function firstId(string $table, bool $preferActive): ?string
    {
        $pk = Registry::get($table)['pk'];
        $query = Tenant::table($table);
        if ($preferActive) {
            $query->orderByRaw("`status` = 'active' DESC");
        }
        $id = $query->orderBy($pk)->value($pk);

        return $id === null ? null : (string) $id;
    }
}
