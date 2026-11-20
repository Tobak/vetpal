<?php

namespace Tests\Unit\Http\Middleware;

use App\Http\Middleware\SetLocale;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Tests\Concerns\ReadsDictionaries;
use Tests\TestCase;

class SetLocaleTest extends TestCase
{
    use ReadsDictionaries;

    private function localeFor(array $headers): string
    {
        $request = Request::create('/api/x');
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }
        app()->setLocale('xx');
        (new SetLocale)->handle($request, fn () => new Response);

        return app()->getLocale();
    }

    public function test_the_app_language_header_wins(): void
    {
        $this->assertSame('el', $this->localeFor(['X-Locale' => 'el']));
        $this->assertSame('en', $this->localeFor(['X-Locale' => 'en', 'Accept-Language' => 'el-GR']));
        $this->assertSame('es', $this->localeFor(['X-Locale' => 'es', 'Accept-Language' => 'el-GR']));
        $this->assertSame('it', $this->localeFor(['X-Locale' => 'it', 'Accept-Language' => 'el-GR']));
    }

    public function test_falls_back_to_the_browser_language(): void
    {
        $this->assertSame('el', $this->localeFor(['Accept-Language' => 'el-GR,el;q=0.9,en;q=0.8']));
        $this->assertSame('en', $this->localeFor(['Accept-Language' => 'en-US']));
        $this->assertSame('es', $this->localeFor(['Accept-Language' => 'es-ES,es;q=0.9']));
        $this->assertSame('it', $this->localeFor(['Accept-Language' => 'it-IT,it;q=0.9,en;q=0.5']));
    }

    /**
     * lang/*.json: every language translates every message, keeping its
     * :placeholders — a message added without a translation fails here.
     */
    public function test_every_language_has_every_message_with_its_placeholders(): void
    {
        $dictionaries = [];
        foreach (array_diff(SetLocale::LOCALES, ['en']) as $locale) {
            $dictionaries[$locale] = json_decode(file_get_contents(lang_path("$locale.json")), true, flags: JSON_THROW_ON_ERROR);
        }
        $keys = array_unique(array_merge(...array_map('array_keys', array_values($dictionaries))));
        foreach ($dictionaries as $locale => $messages) {
            $this->assertSame([], array_values(array_diff($keys, array_keys($messages))), "$locale.json is missing messages");
            foreach ($messages as $english => $translated) {
                preg_match_all('/:[a-z]+/', $english, $a);
                preg_match_all('/:[a-z]+/', $translated, $b);
                sort($a[0]);
                sort($b[0]);
                $this->assertSame($a[0], $b[0], "$locale: $english");
            }
            $this->assertFileExists(lang_path("$locale/validation.php"));
        }
    }

    /**
     * The other half of the same rule, and the half a new feature forgets:
     * every string the **app** draws is in the browser's own dictionaries.
     *
     * A feature is translated in three places — what the server says
     * (lang/*.json, the test above), the table metadata /api/meta hands over
     * in English (RegistryTest::test_every_registry_string_is_in_the_browsers_dictionaries)
     * and the words a component or a template writes itself, which is this
     * one. Nothing in a build fails over a missing key: i18n.t() answers with
     * the English, so a Greek clinic simply reads English on a new card, which
     * is how «Write to the owner» and the books' delete dialogs shipped.
     */
    public function test_every_string_the_app_draws_is_in_the_browsers_dictionaries(): void
    {
        $drawn = [];
        foreach (File::allFiles(base_path('../frontend/src/app')) as $file) {
            $path = str_replace('\\', '/', $file->getRelativePathname());
            if (! in_array($file->getExtension(), ['ts', 'html'], true) || str_contains($path, 'core/lang-')) {
                continue;
            }
            // The administration section (pages/admin/) is the one part of the app
            // a clinic never reads: it is whoever runs VetPal looking at the
            // accounts, the messages and the site itself. It is written in plain
            // English and calls i18n.t() nowhere, so there is nothing here to
            // translate and nothing for a dictionary to be missing — while the
            // rule still bites on every page a clinic does read, which is the
            // whole point of this test. Anything that both of them read lives in
            // shared/ and is translated like the rest.
            if (str_starts_with($path, 'pages/admin/')) {
                continue;
            }
            // i18n.t('…'), and the alias a component makes of it (date-picker).
            preg_match_all('/(?:i18n\.t|(?<![.\w])t)\(\s*([\'"])((?:[^\\\\]|\\\\.)*?)\1/',
                (string) file_get_contents($file->getPathname()), $found, PREG_SET_ORDER);
            foreach ($found as $call) {
                $drawn[$this->unescape($call[2])] = $path;
            }
        }
        $this->assertGreaterThan(400, count($drawn), 'Did i18n.t() change its name?');

        foreach (array_diff(SetLocale::LOCALES, ['en']) as $locale) {
            $keys = $this->dictionary($locale);
            $missing = [];
            foreach ($drawn as $string => $where) {
                if (! isset($keys[$string])) {
                    $missing[] = "$where: $string";
                }
            }
            $this->assertSame([], $missing, "lang-$locale.ts is missing ".count($missing)." of the app's own strings");
        }
    }

    public function test_a_posted_forms_locale_field_says_the_language_too(): void
    {
        $request = Request::create('/login', 'POST', ['locale' => 'it']);
        $request->headers->set('Accept-Language', 'el-GR');
        $this->assertSame('it', SetLocale::asked($request));

        $request->headers->set('X-Locale', 'es');
        $this->assertSame('es', SetLocale::asked($request)); // the app's header first

        $this->assertNull(SetLocale::asked(Request::create('/login', 'POST', ['locale' => 'fr'])));
        $guess = Request::create('/login', 'POST');
        $guess->headers->set('Accept-Language', 'el-GR');
        $this->assertNull(SetLocale::asked($guess)); // a browser's guess is no choice
    }

    public function test_unsupported_values_are_ignored(): void
    {
        $this->assertSame('en', $this->localeFor(['X-Locale' => 'fr']));
        $this->assertSame('en', $this->localeFor(['X-Locale' => '../../etc']));
        $this->assertSame('en', $this->localeFor([]));
    }
}
