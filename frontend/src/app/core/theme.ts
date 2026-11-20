import { ApplicationRef, Injectable, inject, signal } from '@angular/core';
import { isPortalAddress } from './installable';
import { portalHost } from './portal-host';

/**
 * Light or dark, and nothing else. **Light is what VetPal is** until the
 * reader says otherwise: a clinic reads it in a bright consulting room with
 * the daylight on it, which is not what a machine left on dark for the
 * evening would give it.
 *
 * There was a third answer once — «Match my device», which followed
 * prefers-color-scheme — and it is gone [195]: the button is a switch now,
 * one click and the page is the other colour, and a switch with a hidden
 * third state that neither of its two faces names is a menu pretending to be
 * one. A reader who wants the evening dark says so in the one click it now
 * costs. Whoever had chosen it keeps the colour they were last reading in
 * (`storedTheme` below) rather than being thrown back to light.
 */
export type Theme = 'light' | 'dark';
export const THEMES: { code: Theme; name: string }[] = [
  { code: 'light', name: 'Light' },
  { code: 'dark', name: 'Dark' },
];

const KEY = 'vetpal.theme';
const dark = () => window.matchMedia('(prefers-color-scheme: dark)');

/**
 * What a reader who has chosen nothing is given: light for the clinic, and
 * **dark for the owners' portal** [366] — an owner reads it on their own phone,
 * often in the evening, where the clinic's bright-room reason does not hold.
 * Read off the address as the page starts, as `Installable` reads it.
 */
function defaultTheme(): Theme {
  return portalHost || isPortalAddress() ? 'dark' : 'light';
}

/**
 * What is stored, or the default when nothing is chosen or storage is shut.
 * `public/boot.js` repeats this before the first frame [370]: change them together.
 */
export function storedTheme(): Theme {
  try {
    const saved = localStorage.getItem(KEY);
    if (THEMES.some(t => t.code === saved)) {
      return saved as Theme;
    }
    // What «Match my device» was: read once more against the machine, so the
    // page opens in the colour that reader was last given. Left unwritten —
    // their first click stores one of the two for good.
    if (saved === 'auto') {
      return dark().matches ? 'dark' : 'light';
    }
  } catch {
    // storage unavailable (private mode): the same as a reader who has not chosen
  }
  return defaultTheme();
}

/**
 * Put the choice on <html>, where both stylesheets read it.
 *
 * Two attributes, because two stylesheets have to be told. `data-theme` is
 * the app's own (styles.css): a page with no attribute at all is light, which
 * is what a reader who has chosen nothing gets, painted before any of this
 * has run and without a flash — only dark has to be written. The cost of the
 * default being light is that the reader who **chose** dark may see one light
 * frame on a hard reload; the CSP forbids the inline script that would settle
 * it sooner, and that is the smaller of the two prices (SKILLS §3).
 * `data-bs-theme` is Bootstrap 5.3's, whose components would otherwise stay
 * white under a dark page.
 */
export function applyTheme(theme: Theme): void {
  const root = document.documentElement;
  root.setAttribute('data-theme', theme);
  root.setAttribute('data-bs-theme', theme);
}

/** A browser that cross-fades a page for us; older ones take the long way. */
type Viewed = Document & { startViewTransition?: (change: () => void) => unknown };

/** How long the long way takes, and the class that does it. */
const FADE = 260;
let fading = 0;
/** The newest crossing: a click during one starts another and skips it. */
let crossing = 0;

/** The reader has asked their machine for less movement. */
const stillness = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/**
 * Make the change **as one picture** [195][196]. The page the reader is looking at
 * is photographed, the theme is changed under it, and the new page is faded
 * in over the old one — so every last thing on it crosses at the same moment
 * and over the same quarter-second, which is the whole point: a page is one
 * thing and a theme is a property of the page, not of the items on it.
 *
 * It was done the other way first — a transition on every colour property of
 * every element — and that is what cannot hold [196]. Such a transition can
 * only reach what CSS animates: a checkbox and a scrollbar drawn by
 * `color-scheme`, a form control's own furniture, an SVG a component paints,
 * anything that is a picture rather than a colour, all snap while the rest
 * eases, and a page arriving in pieces is worse than one arriving at once. A
 * photograph has no such holes in it.
 *
 * The long way is kept for a browser with no view transitions, where the
 * pieces are at least mostly together, and a reader who has asked for less
 * motion gets neither: the colours simply swap.
 */
