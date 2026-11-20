import { Injectable, inject, signal } from '@angular/core';
import { NavigationStart, Router } from '@angular/router';
import { filter } from 'rxjs';

/** How often an open tab checks for a new build, and at most how often a page change re-checks. */
const CHECK_EVERY_MS = 60_000;
const NAVIGATION_CHECK_MS = 60_000;

/**
 * Notices a new build while a tab stays open. A single-page app keeps the
 * code it loaded, so an open tab (or one restored by Back) would otherwise
 * run the old version until a real reload.
 *
 * `npm run build` stamps the release number into the page (<meta
 * name="app-version">) and into version.json, which the server never lets
 * browsers cache. When version.json is newer, `available` turns on and the
 * app shows a bar **that stays until its Reload is pressed** — on every page,
 * through every page change. The next page change used to reload by itself,
 * which took the bar away with the first click and left a reader who never
 * saw it with a page that simply blinked; the reload is the reader's to ask
 * for, at a moment when nothing is half typed.
 * Under `ng serve` there is no version.json, and nothing is ever said.
 */
@Injectable({ providedIn: 'root' })
export class Updates {
  private router = inject(Router);
  /**
   * The build this page is. Read from the page's stamp — or, on a page that
   * has none, from the first `version.json` answered: a deploy rebuilds the
   * bundle in place, and a tab opened in the seconds between `ng build`
   * writing `index.html` and `version-assets.mjs` stamping it ran unstamped
   * and so, as this used to read, **never checked again** — every later
   * build went by it unannounced.
   */
  current = Number(document.querySelector<HTMLMetaElement>('meta[name="app-version"]')?.content) || 0;
  readonly available = signal(false);
  private lastCheck = 0;

  start(): void {
    setInterval(() => this.check(), CHECK_EVERY_MS);
    // Back to the tab, or the page shown again from the browser's back/forward memory.
    document.addEventListener('visibilitychange', () => document.visibilityState === 'visible' && this.check());
    window.addEventListener('pageshow', e => e.persisted && this.check());
    this.router.events.pipe(filter(e => e instanceof NavigationStart)).subscribe(() => {
      if (Date.now() - this.lastCheck > NAVIGATION_CHECK_MS) this.check();
    });
    this.check();
  }

  /** Load the new version now (the bar's button). */
  reload(): void {
    // Gone at the press, not when the new page arrives: one frame is drawn
    // without it before the reload starts, the page staying on screen while
    // the new one loads.
    this.available.set(false);
    requestAnimationFrame(() => setTimeout(() => location.reload()));
  }

  private async check(): Promise<void> {
    if (this.available()) return; // already said, and said until Reload
    this.lastCheck = Date.now();
    try {
      const r = await fetch(new URL('version.json', document.baseURI), { cache: 'no-store' });
      if (r.status === 404) return; // `ng serve`: there are no builds to tell apart
      const { version } = (await r.json()) as { version: number };
      if (!Number.isFinite(version)) return;
      if (!this.current) this.current = version; // unstamped: this is the build to compare with
      else if (version > this.current) this.available.set(true);
    } catch {
      // offline, or no version.json: try again later
    }
  }
}
