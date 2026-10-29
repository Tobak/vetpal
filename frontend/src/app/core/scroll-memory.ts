import { Injectable, inject } from '@angular/core';
import { NavigationEnd, NavigationStart, Router } from '@angular/router';
import { Loading } from './loading';

/** How many pages' positions are kept — the ones last left. */
const KEEP = 30;
/** Once the page's data is in, how much longer to wait for it to grow tall enough. */
const GRACE_MS = 1200;
/** Nothing waits longer than this for a page that never gets there. */
const MAX_WAIT_MS = 8000;

/**
 * Where the reader was on each page, so coming back to one puts them back
 * there instead of at the top: going back, cancelling or deleting a record
 * (which returns to the list it came from), or opening a page they have
 * scrolled before.
 *
 * It can't be left to the browser or to Angular's own scroll restoration:
 * both put the position back the moment the page changes, when the list is
 * still a spinner one screen tall — the position is clamped to that and lost.
 * So the position is restored only once the page is **tall enough to hold
 * it**, which is after its data has arrived; the browser's own restoring is
 * switched off (`scrollRestoration`) so the two don't fight over it.
 *
 * A page the reader has not been on keeps the scroll it has (an anchor's own
 * page too: /how-to#section scrolls to its section), and anything they do
 * themselves while we wait — a wheel, a swipe, a key — gives up at once.
 */
@Injectable({ providedIn: 'root' })
export class ScrollMemory {
  private router = inject(Router);
  private loading = inject(Loading);
  /** URL → the vertical position it was left at, oldest first (see KEEP). */
  private tops = new Map<string, number>();
  private frame?: number;
  private unwatch?: () => void;
  private leftUrl = '';

  start(): void {
    if ('scrollRestoration' in history) history.scrollRestoration = 'manual';
    this.router.events.subscribe(e => {
      if (e instanceof NavigationStart) this.leaving();
      else if (e instanceof NavigationEnd) this.arrived(e.urlAfterRedirects);
    });
  }

  /** The page being left: remember how far down it was read. */
  private leaving(): void {
    this.stopWaiting();
    this.leftUrl = this.router.url;
    this.tops.delete(this.leftUrl); // re-inserted last: the map is in order of leaving
    this.tops.set(this.leftUrl, window.scrollY);
    for (const url of this.tops.keys()) {
      if (this.tops.size <= KEEP) break;
      this.tops.delete(url);
    }
  }

  private arrived(url: string): void {
    // The same page again (a search or a sort writing its own URL): it never
    // moved, so there is nothing to put back. An anchor scrolls itself.
    if (url === this.leftUrl || url.includes('#')) return;
    const top = this.tops.get(url);
    if (top) this.restore(top);
  }

  /** Put the page back to `top` as soon as it is long enough to hold it. */
  private restore(top: number): void {
    const started = Date.now();
    let busyAt = started;
    const tick = (): void => {
      this.frame = undefined;
      if (this.loading.visible()) busyAt = Date.now(); // still loading: go on waiting
      const max = document.documentElement.scrollHeight - window.innerHeight;
      const now = Date.now();
      if (max >= top) {
        window.scrollTo(0, top);
      } else if (now - busyAt > GRACE_MS || now - started > MAX_WAIT_MS) {
        window.scrollTo(0, Math.max(0, max)); // shorter than it was: as far as it goes
      } else {
        this.frame = requestAnimationFrame(tick);
        return;
      }
      this.stopWaiting();
    };
    this.watch();
    tick();
  }

  /** The reader scrolling or typing while we wait means they are driving now. */
  private watch(): void {
    const give = (): void => this.stopWaiting();
    const opts = { passive: true, capture: true };
    for (const type of ['wheel', 'touchmove', 'keydown']) window.addEventListener(type, give, opts);
    this.unwatch = () => {
      for (const type of ['wheel', 'touchmove', 'keydown']) window.removeEventListener(type, give, opts);
    };
  }

  private stopWaiting(): void {
    if (this.frame !== undefined) cancelAnimationFrame(this.frame);
    this.frame = undefined;
    this.unwatch?.();
    this.unwatch = undefined;
  }
}
