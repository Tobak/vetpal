<?php

namespace Tests\Feature\Support;

use App\Support\Greeklish;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The half of Greeklish that only the database can answer: the pattern is
 * written for REGEXP, so what REGEXP does with case and with accents is what
 * decides how it is written (App\Support\Greeklish). Tests\Unit\Support\GreeklishTest
 * asks the same questions of PCRE in PHP.
 */
class GreeklishTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function names(): array
    {
        return [
            'a pet' => ['louna', 'Λούνα'],
            'a surname' => ['papadopoulou', 'Παπαδοπούλου'],
            'the θ of a name written with a th' => ['athina', 'Αθήνα'],
            'an option label' => ['thiliko', 'Θηλυκό'],
            'a word inside a sentence' => ['emvolio', 'Εμβόλιο για τη Λούνα'],
        ];
    }

    #[DataProvider('names')]
    public function test_the_database_matches_the_pattern_against_greek_text(string $typed, string $greek): void
    {
        $this->assertSame(1, $this->regexp($greek, (string) Greeklish::pattern($typed)), "«{$typed}» should find «{$greek}»");
    }

    /**
     * Capitals need not be written into the pattern: REGEXP folds case under
     * the app's utf8mb4_unicode_ci, Greek letters included.
     */
    public function test_regexp_folds_case_on_its_own(): void
    {
        $this->assertSame(1, $this->regexp('ΛΟΥΝΑ', 'λουνα'));
        $this->assertSame(1, $this->regexp('ΘΗΛΥΚΟ', (string) Greeklish::pattern('thiliko')));
    }

    /**
     * Accents, on the other hand, have to be spelled out — a regular
     * expression compares letters and not the weights a collation sorts by,
     * which is the whole reason Greeklish::CLASSES exists. LIKE, under the same
     * collation, does fold them, and that is why a Greek query is left to it.
     */
    public function test_regexp_does_not_fold_accents_where_like_does(): void
    {
        $this->assertSame(0, $this->regexp('Λούνα', 'λουνα'));
        $this->assertSame(1, $this->regexp('Λούνα', '[λ][οό][υύ][ν][α]'));
        $this->assertSame(1, DB::selectOne('select ? like ? as m', ['Λούνα', '%λουνα%'])->m);
    }

    /** Whatever is typed, the pattern is one the database can run: nothing in it is syntax of its own. */
    public function test_anything_typed_is_still_a_pattern_the_database_runs(): void
    {
        foreach (['a(b', 'a[b', 'a\\b', 'a|b', 'a+b', 'a*b', 'a.b', 'a{2}b', 'a/b', 'a$b', 'a^b', 'ab)'] as $typed) {
            $this->assertSame(0, $this->regexp('Λούνα', (string) Greeklish::pattern($typed)), "«{$typed}» ran and matched nothing");
        }
    }

    private function regexp(string $text, string $pattern): int
    {
        return (int) DB::selectOne('select ? regexp ? as m', [$text, $pattern])->m;
    }
}
