<?php

namespace Tests\Unit\Support;

use App\Repositories\NotifyRepository;
use App\Support\Registry;
use App\Support\Tenant;
use Tests\Concerns\ReadsDictionaries;
use Tests\TestCase;

class RegistryTest extends TestCase
{
    use ReadsDictionaries;

    public function test_get_returns_a_table_or_null(): void
    {
        $this->assertSame('patient_id', Registry::get('patients')['pk']);
        $this->assertSame('P', Registry::get('patients')['prefix']);
        $this->assertNull(Registry::get('users'));
        $this->assertNull(Registry::get('nope'));
    }

    public function test_tables_are_listed_parents_first(): void
    {
        $order = array_keys(Registry::TABLES);
        foreach (Registry::TABLES as $table => $m) {
            foreach ($m['fields'] as $f) {
                if ($f['type'] === 'fk') {
                    $this->assertLessThan(array_search($table, $order), array_search($f['ref'], $order), "$table depends on {$f['ref']}");
                }
            }
        }
    }

    public function test_every_table_has_a_prefix_and_its_key_and_display_are_fields(): void
    {
        $prefixes = [];
        foreach (Registry::TABLES as $table => $m) {
            $this->assertArrayHasKey($m['pk'], $m['fields'], $table);
            $this->assertArrayHasKey($m['display'], $m['fields'], $table);
            // A 'detail' tells namesakes apart in a dropdown and 'detail_always'
            // puts it on every option, so there has to be one to put there.
            if (isset($m['detail'])) {
                $this->assertArrayHasKey($m['detail'], $m['fields'], $table);
            }
            $this->assertTrue(! isset($m['detail_always']) || isset($m['detail']), "$table: detail_always without a detail");
            $this->assertMatchesRegularExpression('/^[A-Z]$/', $m['prefix'], $table);
            $prefixes[] = $m['prefix'];
        }
        $this->assertSame($prefixes, array_unique($prefixes), 'ID prefixes must be unique');
    }

    public function test_children_lists_the_tables_pointing_here(): void
    {
        // An appointment request is among them: what the owner asked for is read
        // on the animal's own card, beside what they were given.
        $this->assertSame(['appointments' => 'patient_id', 'appointment_requests' => 'patient_id',
            'clinical_history' => 'patient_id', 'hospitalizations' => 'patient_id', 'reminders' => 'patient_id',
            'medications' => 'patient_id', 'prescriptions' => 'patient_id'], Registry::children('patients'));
        $this->assertSame(['breeds' => 'species_id', 'patients' => 'species_id'], Registry::children('species'));
        // A stay belongs to a visit as well: that is where its money and its
        // materials are, this table having none of its own.
        $this->assertSame(['hospitalizations' => 'record_id', 'medications' => 'record_id', 'stock_usage' => 'record_id',
            'charges' => 'record_id', 'ledger_entries' => 'record_id', 'prescriptions' => 'record_id'], Registry::children('clinical_history'));
        // The ward: the cages hold stays, and a stay holds its own sheet.
        $this->assertSame(['hospitalizations' => 'cage_id'], Registry::children('cages'));
        $this->assertSame(['hospital_entries' => 'stay_id'], Registry::children('hospitalizations'));
        $this->assertSame([], Registry::children('hospital_entries'));
        $this->assertSame(['stock_batches' => 'product_id', 'stock_usage' => 'product_id',
            'prescription_items' => 'product_id'], Registry::children('products'));
        // A prescribed medicine may have been written into what the animal takes
        // at home, and the row remembers which medication it made.
        $this->assertSame(['prescription_items' => 'medication_id'], Registry::children('medications'));
        $this->assertSame(['prescription_items' => 'prescription_id'], Registry::children('prescriptions'));
        $this->assertSame([], Registry::children('stock_usage'));
        // The books: an owner's account hangs off them, and an entry's payments off it.
        // A charge belongs to the visit or appointment it was run up on, not to the
        // entry, which is the rollup of them — as products.stock is of its uses.
        // And what they ordered from the portal, which is theirs and not one animal's.
        $this->assertSame(['patients' => 'owner_id', 'ledger_entries' => 'owner_id', 'product_orders' => 'owner_id'], Registry::children('owners'));
        // And the portal order an entry was written for, read from the entry's card.
        $this->assertSame(['payments' => 'entry_id', 'product_orders' => 'entry_id'], Registry::children('ledger_entries'));
    }

