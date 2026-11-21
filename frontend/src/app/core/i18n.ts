import { Injectable, effect, inject, signal, untracked } from '@angular/core';

export type Lang = 'en' | 'el' | 'es' | 'it';

export const LANGS: { code: Lang; name: string }[] = [
  { code: 'en', name: 'English' },
  { code: 'es', name: 'Español' },
  { code: 'it', name: 'Italiano' },
  { code: 'el', name: 'Ελληνικά' },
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
    effect(() => {
      const lang = this.lang();
      document.documentElement.lang = lang;
      void loadDictionary(lang); // a language picked during the visit brings its own
      try {
        localStorage.setItem('vetpal.lang', lang);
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
 */
export function initialLang(): Lang {
  try {
    const saved = localStorage.getItem('vetpal.lang');
    if (LANGS.some(l => l.code === saved)) {
      return saved as Lang;
    }
  } catch {
    // ignore
  }
  return 'el';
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
