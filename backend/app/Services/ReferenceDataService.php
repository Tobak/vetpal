<?php

namespace App\Services;

use App\Repositories\RecordRepository;

/**
 * A clinic's starting data: the predefined species and breeds, and its first room.
 *
 * Both are written **in the language the account was opened in** and never
 * translated again: they are the clinic's own records from then on, which it
 * renames like any other. A species and a breed keep their English name
 * beside it (`name_en`) whatever the language, for an import written in
 * English and for an English reader (Registry `display_en`).
 */
class ReferenceDataService
{
    /** The languages database/data/reference_data.php names everything in, in its column order. */
    public const LANGS = ['el', 'en', 'es', 'it'];

    public function __construct(private RecordRepository $records) {}

    /**
     * The predefined species and breeds, as the file has them.
     *
     * @return list<array{0: list<string>, 1: list<array<int, mixed>>}>
     */
    public static function data(): array
    {
        return require database_path('data/reference_data.php');
    }

    /** A name of the file's ([el, en, es, it, …]) in one language; English for a language it has not got. */
    public static function nameIn(array $names, string $lang): string
    {
        $column = array_search($lang, self::LANGS, true);

        return $names[$column === false ? 1 : $column];
    }

    /** Whether a clinic opened in this language starts with the breed: everybody's, or its country's own. */
    public static function startsWith(array $breed, string $lang): bool
    {
        return ! isset($breed[4]) || in_array($lang, $breed[4], true);
    }

    /**
     * Load what a new clinic starts with; false if it already had all of it.
     *
     * The two halves are asked apart on purpose: a clinic that already has
     * species may still have no room — every one opened before rooms existed
     * (see the 2026_11_02_000002 migration) — and an appointment can't be
     * booked without one.
     */
    public function seedIfEmpty(string $lang = 'el'): bool
    {
        $room = $this->seedRoomIfEmpty();

        return $this->seedSpeciesIfEmpty($lang) || $room;
    }

    /**
     * Load database/data/reference_data.php when the species table is empty,
     * named in $lang with the breeds a clinic of that language starts with;
     * false if skipped. Greek is what every clinic opened before the
     * languages were written got, and still what a seeder or a test gets.
     */
    public function seedSpeciesIfEmpty(string $lang = 'el'): bool
    {
        if ($this->records->count('species') > 0) {
            return false;
        }
        foreach (self::data() as [$names, $breeds]) {
            $speciesId = $this->records->insertWithNewId('species', ['name' => self::nameIn($names, $lang), 'name_en' => $names[1]]);
            foreach ($breeds as $breed) {
                if (self::startsWith($breed, $lang)) {
                    $this->records->insertWithNewId('breeds', ['species_id' => $speciesId, 'name' => self::nameIn($breed, $lang), 'name_en' => $breed[1]]);
                }
            }
        }

        return true;
    }

    /**
     * The one room every clinic starts with; false if it has one already.
     *
     * Named in the language the account was opened in and never translated
     * again: it is the clinic's own record, which it may rename to
     * «Χειρουργείο» like any other.
     */
    public function seedRoomIfEmpty(): bool
    {
        if ($this->records->count('rooms') > 0) {
            return false;
        }
        $this->records->insertWithNewId('rooms', ['name' => __('Room 1')]);

        return true;
    }
}