    /**
     * The «Related» column of a list: every child a table names has to be one
     * it really has, or the column would link to nothing and the server would
     * count a table that is not there. And the lists of **events** carry no
     * such column at all — an appointment, a visit, a prescription, a
     * medication and an entry of the books are each one thing that happened,
     * read on their own card.
     */
    public function test_related_names_children_the_table_really_has(): void
    {
        // tables(), not TABLES: read as the literal, PHPStan proves every
        // check below true of today's entries — and they are for tomorrow's.
        foreach (Registry::tables() as $table => $m) {
            $related = $m['related'] ?? true;
            $this->assertTrue(is_bool($related) || is_array($related), "$table: related is a flag or a list");
            foreach (is_array($related) ? $related : [] as $child) {
                $this->assertArrayHasKey($child, Registry::children($table), "$table: related names $child, which is no child of it");
            }
            $this->assertSame(is_array($related) ? array_values($related) : [],
                array_keys(is_array($related) ? Registry::relatedChildren($table) : []), "$table: the order it named them in");
        }

        $this->assertSame(['patients' => 'owner_id'], Registry::relatedChildren('owners'));
        $this->assertSame([], Registry::relatedChildren('patients'));
        $this->assertSame(['appointments' => 'veterinarian_id'], Registry::relatedChildren('veterinarians'));
        $this->assertSame(['appointments' => 'room_id'], Registry::relatedChildren('rooms')); // every child: no flag at all
        $this->assertSame(['stock_batches' => 'product_id'], Registry::relatedChildren('products'));
        $this->assertSame(['stock_usage' => 'batch_id'], Registry::relatedChildren('stock_batches'));

        $none = array_keys(array_filter(Registry::TABLES, fn (array $m) => ($m['related'] ?? true) === false));
        $this->assertSame(['patients', 'cages', 'appointments', 'appointment_requests', 'clinical_history',
            'hospitalizations', 'medications', 'services', 'ledger_entries', 'product_orders', 'prescriptions'], $none);
    }

    /**
     * The rail's own rows, in the rail's own order [241]: the main menu is
     * built from this file (`app.html` draws `meta.names(false)` and skips
     * what carries `'menu' => false`), so a table's **place** in the menu is
     * where it stands in `TABLES` and nothing else — which is a thing to be
     * able to read off a test rather than off a screenshot.
     *
     * `reminders` is the one of them the rail draws above the separator, with
     * the calendar, because what a pet is due belongs with the diary.
     */
    public function test_the_main_menu_is_these_tables_in_this_order(): void
    {
        $menu = array_keys(array_filter(Registry::TABLES, fn (array $m) => ($m['group'] ?? null) === null
            && empty($m['lookup']) && ($m['menu'] ?? true) !== false));

        // Hospitalizations sits under the owners' waiting asks [241]: a ward is
        // read whole on the dashboard for **now**, and from here for any other
        // day — which is what taking it out of the menu [232] had left nowhere.
        // And the owners' orders from the portal, with their counter (the browser
        // draws them under the appointment requests, app.ts's mainTables).
        $this->assertSame(['owners', 'patients', 'appointment_requests', 'hospitalizations', 'reminders', 'product_orders'], $menu);
    }

    /**
     * A table whose owner can be told about its rows names what the notify
     * side calls them, and that name points back at this very table — the two
     * maps are the only bridge between the Registry and NotifyRepository, so
     * neither may name a thing the other doesn't know. 'off' and 'retell' are
     * rules over this table's own fields, as every other Registry rule is.
     */
    /**
     * A table's validator refuses a row; its warner only has something to say
     * about one that was saved. Neither is an interface — the Registry names a
     * class and the service resolves it — so this is what keeps the two
     * contracts honest, and what fails loudly the day a third table wants one.
     */
    public function test_every_validator_and_warner_answers_its_own_question(): void
    {
        foreach (Registry::tables() as $table => $m) {
            if (isset($m['validator'])) {
                $this->assertTrue(method_exists($m['validator'], 'rowErrors'), "$table: {$m['validator']}");
            }
            if (isset($m['warner'])) {
                $this->assertTrue(method_exists($m['warner'], 'rowWarnings'), "$table: {$m['warner']}");
            }
            // And a describer says what its rows are called, for the reader in
            // front of them: a stored word can only be one language's.
            if (isset($m['describer'])) {
                $this->assertTrue(method_exists($m['describer'], 'descriptions'), "$table: {$m['describer']}");
            }
        }
        // The three: a room booked twice over is said and never refused, and so
        // is a cage that already holds an animal — and so is how long a
        // prescription is good for, which the clinic never typed.
        $this->assertSame(['appointments', 'hospitalizations', 'prescriptions'],
            array_keys(array_filter(Registry::TABLES, fn (array $m) => isset($m['warner']))));
        $this->assertSame(['ledger_entries'], array_keys(array_filter(Registry::TABLES, fn (array $m) => isset($m['describer']))));
    }

