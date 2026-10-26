import { Injectable, inject, signal } from '@angular/core';
import { NavigationStart, Router } from '@angular/router';
import { filter } from 'rxjs';

/** How often an open tab checks for a new build, and at most how often a page change re-checks. */
const CHECK_EVERY_MS = 5 * 60_000;
const NAVIGATION_CHECK_MS = 60_000;
/** Set before an update reload: if the page comes back without the new version, don't reload again. */
const RELOADED_FOR = 'vetpal.reloadedFor';

/**
 * Notices a new build while a tab stays open. A single-page app keeps the
 * code it loaded, so an open tab (or one restored by Back) would otherwise
 * run the old version until a real reload.
 *
 * `npm run build` stamps the release number into the page (<meta
 * name="app-version">) and into version.json, which the server never lets
 * browsers cache. When version.json is newer: `available` turns on (the app
 * shows a bar), and the next page change becomes a full reload into the new
 * version — never in the middle of a page, so nothing typed is lost.
 * Without a stamped version (ng serve) nothing is checked.
 */
@Injectable({ providedIn: 'root' })
export class Updates {
  private router = inject(Router);
  readonly current = Number(document.querySelector<HTMLMetaElement>('meta[name="app-version"]')?.content) || 0;
  readonly available = signal(false);
  private lastCheck = 0;

  start(): void {
    if (!this.current) return;
    setInterval(() => this.check(), CHECK_EVERY_MS);
    // Back to the tab, or the page shown again from the browser's back/forward memory.
    document.addEventListener('visibilitychange', () => document.visibilityState === 'visible' && this.check());
    window.addEventListener('pageshow', e => e.persisted && this.check());
    this.router.events.pipe(filter(e => e instanceof NavigationStart)).subscribe(e => {
      if (this.available() && this.mayReloadFor()) {
        this.remember();
        location.assign(new URL(e.url.replace(/^\//, ''), document.baseURI).href);
      } else if (Date.now() - this.lastCheck > NAVIGATION_CHECK_MS) {
        this.check();
      }
    });
    this.check();
  }

  /** Load the new version now (the bar's button). */
  reload(): void {
    this.remember();
    location.reload();
  }

  private latest = 0;

  private async check(): Promise<void> {
    this.lastCheck = Date.now();
    try {
      const r = await fetch(new URL('version.json', document.baseURI), { cache: 'no-store' });
      const { version } = (await r.json()) as { version: number };
      if (version > this.current) {
        this.latest = version;
        this.available.set(true);
      }
    } catch {
      // offline, or no version.json: try again later
    }
  }

  private remember(): void {
    try {
      sessionStorage.setItem(RELOADED_FOR, String(this.latest));
    } catch {
      // storage unavailable: the reload still happens
    }
  }

  /** Not after an update reload that didn't bring that version (stale cache somewhere): the bar stays instead. */
  private mayReloadFor(): boolean {
    try {
      return sessionStorage.getItem(RELOADED_FOR) !== String(this.latest);
    } catch {
      return true;
    }
  }
}
