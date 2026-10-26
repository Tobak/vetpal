<?php

namespace Tests\Unit\Support;

use App\Support\Registry;
use Tests\TestCase;

class RegistryTest extends TestCase
{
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
            $this->assertMatchesRegularExpression('/^[A-Z]$/', $m['prefix'], $table);
            $prefixes[] = $m['prefix'];
        }
        $this->assertSame($prefixes, array_unique($prefixes), 'ID prefixes must be unique');
    }

    public function test_children_lists_the_tables_pointing_here(): void
    {
        $this->assertSame(['appointments' => 'patient_id', 'clinical_history' => 'patient_id', 'reminders' => 'patient_id', 'medications' => 'patient_id'], Registry::children('patients'));
        $this->assertSame(['breeds' => 'species_id', 'patients' => 'species_id'], Registry::children('species'));
        $this->assertSame(['medications' => 'record_id', 'stock_usage' => 'record_id'], Registry::children('clinical_history'));
        $this->assertSame(['stock_batches' => 'product_id', 'stock_usage' => 'product_id'], Registry::children('products'));
        $this->assertSame([], Registry::children('stock_usage'));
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

    public function test_check_identifiers_accepts_the_registry(): void
    {
        Registry::checkIdentifiers();
        $this->addToAssertionCount(1); // would throw LogicException on an unsafe name
    }
}