    /** A list whose first record is never deleted says so with the words it is refused in. */
    public function test_a_table_that_keeps_its_first_record_explains_itself(): void
    {
        $keeping = array_filter(Registry::TABLES, fn (array $m) => isset($m['keep_first']));
        $this->assertSame(['rooms'], array_keys($keeping));
        foreach ($keeping as $table => $m) {
            $this->assertNotSame('', trim($m['keep_first']['message']), $table);
        }
        // Why it may not run out: something required points at it.
        $required = [];
        foreach (Registry::TABLES as $m) {
            foreach ($m['fields'] as $f) {
                if (! empty($f['required']) && isset($keeping[$f['ref'] ?? ''])) {
                    $required[] = $f['ref'];
                }
            }
        }
        $this->assertSame(['rooms'], array_values(array_unique($required)));
    }

    /** A link that fills itself in points at a table whose first record is there for good. */
    public function test_a_default_first_link_points_at_a_table_that_keeps_its_first(): void
    {
        $found = [];
        foreach (Registry::TABLES as $table => $m) {
            foreach ($m['fields'] as $column => $f) {
                if (empty($f['default_first'])) {
                    continue;
                }
                $found[] = "$table.$column";
                $this->assertSame('fk', $f['type'], "$table.$column");
                $this->assertArrayHasKey('keep_first', Registry::get($f['ref']), "$table.$column");
            }
        }
        $this->assertSame(['appointments.room_id'], $found);
    }

    /**
     * A list's order has to be one of its own columns — it is what the reader
     * is shown the list sorted by, now that no list draws the code.
     */
    public function test_a_tables_own_order_is_a_column_it_draws(): void
    {
        $ordered = [];
        foreach (Registry::TABLES as $table => $m) {
            if (! isset($m['order'])) {
                continue;
            }
            [$column, $dir] = $m['order'];
            $ordered[] = $table;
            $this->assertArrayHasKey($column, $m['fields'], "order of $table");
            $this->assertNotSame(false, $m['fields'][$column]['list'] ?? null, "$table is ordered by a column it hides: $column");
            $this->assertContains($dir, ['asc', 'desc'], "order of $table");
        }
        // The lists nobody opens from the menu keep their code order — which for
        // a prescription's medicines is the order they were written in.
        $this->assertSame(['stock_usage', 'charges', 'prescription_items'],
            array_values(array_diff(array_keys(Registry::TABLES), $ordered)));
    }

