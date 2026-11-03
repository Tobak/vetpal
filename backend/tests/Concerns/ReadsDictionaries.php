<?php

namespace Tests\Concerns;

/**
 * The browser's own dictionaries, frontend/src/app/core/lang-{el,es,it}.ts.
 *
 * Two tests read them from the two ends — the Registry's metadata, which
 * /api/meta hands over in English (Tests\Unit\Support\RegistryTest), and every
 * string the app draws itself (Tests\Unit\Http\Middleware\SetLocaleTest) — and
 * both have to read TypeScript to do it, which is why the reading is here and
 * in neither of them.
 */
trait ReadsDictionaries
{
    /** The keys of a frontend dictionary, as the browser would read them. */
    protected function dictionary(string $lang): array
    {
        $file = base_path("../frontend/src/app/core/lang-$lang.ts");
        $this->assertFileExists($file);
        preg_match_all('/^  "((?:[^"\\\\]|\\\\.)*)":/m', (string) file_get_contents($file), $found);
        $keys = [];
        foreach ($found[1] as $key) {
            $keys[$this->unescape($key)] = true;
        }
        $this->assertGreaterThan(700, count($keys), "lang-$lang.ts: did the file's layout change?");

        return $keys;
    }

    /**
     * What a TypeScript string literal actually says: a dictionary key may
     * carry JSON's own needless escapes ("date\/time") and a quote or a line
     * break is written with a backslash either side of the language.
     */
    protected function unescape(string $literal): string
    {
        return str_replace(['\\/', '\\"', "\\'", '\\n'], ['/', '"', "'", "\n"], $literal);
    }
}
