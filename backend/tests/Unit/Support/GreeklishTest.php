<?php

namespace Tests\Unit\Support;

use App\Support\Greeklish;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GreeklishTest extends TestCase
{
    /**
     * The names a clinic types on an English keyboard, and the Greek they are
     * after. The pattern is asked here in PHP; Tests\Feature\Support\GreeklishTest
     * asks the database the same questions with REGEXP.
     *
     * @return array<string, array{string, string}>
     */
    public static function names(): array
    {
        return [
            'a pet' => ['louna', 'Λούνα'],
            'a surname' => ['papadopoulou', 'Παπαδοπούλου'],
            'ο and ω' => ['kostas', 'Κώστας'],
            'the ου in the middle' => ['oikonomou', 'Οικονόμου'],
            'θ not read as τ+η' => ['athina', 'Αθήνα'],
            'the ευ of a name written with an f' => ['eleftheria', 'Ελευθερία'],
            'the αυ of a name written with a v' => ['stavros', 'Σταύρος'],
            'β written as a b' => ['bampis', 'Μπάμπης'],
            'γ before a vowel written as a y' => ['yiannis', 'Γιάννης'],
            'the same name written with a g' => ['giannis', 'Γιάννης'],
            'χ written as an x' => ['xristos', 'Χρήστος'],
            'ω at the end' => ['zoi', 'Ζωή'],
            'ντ in one word' => ['dimitris', 'Δημήτρης'],
            'a word with ξ' => ['alexandros', 'Αλέξανδρος'],
            'two words and the space between them' => ['maria papadopoulou', 'Μαρία Παπαδοπούλου'],
            'the first letters of a name, as a search box is typed' => ['papad', 'Παπαδοπούλου'],
            'an option label' => ['thiliko', 'Θηλυκό'],
            'the same label in capitals, which carry no accents' => ['thiliko', 'ΘΗΛΥΚΟ'],
        ];
    }

    #[DataProvider('names')]
    public function test_latin_letters_find_the_greek_they_were_typed_for(string $typed, string $greek): void
    {
        $this->assertTrue(Greeklish::matches($greek, $typed), "«{$typed}» should find «{$greek}»");
    }

    public function test_it_finds_the_word_inside_a_longer_text(): void
    {
        $this->assertTrue(Greeklish::matches('Εμβόλιο για τη Λούνα', 'louna'));
    }

    public function test_another_name_is_not_a_match(): void
    {
        $this->assertFalse(Greeklish::matches('Ρόκι', 'louna'));
        $this->assertFalse(Greeklish::matches('Μαρία Παπαδοπούλου', 'oikonomou'));
    }

    /**
     * A query that is already Greek is not translated: LIKE answers that one,
     * accents and all, under the app's collation.
     */
    public function test_greek_is_left_to_the_search_that_was_there(): void
    {
        $this->assertNull(Greeklish::pattern('Λούνα'));
        $this->assertNull(Greeklish::pattern('Λούνα louna'));
    }

    public function test_too_little_typed_to_look_for_anything(): void
    {
        // One letter is ι, η, υ, ει or οι — most of a clinic.
        $this->assertNull(Greeklish::pattern('i'));
        $this->assertNull(Greeklish::pattern('a '));
        $this->assertNull(Greeklish::pattern('6900000001'));   // a phone number
        $this->assertNull(Greeklish::pattern('P001'));          // a code: one letter
        $this->assertNull(Greeklish::pattern(''));
        $this->assertNotNull(Greeklish::pattern('P1 ab'));
    }

    public function test_a_very_long_query_is_not_translated(): void
    {
        $this->assertNull(Greeklish::pattern(str_repeat('a', Greeklish::MAX_LENGTH + 1)));
        $this->assertNotNull(Greeklish::pattern(str_repeat('a', Greeklish::MAX_LENGTH)));
    }

    /**
     * Anything typed that is not a letter stands for itself, and what a regular
     * expression would read as syntax is escaped — so a query is always a
     * pattern the database can run, whatever was pasted into the box.
     */
    public function test_what_is_not_a_letter_is_taken_literally(): void
    {
        $pattern = Greeklish::pattern('a.*b');
        $this->assertNotNull($pattern);
        $this->assertStringContainsString('\\.', $pattern);
        $this->assertStringContainsString('\\*', $pattern);
        $this->assertFalse(Greeklish::matches('αβ', 'a.*b'));
        $this->assertTrue(Greeklish::matches('α.*β', 'a.*b'));

        foreach (['a(b', 'a[b', 'a\\b', 'a|b', 'a+b', 'a?b', 'a{2}b', 'a/b', 'a$b', 'a^b'] as $typed) {
            $this->assertNotNull(Greeklish::pattern($typed));
            $this->assertFalse(Greeklish::matches('ανβ', $typed), "«{$typed}» is not a pattern of its own");
        }
    }

    /** The pattern is one group per letter: what the database is handed stays small. */
    public function test_the_pattern_stays_short_enough_to_hand_over(): void
    {
        $pattern = Greeklish::pattern(str_repeat('ab', Greeklish::MAX_LENGTH / 2));
        $this->assertNotNull($pattern);
        $this->assertLessThan(2000, strlen($pattern));
    }
}
