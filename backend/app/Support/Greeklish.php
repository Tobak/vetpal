<?php

namespace App\Support;

/**
 * Greeklish — Greek written on an English keyboard: «louna» is Λούνα,
 * «papadopoulou» is Παπαδοπούλου, «thiliko» is Θηλυκό.
 *
 * A clinic's records are in Greek and the keyboard is in whatever layout the
 * last thing left it in, so half of what is typed into a search box is Latin
 * letters — and the answer, until this, was nothing at all: the animal is
 * there, the word is right, and `LIKE '%louna%'` has never seen a Greek
 * letter in its life. Nobody mistypes on purpose; they type the name of the
 * animal whose owner is on the phone.
 *
 * What this makes is a **pattern** and not a translation. One Latin letter can
 * be several Greek ones (`o` is ο or ω, `i` is ι, η, υ, ει or οι) and one
 * Greek sound several Latin ones (`b` is β or μπ, `th` is θ), so there is no
 * single Greek word to go looking for — there is a shape, and the shape is a
 * regular expression the database matches with REGEXP beside the LIKE it does
 * already. It only ever **adds** rows: the pattern is OR-ed with the search
 * that was there (`RecordService::searchCriteria`), so nothing that used to be
 * found stops being found, and a clinic that types Greek never meets this at
 * all — a query with a Greek letter in it is not translated.
 *
 * Two things about REGEXP decide how the pattern is written:
 *   it folds case on its own (under the app's `utf8mb4_unicode_ci`, 'ΛΟΥΝΑ'
 *     matches 'λουνα'), so capitals are not spelled out;
 *   it does **not** fold accents, where LIKE does — 'Λούνα' REGEXP 'λουνα' is
 *     false, because a regular expression compares letters and not the weights
 *     a collation sorts by. So every accented form is in the pattern itself,
 *     which is what CLASSES is for: `ο` is written `[οό]`, and the final sigma
 *     rides along with it (`σ` is `[σς]`).
 *
 * The same table is in the browser (`core/greeklish.ts`), where a dropdown
 * filters its own options as you type. There it matches text that `fold()` has
 * already lowercased and stripped of accents, so only the alternatives are
 * shared and the classes are not needed — the two halves have to be changed
 * together, as the two `fold()`s do.
 *
 * What it does not do: Greek typed for a record kept in Latin letters («Ρόκι»
 * for 'Rocky'). That is the mirror of this and a clinic's records are Greek,
 * so it is not written until somebody wants it.
 */
final class Greeklish
{
    /**
     * At least this many Latin letters before anything is translated: a single
     * `i` is ι, η, υ, ει or οι — a pattern matching most of a clinic, which is
     * not an answer to a question anybody asked.
     */
    public const MIN_LETTERS = 2;

    /**
     * Past this many characters nothing is translated. A pattern is one group
     * per letter, so a long one is long work for the database, and nobody
     * looks a pet up by forty letters of its name.
     */
    public const MAX_LENGTH = 40;

    /**
     * The Greek letters that are written more than one way, for REGEXP, which
     * compares letters and not what a collation makes of them: the accented
     * forms of each vowel, the two sigmas, and the dieresis a name carries
     * («Μαϊκ», «Χαΐδω»). Every other Greek letter stands for itself.
     */
    private const CLASSES = [
        'α' => '[αά]',
        'ε' => '[εέ]',
        'η' => '[ηή]',
        'ι' => '[ιίϊΐ]',
        'ο' => '[οό]',
        'υ' => '[υύϋΰ]',
        'ω' => '[ωώ]',
        'σ' => '[σς]',
    ];

    /**
     * What one Latin letter can be in Greek. Several of them are a Greek pair
     * on their own — `b` is μπ as often as β, `d` is ντ — which is why this is
     * a list of **strings** and not of letters.
     *
     * The letters not in Greek at all are here for what they are typed for:
     * `c` for κ or σ, `q` for κ, `w` for ω, `y` for the υ of «Υγεία», the ι of
     * «Υιός» and the γ of «Γιάννης».
     */
    private const LETTERS = [
        'a' => ['α'],
        'b' => ['β', 'μπ'],
        'c' => ['κ', 'σ'],
        'd' => ['δ', 'ντ'],
        'e' => ['ε', 'αι'],
        'f' => ['φ'],
        'g' => ['γ', 'γκ', 'γγ'],
        'h' => ['η', 'χ'],
        'i' => ['ι', 'η', 'υ', 'ει', 'οι'],
        'j' => ['τζ'],
        'k' => ['κ'],
        'l' => ['λ'],
        'm' => ['μ'],
        'n' => ['ν'],
        'o' => ['ο', 'ω'],
        'p' => ['π'],
        'q' => ['κ'],
        'r' => ['ρ'],
        's' => ['σ'],
        't' => ['τ'],
        'u' => ['υ', 'ου'],
        'v' => ['β'],
        'w' => ['ω', 'ο'],
        'x' => ['ξ', 'χ'],
        'y' => ['υ', 'ι', 'γ', 'η'],
        'z' => ['ζ'],
    ];

