import { Injectable, signal } from '@angular/core';

/**
 * Light, dark, or the machine's own answer. **Light is what VetPal is** until
 * the reader says otherwise: a clinic reads it in a bright consulting room
 * with the daylight on it, which is not what a machine left on dark for the
 * evening would give it. So 'auto' is an offer rather than the starting
 * point, and it is last in the list for the same reason.
 */
export type Theme = 'light' | 'dark' | 'auto';
export const THEMES: { code: Theme; name: string }[] = [
  { code: 'light', name: 'Light' },
  { code: 'dark', name: 'Dark' },
  { code: 'auto', name: 'Match my device' },
];

const KEY = 'vetpal.theme';
const dark = () => window.matchMedia('(prefers-color-scheme: dark)');

/** What is stored, or light when nothing is chosen or storage is shut. */
export function storedTheme(): Theme {
  try {
    const saved = localStorage.getItem(KEY);
    if (THEMES.some(t => t.code === saved)) {
      return saved as Theme;
    }
  } catch {
    // storage unavailable (private mode): the same as a reader who has not
    // chosen, which is what the stylesheet draws without being told anything
  }
  return 'light';
}

/**
 * Put the choice on <html>, where both stylesheets read it.
 *
 * Two attributes, because two stylesheets have to be told. `data-theme` is
 * the app's own (styles.css) and carries all three answers — 'auto' included,
 * since that is the one the stylesheet has to be **told** about: a page with
 * no attribute at all is light, which is what a reader who has chosen nothing
 * gets, painted before any of this has run and without a flash. The cost of
 * the default moving from auto to light is that it is now the reader who
 * **chose** auto on a dark machine who may see one light frame on a hard
 * reload; the CSP forbids the inline script that would settle it sooner, and
 * that is the smaller of the two prices (SKILLS §3). `data-bs-theme` is
 * Bootstrap 5.3's, which has no auto of its own, so it is always given the
 * resolved answer; its components would otherwise stay white under a dark
 * page.
 */
export function applyTheme(theme: Theme): void {
  const root = document.documentElement;
  root.setAttribute('data-theme', theme);
  root.setAttribute('data-bs-theme', theme === 'auto' ? (dark().matches ? 'dark' : 'light') : theme);
}

/**
 * Settle the theme before Angular draws anything (main.ts), and keep it
 * settled: on 'auto' the machine may change its mind — at sunset, on a
 * schedule — while the tab is open, and only Bootstrap's half needs telling,
 * ours being a media query already.
 */
export function startTheme(): void {
  applyTheme(storedTheme());
  dark().addEventListener('change', () => {
    if (storedTheme() === 'auto') {
      applyTheme('auto');
    }
  });
}

/**
 * Which of the three the reader has chosen. Kept in this browser and not on
 * the account, unlike the language: a theme belongs to the screen it is read
 * on — the same vet reads the clinic's machine in the bright consulting room
 * and their own phone at night — and the owners' portal has readers with no
 * account at all.
 */
@Injectable({ providedIn: 'root' })
export class ThemeChoice {
  readonly theme = signal<Theme>(storedTheme());

  set(theme: Theme): void {
    this.theme.set(theme);
    applyTheme(theme);
    try {
      localStorage.setItem(KEY, theme);
    } catch {
      // the choice lasts for this visit
    }
  }

  /** What is actually drawn right now: 'auto' resolved against the machine. */
  resolved(): 'light' | 'dark' {
    const theme = this.theme();
    return theme === 'auto' ? (dark().matches ? 'dark' : 'light') : theme;
  }
}