    /**
     * A computed column is written by the browser out of fields of the row —
     * so the fields have to be there, and the column it follows as well, or it
     * is drawn at the end of a list nobody meant to put it at the end of.
     */
    /**
     * A table whose list is drawn **in two** [244] — a work queue above, what
     * has been answered below — says so with a column of its own and one of
     * that column's codes. It has to be an enum, because the lower list is
     * every **other** code of it (the browser works that out of the options
     * `/api/meta` hands over), and it has to have another one, or the list
     * below the queue would be asked for nothing at all.
     */
    public function test_a_queue_names_an_enum_of_its_own_table(): void
    {
        // Through the typed accessor: a field any queued table may or may not
        // have is the question, not the one shape PHPStan reads off the constant.
        $queued = array_filter(Registry::tables(), fn (array $m) => isset($m['queue']));
        // A request from an owner is the one record somebody outside the clinic
        // writes, which is what makes its list a queue as well as a record; a
        // ward is the other kind [282] — work in hand above, what happened
        // below — and the two are the only lists in the app read in halves.
        // An order from the portal is the second thing an owner writes, read the requests' way.
        $this->assertSame(['appointment_requests', 'hospitalizations', 'product_orders'], array_keys($queued));
        foreach ($queued as $table => $m) {
            $column = $m['queue']['column'];
            $this->assertArrayHasKey($column, $m['fields'], "queue of $table");
            $this->assertSame('enum', $m['fields'][$column]['type'], "queue of $table");
            // And drawn as a column: hidden, the three codes of the lower list
            // would be in it with nothing to tell them apart. Asked of every
            // field of the table at once, so the question is about the
            // metadata and not about the one shape this table happens to have.
            $hidden = array_keys(array_filter($m['fields'], fn (array $f) => ($f['list'] ?? null) === false));
            $this->assertNotContains($column, $hidden, "$table is queued by a column it hides");
            $options = $m['fields'][$column]['options'];
            $this->assertArrayHasKey($m['queue']['value'], $options, "queue of $table");
            $this->assertGreaterThan(1, count($options), "queue of $table has nothing to put below it");
            // The lower half is headed by a word of the table's own ('rest'),
            // the upper by the status's: what is under a queue of asks has been
            // «Answered» and what is under a ward is «Finished», and no single
            // code of the column could stand for the three that are down there.
            $this->assertNotSame('', trim($m['queue']['rest']), "queue of $table");
            // And the halves are ordered by a date: the lower one is read
            // newest first (pages/list-page.ts's restSort), which is a question
            // only a day can be asked.
            $this->assertContains($m['fields'][$m['order'][0]]['type'], ['date', 'datetime'], "queue of $table");
            // An overdue section is read by a day: a date column of the table's own.
            if (isset($m['queue']['overdue'])) {
                $this->assertSame('date', $m['fields'][$m['queue']['overdue']['column']]['type'] ?? null, "overdue of $table");
            }
        }
    }

    public function test_a_computed_column_is_made_of_fields_of_its_own_table(): void
    {
        $found = [];
        foreach (Registry::TABLES as $table => $m) {
            foreach ($m['computed'] ?? [] as $name => $c) {
                $found[] = "$table.$name";
                $this->assertArrayNotHasKey($name, $m['fields'], "$table.$name is a column of the table, not a computed one");
                $this->assertNotSame('', trim($c['label']), "$table.$name");
                $this->assertArrayHasKey($c['after'], $m['fields'], "$table.$name follows a field that is not there");
                foreach ($c['from'] as $field) {
                    $this->assertArrayHasKey($field, $m['fields'], "$table.$name is made of $field");
                }
            }
        }
        // The only one so far: a reminder's three intervals said as «every 3 months».
        $this->assertSame(['reminders.repeat'], $found);
    }

    public function test_a_notifiable_table_and_the_notify_map_agree(): void
    {
        $notifiable = array_filter(Registry::TABLES, fn (array $m) => isset($m['notify']));
        $this->assertSame(['appointments'], array_keys($notifiable));
        foreach ($notifiable as $table => $m) {
            $this->assertArrayHasKey($m['notify']['about'], NotifyRepository::ABOUT, $table);
            $this->assertSame($table, NotifyRepository::ABOUT[$m['notify']['about']][0]);
            // The field holding the time the owner is told of, as both sides see it.
            $this->assertSame(NotifyRepository::ABOUT[$m['notify']['about']][2], $m['notify']['due'], $table);
            $this->assertArrayHasKey($m['notify']['due'], $m['fields'], $table);
            foreach ($m['notify']['off'] as $field => $value) {
                $this->assertArrayHasKey($field, $m['fields'], $table);
                $this->assertArrayHasKey($value, $m['fields'][$field]['options'], "$table.$field");
            }
            // A table the owner is told about says which of its fields make
            // "they were told" untrue once saved differently (ForgetNotified).
            $this->assertArrayHasKey('retell', $m['notify'], $table);
            foreach ($m['notify']['retell'] as $field) {
                $this->assertArrayHasKey($field, $m['fields'], $table);
            }
        }
    }