    /**
     * The Latin pairs whose Greek is **not** their two letters' Greek one
     * after the other: `th` is θ and not τ+η, `ps` is ψ, `av` is the αυ of
     * «Σταύρος» and `ef` the ευ of «Ελευθερία» (a υ read as an f or a v is the
     * one place Greeklish writes a letter for a sound and not for a letter).
     *
     * The pairs that *are* their letters one after the other — `mp` for μπ,
     * `nt` for ντ, `ou` for ου, `ts` for τσ — are deliberately **not** here:
     * they come out right from LETTERS alone, and a pair listed here is taken
     * as a pair before the single letters are tried. What is listed still
     * keeps the letter-by-letter reading beside its own (`th` is θ, and also
     * τη for «ατημέλητος»), so taking two letters never loses a reading.
     */
    private const PAIRS = [
        'th' => ['θ'],
        'ch' => ['χ'],
        'kh' => ['χ'],
        'ph' => ['φ'],
        'ps' => ['ψ'],
        'ks' => ['ξ'],
        'gh' => ['γ'],
        'av' => ['αυ'],
        'af' => ['αυ'],
        'ev' => ['ευ'],
        'ef' => ['ευ'],
        'mb' => ['μπ'],
        'nd' => ['ντ'],
        'dz' => ['τζ'],
        'ng' => ['γγ', 'γκ'],
        'nk' => ['γκ'],
    ];

    /** The regular-expression characters escaped in anything typed that is not a letter — the ones both MariaDB's PCRE and MySQL's ICU read as syntax. */
    private const SYNTAX = '\\^$.[]|()?*+{}/';

    /**
     * The Greek shape of what was typed, as a regular expression for REGEXP —
     * or null when there is nothing to translate: a query with a Greek letter
     * already in it (LIKE answers that one, accents and all), one with fewer
     * than MIN_LETTERS Latin letters, or one longer than MAX_LENGTH.
     */
    public static function pattern(string $q): ?string
    {
        $q = trim($q);
        if ($q === '' || mb_strlen($q) > self::MAX_LENGTH || preg_match('/\p{Greek}/u', $q) === 1) {
            return null;
        }
        $q = mb_strtolower($q);
        if (preg_match_all('/[a-z]/', $q) < self::MIN_LETTERS) {
            return null;
        }
        $pattern = '';
        foreach (self::units($q) as $unit) {
            $pattern .= $unit;
        }

        return $pattern;
    }

    /**
     * Whether $text — a Greek word we hold, not something typed — is what
     * these Latin letters were after. This is the pattern asked in PHP rather
     * than in SQL, for the things searched without a column behind them: the
     * label of an option in every UI language («thiliko» is Θηλυκό).
     */
    public static function matches(string $text, string $q): bool
    {
        return self::matching(self::pattern($q), $text);
    }

    /**
     * The same question of a pattern already worked out — for the one place
     * that asks it of many words at once (every option of every column, in
     * three languages), where translating the query again for each would be
     * the same answer bought over and over. A null pattern matches nothing:
     * there was nothing Greeklish about what was typed.
     */
    public static function matching(?string $pattern, string $text): bool
    {
        return $pattern !== null && preg_match('/'.$pattern.'/iu', $text) === 1;
    }

    /**
     * One group per letter typed, in order: the alternatives for a pair when
     * one is listed, otherwise for the single letter, and anything that is not
     * a letter (the space between a first name and a surname, a hyphen, a
     * digit) as itself.
     *
     * @return list<string>
     */
    private static function units(string $q): array
    {
        $letters = preg_split('//u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $units = [];
        for ($i = 0; $i < count($letters); $i++) {
            $letter = $letters[$i];
            if (! isset(self::LETTERS[$letter])) {
                $units[] = self::quote($letter);

                continue;
            }
            $next = $letters[$i + 1] ?? '';
            $pair = isset(self::LETTERS[$next]) ? self::PAIRS[$letter.$next] ?? null : null;
            if ($pair !== null) {
                // Its own reading and the letter-by-letter one: taking two letters
                // must never lose what one letter and then the next would have found.
                $units[] = self::group([...$pair, ...self::both(self::LETTERS[$letter], self::LETTERS[$next])]);
                $i++;

                continue;
            }
            $units[] = self::group(self::LETTERS[$letter]);
        }

        return $units;
    }

    /**
     * Every Greek reading of two letters, the first followed by the second.
     *
     * @param  list<string>  $first
     * @param  list<string>  $second
     * @return list<string>
     */
    private static function both(array $first, array $second): array
    {
        $out = [];
        foreach ($first as $a) {
            foreach ($second as $b) {
                $out[] = $a.$b;
            }
        }

        return $out;
    }

    /**
     * The alternatives as one group, each Greek letter written as the forms it
     * is accented in: `(?:[οό]|[ωώ])`, and a single alternative with no `(?:)`
     * around it, which is most of them.
     *
     * @param  list<string>  $alternatives
     */
    private static function group(array $alternatives): string
    {
        $written = [];
        foreach (array_unique($alternatives) as $alternative) {
            $written[] = implode('', array_map(
                fn (string $letter) => self::CLASSES[$letter] ?? $letter,
                preg_split('//u', $alternative, -1, PREG_SPLIT_NO_EMPTY) ?: []
            ));
        }

        return count($written) === 1 ? $written[0] : '(?:'.implode('|', $written).')';
    }

    /** A character typed that is not a letter, as a pattern meaning itself and nothing else. */
    private static function quote(string $character): string
    {
        return str_contains(self::SYNTAX, $character) ? '\\'.$character : $character;
    }
}
