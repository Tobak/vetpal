<?php

namespace App\Repositories\Concerns;

use App\Support\Registry;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/**
 * **What an animal is, named for whoever is reading** [294]: the species and
 * the breed of a patient, as two columns of a query that has already joined
 * them.
 *
 * A species and a breed carry an English name beside the stored one
 * (`database/data/reference_data.php`, Registry `display_en`), so a clinic or
 * an owner reading the app in English is shown «Dog» where the row says
 * «Σκύλος» — and the stored name where that row has no English one, a species
 * a clinic added itself having none. `Registry::nameSql` is the rule; this is
 * the one place the three documents and the portal take it from, so a printed
 * history, a prescription, a statement and an owner's page cannot come to
 * disagree about what an animal is.
 *
 * The query stays **exactly** the query it was for a reader of any other
 * language: `Registry::englishName` is null then, and the columns are the
 * plain ones they always were.
 */
trait NamesSpecies
{
    /**
     * The species and breed columns, for the aliases the query joined them on.
     *
     * @return array<int, string|Expression>
     */
    protected static function speciesAndBreed(string $species = 's', string $breed = 'b'): array
    {
        return [self::nameOf('species', $species, 'species'), self::nameOf('breeds', $breed, 'breed')];
    }

    /** One of them: a plain column, or the rule in SQL where the language changes it. */
    private static function nameOf(string $table, string $alias, string $as): string|Expression
    {
        return Registry::englishName($table) === null
            ? $alias.'.'.Registry::get($table)['display'].' as '.$as
            : DB::raw(Registry::nameSql($table, $alias).' as `'.$as.'`');
    }
}