    public function test_field_label_names_linked_columns_after_the_record_and_is_translated(): void
    {
        app()->setLocale('en');
        $this->assertSame('Owner', Registry::fieldLabel('patients', 'owner_id'));
        $this->assertSame('Date Of Birth', Registry::fieldLabel('patients', 'date_of_birth'));
        $this->assertSame('Name', Registry::fieldLabel('species', 'name'));
        $this->assertSame('Name (English)', Registry::fieldLabel('species', 'name_en'));
        $this->assertSame('Patient Id', Registry::fieldLabel('patients', 'patient_id'));

        app()->setLocale('el');
        $this->assertSame('Ιδιοκτήτης', Registry::fieldLabel('patients', 'owner_id'));
        $this->assertSame('Ημερομηνία γέννησης', Registry::fieldLabel('patients', 'date_of_birth'));
    }

    public function test_table_labels_singulars_and_table_specific_translations(): void
    {
        app()->setLocale('el');
        $this->assertSame('Ασθενείς', Registry::tableLabel('patients'));
        $this->assertSame('Είδη', Registry::tableLabel('species'));  // 'table:Species' — the list
        $this->assertSame('Είδος', Registry::singular('species'));    // one record
        app()->setLocale('en');
        $this->assertSame('Vets', Registry::tableLabel('veterinarians'));
        $this->assertSame('Vet', Registry::singular('veterinarians'));
    }

    public function test_enum_label_translates_known_codes_and_passes_unknown_through(): void
    {
        $status = Registry::get('appointments')['fields']['status'];
        app()->setLocale('el');
        $this->assertSame('Ολοκληρώθηκε', Registry::enumLabel($status, 'completed'));
        $this->assertSame('weird', Registry::enumLabel($status, 'weird'));
        app()->setLocale('en');
        $this->assertSame('No-show', Registry::enumLabel($status, 'no_show'));
    }

    public function test_every_registry_string_is_in_the_browsers_dictionaries(): void
    {
        // /api/meta hands the browser the Registry in English, so every label,
        // hint and option a form or a list draws is translated by
        // frontend/src/app/core/lang-{el,es,it}.ts — not by backend/lang/*.json,
        // which only covers what the server itself says. The two halves are
        // written by hand and apart, and the books' forms came out in English
        // because the metadata strings went into one and not the other.
        app()->setLocale('en');
        $want = [];
        foreach (Registry::TABLES as $table => $m) {
            $want[$m['singular']] = $table;
            $want['New '.$m['singular']] = $table;    // the heading of a new record's card
            $want['Edit '.$m['singular']] = $table;
            // core/record-delete.ts builds the dialog's title from the singular
            // itself (`Delete the ${singular.toLowerCase()} «%s»?`), so the
            // string a table is deleted by is a key of its own in every
            // language — and one the books' four tables came out without.
            $want['Delete the '.strtolower($m['singular']).' «%s»?'] = $table;
            // A computed column's title is a string of the metadata like any field
            // label, and the only one that is not inside 'fields': left out here, a
            // Greek clinic would read «Repeat» at the head of its reminders.
            foreach ($m['computed'] ?? [] as $c) {
                $want[$c['label']] = $table;
            }
            // The title of the column saying what is in a record **now** (the
            // 'occupant' on the cages) is a string of the metadata in the same
            // way, and in no 'fields' either.
            if (isset($m['occupant'])) {
                $want[$m['occupant']['label']] = $table;
            }
            // The heading over the lower half of a list drawn in two (the
            // 'queue' 'rest'): the upper one is an option of the column and so
            // is compared with the rest of them below, this one is the table's
            // own word and is in no 'fields' either.
            if (isset($m['queue'])) {
                $want[$m['queue']['rest']] = $table;
                // And the heading of the overdue section of the upper half.
                if (isset($m['queue']['overdue'])) {
                    $want[$m['queue']['overdue']['label']] = $table;
                }
            }
            foreach ($m['fields'] as $col => $f) {
                $want[Registry::fieldLabel($table, $col)] = $table;
                if (isset($f['hint'])) {
                    $want[$f['hint']] = $table;
                }
                // A 'section' is the folding headline a card draws over the
                // fields that carry it (pages/edit-page.html: i18n.t(g.section)),
                // so it is a string of the metadata like any label — and the one
                // kind that was not compared here, which is how the
                // hospitalizations' «Discharge» stood in English on a Greek card.
                if (isset($f['section'])) {
                    $want[$f['section']] = $table;
                }
                foreach ($f['options'] ?? [] as $option) {
                    $want[$option] = $table;
                }
            }
        }

        foreach (['el', 'es', 'it'] as $lang) {
            $keys = $this->dictionary($lang);
            $missing = [];
            foreach ($want as $string => $table) {
                if (! isset($keys[$string])) {
                    $missing[] = "$table: $string";
                }
            }
            // A list is headed by 'table:Label' where one table's plural differs
            // from another's (Species), else by the label itself.
            foreach (Registry::TABLES as $table => $m) {
                if (! isset($keys[$m['label']]) && ! isset($keys['table:'.$m['label']])) {
                    $missing[] = "$table: {$m['label']}";
                }
            }
            $this->assertSame([], $missing, "lang-$lang.ts is missing ".count($missing).' Registry strings');
        }
    }

