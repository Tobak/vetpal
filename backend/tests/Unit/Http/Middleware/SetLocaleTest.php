<?php

namespace Tests\Unit\Http\Middleware;

use App\Http\Middleware\SetLocale;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Tests\TestCase;

class SetLocaleTest extends TestCase
{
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

    public function test_unsupported_values_are_ignored(): void
    {
        $this->assertSame('en', $this->localeFor(['X-Locale' => 'fr']));
        $this->assertSame('en', $this->localeFor(['X-Locale' => '../../etc']));
        $this->assertSame('en', $this->localeFor([]));
    }
}
