<?php

namespace App\Services;

use App\Events\Acted;
use App\Repositories\ClinicInvitationRepository;
use App\Repositories\ForumRepository;
use App\Repositories\RecordRepository;
use App\Repositories\UserRepository;
use App\Support\Registry;
use App\Support\Tenant;

/**
 * **The quick start**: the card on a new clinic's dashboard that says what to
 * set up first, ticks each step off by itself from what the clinic has, and
 * offers three optional lists in the reader's language.
 *
 * A step is **done when its table has a row**, worked out per read and never
 * stored: a clinic that imports its patients has done «add an owner and a pet»
 * without ever pressing anything here, and one that deletes its only vet has
 * a step to do again.
 *
 * The lists (`KITS`) are the materials most practices keep, the services most
 * of them charge for (database/data/starter_data.php), and the species and
 * breeds the clinic was not opened with — the other countries' breeds, and
 * species added to the list since (database/data/reference_data.php). Each
 * is written in the language the page is in — the forum's rule, the page's
 * flag being the switch — and **adds only what is not there**: a name already
 * in the table, in any letters' case or accent, is left out, so pressing it
 * twice, or after typing some of it by hand, adds nothing twice. What is added
 * is ordinary records, renamed and deleted like any other.
 *
 * Written straight into the tables as the species of a new clinic are, not
 * through RecordService: nothing hangs off a material with no stock or a
 * service with no charge, and forty lines in the activity log would be one
 * act. It is logged once, as `starter_added`.
 */
class QuickStartService
{
    /** The optional lists, by the name their route takes. */
    public const KITS = ['materials', 'services', 'breeds'];

    /** The steps and the table whose first row ticks each one off. People is the clinic's colleagues instead. */
    public const STEPS = [
        'vets' => 'veterinarians',
        'patients' => 'patients',
        'appointments' => 'appointments',
        'visits' => 'clinical_history',
        'materials' => 'products',
        'services' => 'services',
    ];

    public function __construct(
        private RecordRepository $records,
        private UserRepository $users,
        private ClinicInvitationRepository $invitations,
        private ForumRepository $forum,
    ) {}

    /**
     * Which steps are done and how much each list would add now, in $lang;
     * the forum's by the person reading, the rest by the clinic.
     *
     * @return array{steps: array<string, bool>, kits: array<string, int>}
     */
    public function state(string $lang, int $personId): array
    {
        $steps = [];
        foreach (self::STEPS as $step => $table) {
            $steps[$step] = $this->records->count($table) > 0;
        }
        $clinic = Tenant::id();
        $steps['people'] = $this->users->peopleOf($clinic) !== [] || $this->invitations->pending($clinic) !== [];
        // Hello said: anything this person has written in the forum, in any board.
        $steps['forum'] = $this->forum->hasWritten($personId);

        $kits = [];
        foreach (self::KITS as $kit) {
            $kits[$kit] = count($this->missing($kit, $lang));
        }
        // No table of its own to count: done when the list has nothing left to add.
        $steps['breeds'] = $kits['breeds'] === 0;

        return ['steps' => $steps, 'kits' => $kits];
    }

    /** Add what the list has and the clinic has not, in $lang; how many records that was. */
    public function add(string $kit, string $lang): int
    {
        $rows = $this->records->transaction(function () use ($kit, $lang) {
            $rows = $this->missing($kit, $lang);
            $added = []; // a species written here, by its English name, for the breeds after it
            foreach ($rows as $row) {
                $table = $row['_table'] ?? self::tableOf($kit);
                $of = $row['_of'] ?? null;
                unset($row['_table'], $row['_of']);
                if ($of !== null) {
                    $row['species_id'] = $added[$of];
                }
                $id = $this->records->insertWithNewId($table, $row);
                if ($table === 'species') {
                    $added[$row['name_en']] = $id;
                }
            }

            return $rows;
        });
        if ($rows !== []) {
            Acted::dispatch('starter_added', self::tableOf($kit), detail: '+'.count($rows));
        }

        return count($rows);
    }

    public function hide(int $userId, bool $hidden): void
    {
        $this->users->setQuickStartHidden($userId, $hidden);
    }

