<?php

namespace Tests\Unit\Support;

use App\Http\Middleware\SetLocale;
use App\Services\PortalPushService;
use App\Support\PortalNews;
use Tests\TestCase;

/**
 * The kinds of news, and the line each of them becomes.
 *
 * This is the test that keeps a push from going out in English to a Greek
 * reader. A missing key fails nothing anywhere — `__()` answers with its own
 * argument — so the only thing that can catch it is a test that asks for
 * every kind in every language and insists the words changed.
 */
class PortalNewsTest extends TestCase
{
    public function test_every_kind_says_something_in_every_language(): void
    {
        foreach (PortalNews::kinds() as $kind) {
            $english = PortalPushService::line($kind, 'Λούνα', '2026-12-03 11:00:00', 'en');
            $this->assertNotSame('', $english, "nothing is said for {$kind}");

            foreach (array_diff(SetLocale::LOCALES, ['en']) as $locale) {
                $said = PortalPushService::line($kind, 'Λούνα', '2026-12-03 11:00:00', $locale);
                $this->assertNotSame($english, $said, "{$kind} is still in English in {$locale}");
            }
        }
    }

    public function test_every_line_names_the_animal_and_leaves_no_placeholder_in(): void
    {
        foreach (SetLocale::LOCALES as $locale) {
            foreach (PortalNews::kinds() as $kind) {
                $said = PortalPushService::line($kind, 'Λούνα', '2026-12-03 11:00:00', $locale);
                $this->assertStringContainsString('Λούνα', $said, "{$kind} in {$locale} does not name the animal");
                // A placeholder left in is a translation whose :patient or :when
                // was spelt differently from the English it was copied from.
                $this->assertStringNotContainsString(':patient', $said);
                $this->assertStringNotContainsString(':when', $said);
            }
        }
    }

    /** An order names no animal and nothing ordered, and is still said in every language. */
    public function test_every_order_kind_says_something_in_every_language(): void
    {
        foreach (PortalNews::orderKinds() as $kind) {
            $english = PortalPushService::orderLine($kind, 'en');
            $this->assertNotSame('There is news about your order', $english, "{$kind} has no line of its own");

            foreach (array_diff(SetLocale::LOCALES, ['en']) as $locale) {
                $this->assertNotSame($english, PortalPushService::orderLine($kind, $locale), "{$kind} is still in English in {$locale}");
            }
        }
        $this->assertSame([], array_intersect(PortalNews::orderKinds(), PortalNews::kinds()));
    }

    public function test_the_day_is_written_the_way_each_language_writes_one(): void
    {
        $this->assertStringContainsString('3 Δεκεμβρίου 2026',
            PortalPushService::line(PortalNews::BOOKED, 'Λούνα', '2026-12-03 11:00:00', 'el'));
        $this->assertStringContainsString('3 de diciembre de 2026',
            PortalPushService::line(PortalNews::BOOKED, 'Λούνα', '2026-12-03 11:00:00', 'es'));
        $this->assertStringContainsString('3 dicembre 2026',
            PortalPushService::line(PortalNews::BOOKED, 'Λούνα', '2026-12-03 11:00:00', 'it'));
    }

    public function test_a_date_that_is_no_date_leaves_the_line_standing(): void
    {
        $said = PortalPushService::line(PortalNews::BOOKED, 'Λούνα', 'not a date at all', 'en');

        // A message is never dated by accident, and never breaks over one either.
        $this->assertStringContainsString('Λούνα', $said);
    }

    public function test_a_kind_nobody_has_heard_of_still_says_something_true(): void
    {
        $said = PortalPushService::line('invented', 'Λούνα', '', 'en');

        $this->assertSame('There is something new about Λούνα', $said);
    }
}
