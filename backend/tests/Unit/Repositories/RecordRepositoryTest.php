<?php

namespace Tests\Unit\Repositories;

use App\Repositories\RecordRepository;
use Tests\Concerns\CapturesQueries;
use Tests\TestCase;

/**
 * How RecordRepository builds its SQL (pretend mode: nothing is executed).
 * Above all: user-supplied values travel only as bound parameters, and
 * every query — joins and subqueries too — is about one user's records.
 */
class RecordRepositoryTest extends TestCase
{
    use CapturesQueries;

    private RecordRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = new RecordRepository;
    }

    public function test_the_records_held_are_one_bound_query(): void
    {
        $q = $this->captureQueries(fn () => $this->repo->linkedIds('hospitalizations', 'patient_id', ['P001', "P2' OR 1=1"], ['status' => 'in']));

        $this->assertStringContainsString('select distinct `patient_id` from `hospitalizations` where `hospitalizations`.`user_id` = ? and `patient_id` in (?, ?) and `status` = ?',
            $this->sqlOf($q));
        $this->assertContains("P2' OR 1=1", $this->bindingsOf($q));
        $this->assertSame([], $this->captureQueries(fn () => $this->repo->linkedIds('hospitalizations', 'patient_id', [], ['status' => 'in'])));
    }

    public function test_paginate_binds_filters_and_search_values(): void
    {
        $evil = "x' OR 1=1 --";
        $queries = $this->captureQueries(fn () => $this->repo->paginate('patients', ['owner_id' => $evil],
            ['pattern' => "%$evil%", 'like' => ['name'], 'in' => ['sex' => ['Female']], 'linked' => ['owner_id' => 'owners']],
            ['column' => 'name', 'dir' => 'asc'], 25, 10));

        $sql = $this->sqlOf($queries);
        $this->assertStringNotContainsString('OR 1=1', $sql);
        $this->assertContains($evil, $this->bindingsOf($queries));
        $this->assertContains("%$evil%", $this->bindingsOf($queries));
        $this->assertStringContainsString('where `patients`.`user_id` = ? and `owner_id` = ?', $sql);
        $this->assertStringContainsString('`sex` in (?)', $sql);
        $this->assertStringContainsString('`owner_id` in (select `owner_id` from `owners` where `user_id` = ? and (`name` like ?))', $sql);
        $this->assertStringContainsString('limit 10 offset 25', $sql);
        $this->assertCount(2, $queries); // count + page
    }

    /**
     * A filter naming several values is one `in (…)` with a binding each [244]
     * — the lower half of a queue, asked for every status but the one above
     * it — and the count beside the page asks the same question.
     */
    public function test_paginate_and_count_take_a_filter_naming_several_values(): void
    {
        $queries = $this->captureQueries(fn () => $this->repo->paginate('appointment_requests',
            ['status' => ['booked', 'declined', 'withdrawn']], null, ['column' => 'preferred_date', 'dir' => 'desc'], 0, 10));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('where `appointment_requests`.`user_id` = ? and `status` in (?, ?, ?)', $sql);
        $this->assertStringNotContainsString('booked', $sql);
        foreach (['booked', 'declined', 'withdrawn'] as $code) {
            $this->assertContains($code, $this->bindingsOf($queries));
        }

        $counted = $this->captureQueries(fn () => $this->repo->count('appointment_requests', ['status' => ['booked', 'declined']]));
        $this->assertStringContainsString('`status` in (?, ?)', $this->sqlOf($counted));
    }

    /**
     * The Greeklish pattern (App\Support\Greeklish) is a value like any other
     * — bound, never written into the SQL — and the columns it is asked of are
     * the Registry's. It is asked of the linked record's name as well, so
     * «papadopoulou» finds the owner's pets and not only the owner.
     */
    public function test_paginate_binds_the_greeklish_pattern_and_never_writes_it_into_the_sql(): void
    {
        $pattern = '(?:[λΛ])(?:[οό]|[ωώ])';
        $queries = $this->captureQueries(fn () => $this->repo->paginate('patients', [],
            ['pattern' => '%lo%', 'like' => ['name'], 'in' => [], 'linked' => ['owner_id' => 'owners'],
                'regexp' => ['pattern' => $pattern, 'columns' => ['name']]],
            ['column' => 'name', 'dir' => 'asc'], 0, 10));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('`name` like ? or `name` regexp ?', $sql);
        $this->assertStringContainsString('(`name` like ? or `name` regexp ?)', $sql); // the owner's name too
        $this->assertStringNotContainsString($pattern, $sql);
        $this->assertContains($pattern, $this->bindingsOf($queries));
    }

    /** A table named by an hour has no Greek in its name to look for, so it is not asked. */
    public function test_a_linked_name_that_is_not_words_is_not_asked_for_greeklish(): void
    {
        $queries = $this->captureQueries(fn () => $this->repo->paginate('clinical_history', [],
            ['pattern' => '%lo%', 'like' => ['diagnosis'], 'in' => [], 'linked' => ['appointment_id' => 'appointments'],
                'regexp' => ['pattern' => '[λΛ]', 'columns' => ['diagnosis']]],
            ['column' => 'visit_date', 'dir' => 'asc'], 0, 10));

        $sql = $this->sqlOf($queries);
        $this->assertStringContainsString('from `appointments`', $sql);
        $this->assertStringNotContainsString('`start_time` regexp', $sql);
    }

    /**
     * A period narrows the list on the day column, with both days whole and
     * both bound. A **datetime** column is compared against the moments that
     * bound them — `>= from 00:00:00` and `< the day after to` — rather than
     * DATE(column), which no index can help with: an appointment at 18:30
     * belongs to its own day and must not be left out of it.
     */
    public function test_paginate_narrows_to_a_period_on_the_whole_of_both_days(): void
    {
        $hours = $this->captureQueries(fn () => $this->repo->paginate('appointments', [], null,
            ['column' => 'start_time', 'dir' => 'desc'], 0, 25,
            ['column' => 'start_time', 'from' => '2026-11-01', 'to' => '2026-11-30']));

        $this->assertStringContainsString('`start_time` >= ? and `start_time` < ?', $this->sqlOf($hours));
        $this->assertStringNotContainsString('date(', strtolower($this->sqlOf($hours)));
        $this->assertSame([self::TENANT, '2026-11-01 00:00:00', '2026-12-01 00:00:00'], array_slice($this->bindingsOf($hours), 0, 3));

        // A plain date column is compared as it is stored, both ends included.
        $days = $this->captureQueries(fn () => $this->repo->paginate('clinical_history', [], null,
            ['column' => 'visit_date', 'dir' => 'desc'], 0, 25,
            ['column' => 'visit_date', 'from' => '2026-11-01', 'to' => '2026-11-30']));

        $this->assertStringContainsString('`visit_date` >= ? and `visit_date` <= ?', $this->sqlOf($days));
        $this->assertSame([self::TENANT, '2026-11-01', '2026-11-30'], array_slice($this->bindingsOf($days), 0, 3));

        // One end alone, and no period at all.
        $open = $this->captureQueries(fn () => $this->repo->paginate('prescriptions', [], null,
            ['column' => 'issued_on', 'dir' => 'desc'], 0, 25, ['column' => 'issued_on', 'from' => null, 'to' => '2026-11-30']));
        $this->assertStringContainsString('`issued_on` <= ?', $this->sqlOf($open));
        $this->assertStringNotContainsString('`issued_on` >=', $this->sqlOf($open));

        $none = $this->captureQueries(fn () => $this->repo->paginate('appointments', [], null,
            ['column' => 'start_time', 'dir' => 'desc'], 0, 25));
        $this->assertStringNotContainsString('`start_time` >=', $this->sqlOf($none));
    }

    /**
     * **A row that lasts is in the period if it overlaps it** [284]: where the
     * table says where its rows stop (the Registry's `period_end`), «από» is
     * asked of the day the row **ended** and «έως» of the day it began — and a
     * row that has not ended passes the first by itself, which is how an animal
     * admitted in October and still in is in every month since. Asked of
     * `admitted_at` alone, a ward narrowed to last month lost exactly the
     * animals that had been in longest.
     */
    public function test_paginate_narrows_a_row_that_lasts_by_its_whole_span(): void
    {
        $stays = $this->captureQueries(fn () => $this->repo->paginate('hospitalizations', [], null,
            ['column' => 'admitted_at', 'dir' => 'desc'], 0, 25,
            ['column' => 'admitted_at', 'from' => '2026-11-01', 'to' => '2026-11-30', 'until' => 'discharged_at']));

        $sql = $this->sqlOf($stays);
        // It began before the period ended…
        $this->assertStringContainsString('`admitted_at` < ?', $sql);
        // …and had not ended before it began.
        $this->assertStringContainsString('(`discharged_at` is null or `discharged_at` >= ?)', $sql);
        $this->assertStringNotContainsString('`admitted_at` >=', $sql);
        $this->assertSame([self::TENANT, '2026-11-01 00:00:00', '2026-12-01 00:00:00'], array_slice($this->bindingsOf($stays), 0, 3));

        // The far end alone is still the day it began: a list asked only «έως»
        // is asked what had started by then.
        $to = $this->sqlOf($this->captureQueries(fn () => $this->repo->paginate('hospitalizations', [], null,
            ['column' => 'admitted_at', 'dir' => 'desc'], 0, 25,
            ['column' => 'admitted_at', 'from' => null, 'to' => '2026-11-30', 'until' => 'discharged_at'])));
        $this->assertStringContainsString('`admitted_at` < ?', $to);
        $this->assertStringNotContainsString('discharged_at', $to);
    }

    public function test_paginate_orders_linked_columns_by_name_and_options_by_label_order(): void
    {
        $linked = $this->sqlOf($this->captureQueries(fn () => $this->repo->paginate('patients', [], null,
            ['column' => 'owner_id', 'dir' => 'desc', 'linked' => 'owners'], 0, 5)));
        $this->assertStringContainsString('order by (select `name` from `owners` where `owners`.`owner_id` = `patients`.`owner_id` '
            .'and `owners`.`user_id` = `patients`.`user_id`) desc, `patient_id` desc', $linked);

        $codes = $this->captureQueries(fn () => $this->repo->paginate('appointments', [], null,
            ['column' => 'status', 'dir' => 'asc', 'codes' => ['cancelled', 'no_show']], 0, 5));
        $this->assertStringContainsString('order by FIELD(`status`, ?,?) asc', $this->sqlOf($codes));
        $this->assertSame([self::TENANT, 'cancelled', 'no_show'], array_slice($this->bindingsOf($codes), 1, 3)); // after the count's
    }

    public function test_paginate_tie_breaks_on_the_key_but_not_twice(): void
    {
        $byKey = $this->sqlOf($this->captureQueries(fn () => $this->repo->paginate('owners', [], null, ['column' => 'owner_id', 'dir' => 'asc'], 0, 5)));
        $this->assertStringContainsString('order by `owner_id` asc limit', $byKey);
        $dir = $this->sqlOf($this->captureQueries(fn () => $this->repo->paginate('owners', [], null, ['column' => 'name', 'dir' => 'sideways'], 0, 5)));
        $this->assertStringContainsString('order by `name` asc, `owner_id` asc', $dir); // unknown direction → asc
    }

    public function test_next_id_queries_the_tables_prefix(): void
    {
        $queries = $this->captureQueries(fn () => $this->assertSame('P001', $this->repo->nextId('patients'))); // pretend: no rows yet
        $this->assertStringContainsString('where `patients`.`user_id` = ? and `patient_id` REGEXP ?', $this->sqlOf($queries)); // each user numbers from P001
        $this->assertContains('^P[0-9]+$', $this->bindingsOf($queries));
    }

    public function test_insert_with_new_id_binds_the_data(): void
    {
        $queries = $this->captureQueries(fn () => $this->assertSame('O001', $this->repo->insertWithNewId('owners', ['name' => "Robert'); DROP TABLE owners;--"])));
        $this->assertStringContainsString('insert into `owners` (`user_id`, `owner_id`, `name`) values (?, ?, ?)', $this->sqlOf($queries));
        $this->assertContains(self::TENANT, $this->bindingsOf($queries));
        $this->assertContains("Robert'); DROP TABLE owners;--", $this->bindingsOf($queries));
    }

    public function test_update_delete_find_and_value_use_the_primary_key(): void
    {
        $q = $this->captureQueries(function () {
            $this->repo->update('owners', 'O001', ['name' => 'X']);
            $this->repo->delete('owners', 'O001');
            $this->assertNull($this->repo->find('owners', 'O001'));
            $this->repo->value('owners', 'O001', 'name');
        });
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('update `owners` set `name` = ? where `owners`.`user_id` = ? and `owner_id` = ?', $sql);
        $this->assertStringContainsString('delete from `owners` where `owners`.`user_id` = ? and `owner_id` = ?', $sql);
        $this->assertSame(4, substr_count($sql, '`owners`.`user_id` = ? and `owner_id` = ?'));
    }

    public function test_lookups_bind_their_values(): void
    {
        $q = $this->captureQueries(function () {
            $this->repo->findIdByName('breeds', 'Mixed', ['species_id' => 'S001']);
            $this->repo->countsBy('appointments', 'patient_id', ['P001', 'P002']);
            $this->repo->firstId('veterinarians', true);
        });
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('where `breeds`.`user_id` = ? and (`name` = ? or `name_en` = ?) and `species_id` = ?', $sql);
        $this->assertStringContainsString('where `appointments`.`user_id` = ? and `patient_id` in (?, ?)', $sql);
        $this->assertStringContainsString("where `veterinarians`.`user_id` = ? order by `status` = 'active' DESC", $sql);
        $t = self::TENANT;
        $this->assertSame([$t, 'Mixed', 'Mixed', 'S001', $t, 'P001', 'P002', $t], $this->bindingsOf($q));
    }

    /** The dashboard's controlled-drugs card: the category is a binding, never spelt into the SQL. */
    public function test_count_narrowed_to_a_column_binds_its_value(): void
    {
        $q = $this->captureQueries(fn () => $this->repo->count('products', ['category' => 'controlled']));
        $this->assertStringContainsString('select count(*) as `aggregate` from `products` where `products`.`user_id` = ? and `category` = ?', $this->sqlOf($q));
        $this->assertSame([self::TENANT, 'controlled'], $this->bindingsOf($q));
    }

    public function test_counts_by_without_ids_runs_no_query(): void
    {
        $this->assertSame([], $this->captureQueries(fn () => $this->assertSame([], $this->repo->countsBy('appointments', 'patient_id', []))));
    }

    public function test_with_parent_joins_the_linked_table(): void
    {
        $sql = $this->sqlOf($this->captureQueries(fn () => $this->repo->withParent('patients', 'owner_id', ['phone', 'email'])));
        $this->assertStringContainsString('inner join `owners` as `p` on `p`.`owner_id` = `r`.`owner_id` and `p`.`user_id` = `r`.`user_id` where `r`.`user_id` = ?', $sql);
        $this->assertStringContainsString('`p`.`phone`, `p`.`email`', $sql);
    }

    public function test_label_rows_select_id_label_and_detail(): void
    {
        $sql = $this->sqlOf($this->captureQueries(fn () => $this->repo->labelRows('owners')));
        $this->assertStringContainsString('select `owner_id` as `id`, `name` as `label`, `phone` as `detail` from `owners` where `owners`.`user_id` = ? order by `name` asc, `owner_id` asc', $sql);
    }

    public function test_label_rows_of_a_species_are_the_english_name_falling_back_to_the_stored_one(): void
    {
        // [294]: the tests read English, which is the one language a species
        // and a breed have a name of their own in (Registry 'display_en').
        $sql = $this->sqlOf($this->captureQueries(fn () => $this->repo->labelRows('species')));
        $this->assertStringContainsString("coalesce(nullif(`name_en`, ''), `name`) as `label`", $sql);
        // And the dropdown is in the order of the names it shows, not of the
        // ones it does not.
        $this->assertStringContainsString("order by coalesce(nullif(`name_en`, ''), `name`) asc, `species_id` asc", $sql);
    }

    public function test_label_rows_of_a_species_for_some_ids_name_them_the_same_way(): void
    {
        $q = $this->captureQueries(fn () => $this->repo->labelRowsFor('breeds', ['B001']));
        $this->assertStringContainsString("coalesce(nullif(`r`.`name_en`, ''), `r`.`name`) as `label`", $this->sqlOf($q));
        $this->assertSame([self::TENANT, 'B001'], $this->bindingsOf($q));
    }

    public function test_a_table_with_one_name_is_asked_for_exactly_what_it_was_before(): void
    {
        // Nothing but species and breeds has a second name, so nothing else
        // pays a raw expression for one: owners are read as they always were.
        $sql = $this->sqlOf($this->captureQueries(fn () => $this->repo->labelRows('owners')));
        $this->assertStringNotContainsString('coalesce', $sql);
    }

    public function test_a_list_sorted_by_a_species_is_sorted_by_the_name_shown(): void
    {
        $sql = $this->sqlOf($this->captureQueries(fn () => $this->repo->paginate('patients', [], null,
            ['column' => 'species_id', 'dir' => 'asc', 'linked' => 'species'], 0, 25)));
        $this->assertStringContainsString("order by (select coalesce(nullif(`name_en`, ''), `name`) from `species`", $sql);
    }

    public function test_a_patient_is_found_by_either_name_of_its_species(): void
    {
        // Searching a list by the name of a record it links to [294]: «dog»
        // finds the animals of a species whose stored name is «Σκύλος», and
        // «σκύλος» goes on finding them too — whichever of the two names the
        // reader is being shown, the other is still one somebody may type.
        $q = $this->captureQueries(fn () => $this->repo->paginate('patients', [],
            ['pattern' => '%dog%', 'like' => ['name'], 'in' => [], 'linked' => ['species_id' => 'species']],
            ['column' => 'name', 'dir' => 'asc'], 0, 25));
        $sql = $this->sqlOf($q);
        $this->assertStringContainsString('select `species_id` from `species` where `user_id` = ? and (`name` like ?', $sql);
        $this->assertStringContainsString('`name_en` like ?', $sql);
        $this->assertContains('%dog%', $this->bindingsOf($q));
    }

    public function test_label_rows_for_some_ids_count_namesakes_in_the_whole_table(): void
    {
        $q = $this->captureQueries(fn () => $this->repo->labelRowsFor('owners', ['O001', "O2' OR 1=1"]));
        $this->assertStringContainsString('select `r`.`owner_id` as `id`, `r`.`name` as `label`, `r`.`phone` as `detail`, '
            .'(select count(*) from `owners` as `s` where `s`.`user_id` = `r`.`user_id` and `s`.`name` = `r`.`name`) as `namesakes` '
            .'from `owners` as `r` where `r`.`user_id` = ? and `r`.`owner_id` in (?, ?)', $this->sqlOf($q));
        $this->assertSame([self::TENANT, 'O001', "O2' OR 1=1"], $this->bindingsOf($q));
    }

    public function test_parent_labels_join_the_parent_for_the_given_ids(): void
    {
        $q = $this->captureQueries(fn () => (new RecordRepository)->parentLabels('patients', 'owner_id', ['P001', "P2' OR 1=1"]));
        $this->assertStringContainsString('select `p`.`name` as label, `r`.`patient_id` as `id` '
            .'from `patients` as `r` left join `owners` as `p` on `p`.`owner_id` = `r`.`owner_id` and `p`.`user_id` = `r`.`user_id` '
            .'where `r`.`user_id` = ? and `r`.`patient_id` in (?, ?)', $this->sqlOf($q));
        $this->assertSame([self::TENANT, 'P001', "P2' OR 1=1"], $this->bindingsOf($q));
    }

    /**
     * Where the link keeps a name ('keeps_name'), the parent is left joined and
     * the kept name answers for one that has been deleted: a visit of a pet that
     * has gone is still named by the pet.
     */
    public function test_parent_labels_fall_back_to_the_name_the_row_kept(): void
    {
        $q = $this->captureQueries(fn () => (new RecordRepository)->parentLabels('clinical_history', 'patient_id', ['H001']));
        $this->assertStringContainsString('select COALESCE(`p`.`name`, `r`.`patient_name`) as label, `r`.`record_id` as `id` '
            .'from `clinical_history` as `r` left join `patients` as `p` '
            .'on `p`.`patient_id` = `r`.`patient_id` and `p`.`user_id` = `r`.`user_id`', $this->sqlOf($q));
        $this->assertSame([self::TENANT, 'H001'], $this->bindingsOf($q));
    }

    /**
     * The name of a record being deleted, onto the rows about to lose it: one
     * UPDATE per distinct name, every value bound, and the clinic's own rows
     * only.
     */
    public function test_keep_names_write_one_update_per_name(): void
    {
        $q = $this->captureQueries(fn () => $this->repo->keepNames('appointments', 'patient_id', 'patient_name',
            ['P001' => 'Λούνα — Μαρία', 'P002' => 'Λούνα — Μαρία', 'P003' => "Τσάρλι' OR 1=1"]));
        $this->assertCount(2, $q);
        $this->assertStringContainsString('update `appointments` set `patient_name` = ? '
            .'where `appointments`.`user_id` = ? and `patient_id` in (?, ?)', $this->sqlOf([$q[0]]));
        $this->assertSame(['Λούνα — Μαρία', self::TENANT, 'P001', 'P002'], $this->bindingsOf([$q[0]]));
        $this->assertSame(["Τσάρλι' OR 1=1", self::TENANT, 'P003'], $this->bindingsOf([$q[1]]));
    }

    /**
     * What the activity log calls a record [342]: its display, and the animal
     * it belongs to joined on the code **and** the clinic; the id bound.
     */
    public function test_a_record_is_named_with_its_animal(): void
    {
        $q = $this->captureQueries(fn () => (new RecordRepository)->nameOf('appointments', "A001' OR '1'='1"));
        $sql = $q[0]['query'];

        $this->assertStringContainsString('left join `patients` as `p` on `p`.`patient_id` = `r`.`patient_id` and `p`.`user_id` = `r`.`user_id`', $sql);
        $this->assertStringContainsString('`r`.`user_id` = ? and `r`.`appointment_id` = ?', $sql);
        $this->assertSame([self::TENANT, "A001' OR '1'='1"], $q[0]['bindings']);

        // A record that is nobody's has no animal to join.
        $q = $this->captureQueries(fn () => (new RecordRepository)->nameOf('rooms', 'W001'));
        $this->assertStringNotContainsString('patients', $q[0]['query']);
    }

    /** Which of these are still there: one query, the ids bound; none asked, none run. */
    public function test_which_records_are_still_there(): void
    {
        $q = $this->captureQueries(fn () => (new RecordRepository)->existing('patients', ['P001', "P002' OR 1=1"]));
        $this->assertStringContainsString('where `patients`.`user_id` = ? and `patient_id` in (?, ?)', $q[0]['query']);
        $this->assertSame([self::TENANT, 'P001', "P002' OR 1=1"], $q[0]['bindings']);

        $this->assertSame([], $this->captureQueries(fn () => (new RecordRepository)->existing('patients', [])));
    }
}