    /**
     * And every Registry string the **server itself** prints is in its own
     * dictionaries [250].
     *
     * The division is real — /api/meta hands the metadata over in English and
     * the browser translates it — but the server does not only hand it over:
     * it **refuses** with it. Every refusal out of RecordService names the
     * field it is about (`:field`, from Registry::fieldLabel) and an enum's
     * names the choices (Registry::enumLabel), so a label missing from
     * backend/lang/el.json came back at a Greek clinic as English in the
     * middle of its own sentence: «Κατάσταση: η τιμή «scheduled» δεν είναι μία
     * από: In hospital, Εξιτήριο, Died, Referred on» — three of the four
     * choices untranslated, which is how this was found.
     *
     * Labels and options only: what the server prints of the metadata, not the
     * hints and sections that a card draws and the browser alone translates.
     */
    public function test_every_registry_string_the_server_prints_is_in_its_own_dictionaries(): void
    {
        app()->setLocale('en');
        $want = [];
        foreach (Registry::TABLES as $table => $m) {
            // A list's heading and a record's own name, both of which the
            // server says back when it has saved or deleted one.
            $want[$m['label']] = $table;
            $want[$m['singular']] = $table;
            foreach ($m['fields'] as $col => $f) {
                $want[Registry::fieldLabel($table, $col)] = $table;
                foreach ($f['options'] ?? [] as $option) {
                    $want[$option] = $table;
                }
            }
        }

        foreach (['el', 'es', 'it'] as $lang) {
            $file = lang_path("$lang.json");
            $this->assertFileExists($file);
            $keys = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $missing = [];
            foreach ($want as $string => $table) {
                if (! isset($keys[$string]) && ! isset($keys["table:$string"])) {
                    $missing[] = "$table: $string";
                }
            }
            $this->assertSame([], $missing, "lang/$lang.json is missing ".count($missing).' Registry strings the server prints');
        }
    }

    public function test_check_identifiers_accepts_the_registry(): void
    {
        Registry::checkIdentifiers();
        $this->addToAssertionCount(1); // would throw LogicException on an unsafe name
    }

    /**
     * The column a row keeps a deleted record's name in is derived from the link
     * itself, so no table spells it out and it is as safe an identifier as the
     * field is — and only the links that say 'keeps_name' have one.
     */
    public function test_kept_names_are_the_links_own_columns(): void
    {
        $this->assertSame(['patient_id' => 'patient_name', 'veterinarian_id' => 'veterinarian_name', 'room_id' => 'room_name'],
            Registry::keptNames('appointments'));
        $this->assertSame(['record_id' => 'record_name', 'appointment_id' => 'appointment_name', 'service_id' => 'service_name'],
            Registry::keptNames('charges'));
        // Only the four tables that outlive everything they point at keep names: a
        // reminder's vet, a file's visit and an entry's owner are cleared as before,
        // their rows being read for something else entirely. Nor does a table outside
        // the Registry keep anything.
        $this->assertSame([], Registry::keptNames('reminders'));
        $this->assertSame([], Registry::keptNames('ledger_entries'));
        $this->assertSame([], Registry::keptNames('attachments'));
        $this->assertSame('batch_name', Registry::keptName('batch_id'));
    }

    /** Every link that keeps a name is one the database clears, or the name would never be read. */
    public function test_a_link_that_keeps_a_name_is_one_the_database_clears(): void
    {
        foreach (Registry::tables() as $table => $m) {
            foreach (Registry::keptNames($table) as $column => $name) {
                $this->assertSame('set null', $m['fields'][$column]['on_delete'] ?? 'cascade', "$table.$column");
                $this->assertArrayHasKey($column, Tenant::CLEARED_LINKS[$table] ?? [], "$table.$column");
            }
        }
    }
}
