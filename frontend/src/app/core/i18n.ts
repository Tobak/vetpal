import { Injectable, effect, inject, signal, untracked } from '@angular/core';

export type Lang = 'en' | 'el' | 'es' | 'it';

/** The switcher's order: Greek first, being the language VetPal opens in (`initialLang`). */
export const LANGS: { code: Lang; name: string }[] = [
  { code: 'el', name: 'Ελληνικά' },
  { code: 'en', name: 'English' },
  { code: 'es', name: 'Español' },
  { code: 'it', name: 'Italiano' },
];

/**
 * Translations per language, each fetched the first time that language is
 * read — the three are a quarter of a megabyte between them and a reader uses
 * one, or none at all in English, so importing all three put the Greek and the
 * Italian in front of a Spanish clinic and the initial bundle past its budget.
 * `main.ts` awaits this language's dictionary **before** the app is drawn, so
 * t() stays synchronous and nothing is read in English first; one picked later
 * (the switcher, the account's own after signing in) arrives through `loaded`.
 */
const DICTIONARIES: Partial<Record<Lang, Record<string, string>>> = {};

/** Bumped as a dictionary arrives, and read by t(): what is on screen is then translated again. */
const loaded = signal(0);

/** Fetch a language's dictionary, once. English is the source text itself. */
export async function loadDictionary(lang: Lang): Promise<void> {
  if (lang === 'en' || DICTIONARIES[lang]) {
    return;
  }
  try {
    DICTIONARIES[lang] =
      lang === 'el'
        ? (await import('./lang-el')).LANG_EL
        : lang === 'es'
          ? (await import('./lang-es')).LANG_ES
          : (await import('./lang-it')).LANG_IT;
    loaded.update(n => n + 1);
  } catch {
    // the chunk didn't arrive (offline, or an index.html older than the
    // deploy): t() answers with its English argument, so the app still reads
  }
}

/**
 * UI translation. Strings are written in English in the code and passed
 * through t(); LANG_EL / LANG_ES / LANG_IT map them to Greek / Spanish / Italian. Data (names, notes…) is never
 * translated. The choice is remembered in this browser and sent to the
 * backend (X-Locale) so its messages match.
 */
@Injectable({ providedIn: 'root' })
export class I18n {
  readonly lang = signal<Lang>(initialLang());

  constructor() {
    const opened = this.lang();
    effect(() => {
      const lang = this.lang();
      document.documentElement.lang = lang;
      void loadDictionary(lang); // a language picked during the visit brings its own
      // Only a language **picked** is kept, never the one the visit opened in:
      // keeping that wrote the default down as if it were a choice, and the
      // default could then never change for a browser that had been here.
      if (lang === opened && !hasChosen()) return;
      try {
        localStorage.setItem(LANG_KEY, lang);
      } catch {
        // storage unavailable (private mode): the choice lasts for this visit
      }
    });
  }

  /** Translate; with args the string is a format with %s / %d, e.g. t('Record %s created.', id). */
  t(text: string, ...args: (string | number)[]): string {
    loaded(); // so a dictionary that arrives mid-visit redraws what it was asked for
    const s = DICTIONARIES[this.lang()]?.[text] ?? text;
    return args.length ? format(s, args) : s;
  }

  /** A 'table:…' entry wins for names that read differently as a table (Species → Είδη / Especies). */
  tableName(label: string): string {
    loaded();
    return DICTIONARIES[this.lang()]?.['table:' + label] ?? this.t(label);
  }

  /**
   * A 'plural:…' entry: the word for **all** of them where the language says it
   * differently from one (a ledger entry is «Έσοδο», the report's total is
   * «Έσοδα»). The keys are English and English often has the one word for both
   * — «Income» — so the plural cannot be a key of its own; `english` is what
   * an English reader sees, the label itself unless that differs too.
   */
  plural(label: string, english = label): string {
    loaded();
    return DICTIONARIES[this.lang()]?.['plural:' + label] ?? DICTIONARIES[this.lang()]?.[english] ?? english;
  }
}

/**
 * Read a page again when the language is changed during the visit — never on
 * the first run, the page's own load being the first read. For what the
 * **server** words in the reader's language and no dictionary redraws: a
 * species or breed by its English name (Registry::nameSql — «Dog», not
 * «Σκύλος», on every patient a clinic reads in English), a `described` row.
 * X-Locale is read off the signal as the request goes, so the read is already
 * in the new language. Call it from a constructor (an injection context).
 */
export function onLanguageChange(reload: () => void): void {
  const i18n = inject(I18n);
  let shown = i18n.lang();
  effect(() => {
    const lang = i18n.lang();
    if (lang === shown) return;
    shown = lang;
    untracked(reload);
  });
}

/**
 * The language this visit opens in: the last choice in this browser, else
 * **Greek**. It was the browser's own language, which put a Greek clinic on an
 * English-language computer in English; the clinics are Greek, and the switcher
 * (kept per browser and per account) is one press for anybody else.
 *
 * The key is new: the old one, `vetpal.lang`, held whatever every visit had
 * opened in — the browser's language as often as anybody's choice — so it is
 * read by nothing and cleared, and every browser starts again from Greek.
 */
export function initialLang(): Lang {
  try {
    localStorage.removeItem('vetpal.lang');
    const saved = localStorage.getItem(LANG_KEY);
    if (LANGS.some(l => l.code === saved)) {
      return saved as Lang;
    }
  } catch {
    // ignore
  }
  return 'el';
}

/** Where this browser keeps the language a reader picked. */
const LANG_KEY = 'vetpal.locale';

/** Whether this browser has a language picked, as opposed to opening in the default. */
function hasChosen(): boolean {
  try {
    return localStorage.getItem(LANG_KEY) !== null;
  } catch {
    return false;
  }
}

function format(s: string, args: (string | number)[]): string {
  let i = 0;
  return s.replace(/%[sd]/g, () => String(args[i++] ?? ''));
}

/**
 * Lowercase and strip accents, for matching typed text: Greek capitals are
 * written without accents, so 'ΘΗΛΥΚΟ' must match 'Θηλυκό' (and 'medico' 'Médico').
 */
export function fold(s: string): string {
  return s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
}