function paint(change: () => void): void {
  const doc = document as Viewed;
  if (stillness()) {
    change();
    return;
  }
  const root = document.documentElement;
  if (doc.startViewTransition) {
    // Nothing on the page eases on its own while the picture crosses, or
    // there are two clocks running: Bootstrap gives a form control and a
    // button .15s of their own on border and shadow, and those played on
    // under the fading photograph — a few things arriving late, which is
    // what a reader sees as the page changing in parts [196].
    root.classList.add('theme-swapping');
    // Numbered, not a flag: clicking again mid-crossing starts a second one
    // and skips the first, and only the newest may put the page's own
    // transitions back — the skipped one must not do it while the second is
    // still being drawn. Saying so twice is then harmless, which is what lets
    // the clock below be a safety net rather than a second answer: a tab in
    // the background can be left mid-crossing for as long as it is not drawn,
    // and `finished` with it, so the class would otherwise sit there.
    const mine = ++crossing;
    const done = () => {
      if (mine === crossing) {
        root.classList.remove('theme-swapping');
      }
    };
    const run = doc.startViewTransition(() => change()) as { finished?: Promise<unknown> };
    run?.finished?.then(done, done);
    window.setTimeout(done, FADE * 4);
    return;
  }
  root.classList.add('theme-fading');
  change();
  clearTimeout(fading);
  fading = window.setTimeout(() => root.classList.remove('theme-fading'), FADE);
}

/** Settle the theme before Angular draws anything (main.ts). */
export function startTheme(): void {
  applyTheme(storedTheme());
  printLight();
}

/**
 * **Paper is always the light theme**, whatever the screen is read in. The
 * print block in styles.css resets the ink and the ground, but the dark theme
 * is far more than those — the accent, the reds and greens of the books, the
 * stat cards, every token with a `--d-` twin — and Bootstrap's own
 * `[data-bs-theme=dark]` on top, so a report printed from a dark page came out
 * in the mint and the pale red meant for a black card. Rather than say every
 * one of them a second time for paper, the page simply **is** light while it
 * prints: both attributes are put to light as the print dialog opens and put
 * back as it closes, with no crossing (`paint`) — nobody is watching it.
 */
function printLight(): void {
  const root = document.documentElement;
  let was: string | null = null;
  window.addEventListener('beforeprint', () => {
    if (root.getAttribute('data-theme') !== 'dark') return;
    was = 'dark';
    applyTheme('light');
  });
  window.addEventListener('afterprint', () => {
    // Only what this put to light: a reader who switched theme meanwhile has
    // nothing to be undone.
    if (was && root.getAttribute('data-theme') === 'light') applyTheme(was as Theme);
    was = null;
  });
}

/**
 * Which of the two the reader has chosen. Kept in this browser and not on
 * the account, unlike the language: a theme belongs to the screen it is read
 * on — the same vet reads the clinic's machine in the bright consulting room
 * and their own phone at night — and the owners' portal has readers with no
 * account at all.
 */
@Injectable({ providedIn: 'root' })
export class ThemeChoice {
  private app = inject(ApplicationRef);
  /** What is **drawn**: the signal the button's sun or moon is read from. */
  readonly theme = signal<Theme>(storedTheme());
  /**
   * What has been **asked for**, which is not always the same thing [196]:
   * the page is changed inside the crossing (`paint`), a frame or more after
   * the click, so a second click arriving in between would read the signal
   * and find the theme it is replacing — compute the same answer again, be
   * swallowed by the guard below, and leave what is stored disagreeing with
   * what is on the screen. The intent is therefore kept here, set the moment
   * the click arrives, and it is what both the guard and `toggle` read.
   */
  private wanted: Theme = storedTheme();

  set(theme: Theme): void {
    if (theme === this.wanted) {
      return;
    }
    this.wanted = theme;
    try {
      localStorage.setItem(KEY, theme);
    } catch {
      // the choice lasts for this visit
    }
    paint(() => {
      this.theme.set(theme);
      applyTheme(theme);
      // The sun becoming the moon belongs to the same picture as the page
      // behind it, and Angular would otherwise draw it a frame later —
      // after the photograph, so the one thing that did not cross.
      this.app.tick();
    });
  }

  /** The other one of the two: what the button in the bar does. */
  toggle(): void {
    this.set(this.wanted === 'dark' ? 'light' : 'dark');
  }
}