    private static function tableOf(string $kit): string
    {
        return ['materials' => 'products', 'services' => 'services', 'breeds' => 'breeds'][$kit];
    }

    /**
     * The rows a list would add now: every one whose name the table has not
     * got yet, ready to insert.
     *
     * @return list<array<string, mixed>>
     */
    private function missing(string $kit, string $lang): array
    {
        if ($kit === 'breeds') {
            return $this->missingBreeds($lang);
        }
        $data = require database_path('data/starter_data.php');
        $have = self::folded(array_column($this->records->columnsById(self::tableOf($kit), ['name']), 'name'));
        $vat = $data['vat'][$lang] ?? Registry::get(self::tableOf($kit))['fields']['vat_rate']['default'];
        $rows = [];
        foreach ($data[$kit] as $item) {
            $names = $kit === 'materials' ? $item[3] : $item;
            $name = ReferenceDataService::nameIn($names, $lang);
            if (isset($have[RecordService::fold($name)])) {
                continue;
            }
            $have[RecordService::fold($name)] = true; // two of the list's own named alike in one language
            $rows[] = $kit === 'materials'
                ? ['name' => $name, 'category' => $item[0], 'unit' => ReferenceDataService::nameIn($data['units'][$item[1]], $lang),
                    'antimicrobial' => $item[2], 'vat_rate' => $vat]
                : ['name' => $name, 'price' => '0.00', 'vat_rate' => $vat];
        }

        return $rows;
    }

    /**
     * The predefined species and breeds the clinic has not got: the other
     * countries' breeds, any of everybody's it never had or deleted, and the
     * species added to the list since it was opened [460] — each with its
     * breeds, the species first. A species is the clinic's when its English
     * name, or its name, is one the file gives it in any language.
     *
     * A species row carries `_table`, and a breed of a species not written yet
     * `_of` (that species' English name) in place of its id: add() reads both
     * and drops them before the insert.
     *
     * @return list<array<string, mixed>>
     */
    private function missingBreeds(string $lang): array
    {
        $species = $this->records->columnsById('species', ['name', 'name_en']);
        $breeds = $this->records->columnsById('breeds', ['species_id', 'name', 'name_en']);
        $rows = [];
        foreach (ReferenceDataService::data() as [$names, $list]) {
            $speciesId = self::speciesFor($species, $names);
            if ($speciesId === null) {
                $rows[] = ['_table' => 'species', 'name' => ReferenceDataService::nameIn($names, $lang), 'name_en' => $names[1]];
                foreach ($list as $breed) {
                    $rows[] = ['_of' => $names[1], 'name' => ReferenceDataService::nameIn($breed, $lang), 'name_en' => $breed[1]];
                }

                continue;
            }
            $have = [];
            foreach ($breeds as $breed) {
                if ($breed['species_id'] === $speciesId) {
                    $have += self::folded([(string) $breed['name'], (string) $breed['name_en']]);
                }
            }
            foreach ($list as $breed) {
                if (array_intersect_key(self::folded(array_slice($breed, 0, 4)), $have) !== []) {
                    continue;
                }
                $rows[] = ['species_id' => $speciesId, 'name' => ReferenceDataService::nameIn($breed, $lang), 'name_en' => $breed[1]];
            }
        }

        return $rows;
    }

    /** The clinic's species the file's $names are, if it has it. */
    private static function speciesFor(array $species, array $names): ?string
    {
        $known = self::folded($names);
        foreach ($species as $id => $row) {
            if (array_intersect_key(self::folded([(string) $row['name'], (string) $row['name_en']]), $known) !== []) {
                return (string) $id;
            }
        }

        return null;
    }

    /**
     * Names as a set, compared the way the import compares them: case and accents ignored.
     *
     * @param  array<int, mixed>  $names
     * @return array<string, true>
     */
    private static function folded(array $names): array
    {
        $set = [];
        foreach ($names as $name) {
            $name = trim((string) $name);
            if ($name !== '') {
                $set[RecordService::fold($name)] = true;
            }
        }

        return $set;
    }
}
