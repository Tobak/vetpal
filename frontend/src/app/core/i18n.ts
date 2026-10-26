import { Injectable, effect, signal } from '@angular/core';
import { LANG_EL } from './lang-el';
import { LANG_ES } from './lang-es';
import { LANG_IT } from './lang-it';

export type Lang = 'en' | 'el' | 'es' | 'it';

export const LANGS: { code: Lang; name: string }[] = [
  { code: 'en', name: 'English' },
  { code: 'es', name: 'Español' },
  { code: 'it', name: 'Italiano' },
  { code: 'el', name: 'Ελληνικά' },
];

/** Translations per language; English is the source text itself. */
const DICTIONARIES: Partial<Record<Lang, Record<string, string>>> = { el: LANG_EL, es: LANG_ES, it: LANG_IT };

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
      try {
        localStorage.setItem('vetpal.lang', lang);
      } catch {
        // storage unavailable (private mode): the choice lasts for this visit
      }
    });
  }

  /** Translate; with args the string is a format with %s / %d, e.g. t('Record %s created.', id). */
  t(text: string, ...args: (string | number)[]): string {
    const s = DICTIONARIES[this.lang()]?.[text] ?? text;
    return args.length ? format(s, args) : s;
  }

  /** A 'table:…' entry wins for names that read differently as a table (Species → Είδη / Especies). */
  tableName(label: string): string {
    return DICTIONARIES[this.lang()]?.['table:' + label] ?? this.t(label);
  }
}

function initialLang(): Lang {
  try {
    const saved = localStorage.getItem('vetpal.lang');
    if (LANGS.some(l => l.code === saved)) {
      return saved as Lang;
    }
  } catch {
    // ignore
  }
  const browser = navigator.language?.toLowerCase().slice(0, 2);
  return LANGS.find(l => l.code === browser)?.code ?? 'en';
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
