import { Injectable, inject } from '@angular/core';
import { NavigationEnd, NavigationStart, Router } from '@angular/router';
import { safeReturn } from './flash';
import { Loading } from './loading';

/** How many pages' positions are kept — the ones last left. */
const KEEP = 30;
/** Once the page's data is in, how much longer to wait for it to grow tall enough. */
const GRACE_MS = 1200;
/** Nothing waits longer than this for a page that never gets there. */
const MAX_WAIT_MS = 8000;

/**
 * Where the reader was on each page, so **going back** to one puts them back
 * there instead of at the top: the browser's back button, or the `?return=` a
 * form's Cancel, save or delete goes to (the list it was opened from).
 * Going forward never does — opening a record's card from a list starts at the
 * card's top, however far down it was read the time before.
 *
 * It can't be left to the browser or to Angular's own scroll restoration:
 * both put the position back the moment the page changes, when the list is
 * still a spinner one screen tall — the position is clamped to that and lost.
 * So the position is restored only once the page is **tall enough to hold
 * it**, which is after its data has arrived; the browser's own restoring is
 * switched off (`scrollRestoration`) so the two don't fight over it.
 *
 * Every other page is **put** at its top [257] and not merely left as it was:
 * with the browser's restoring off and no scrolling given to the router,
 * nothing moves the window on a navigation at all, so a page opened from
 * halfway down another one opened halfway down itself. A page with an anchor
 * is the one exception, scrolling to its own section (/how-to#section), and
 * anything the reader does while we wait for a tall one — a wheel, a swipe, a
 * key — gives up at once.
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
  /** Whether the navigation under way is the browser going back (or forward). */
  private popped = false;
  /** Where the page being left sends a Cancel, a save or a delete (`?return=`). */
  private backTo = '';
  /** Whether the navigation under way is the page rewriting its own address (`core/same-page.ts`). */
  private rewriting = false;

  start(): void {
    if ('scrollRestoration' in history) history.scrollRestoration = 'manual';
    this.router.events.subscribe(e => {
      if (e instanceof NavigationStart) this.leaving(e);
      else if (e instanceof NavigationEnd) this.arrived(e.urlAfterRedirects);
    });
  }

  /** The page being left: remember how far down it was read. */
  private leaving(e: NavigationStart): void {
    this.stopWaiting();
    this.popped = e.navigationTrigger === 'popstate';
    this.rewriting = this.samePage(e.url);
    this.backTo = this.returnOf(this.router.url);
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
    // And a page rewriting its own address [292] — the calendar's week stepped
    // under a card being carried to it, a list's search — is still the page the
    // reader was standing on: the URL differs, the place does not.
    if (url === this.leftUrl || this.rewriting || url.includes('#')) return;
    // Only going **back** comes back to where it was read: the browser's back
    // (or forward) button, or the `?return=` the page being left goes back to.
    const back = this.popped || this.sameUrl(url, this.backTo);
    const top = back ? this.tops.get(url) : undefined;
    // **Everything else opens at its top** [257], and is put there rather than
    // merely left alone: nothing moves the window on a navigation by itself —
    // the browser's own restoring is off (see above) and the router is given no
    // scrolling of ours — so a card opened from two screens down a list of
    // patients used to open two screens down, showing the middle of itself. A
    // page come back to that nothing is remembered of goes to the top by the
    // same rule. `undefined` and not falsy: a page left at 0 **is** remembered,
    // and restoring it is how the window gets back there from wherever the
    // page before it was read.
    if (top === undefined) window.scrollTo(0, 0);
    else this.restore(top);
  }

  /**
   * `samePage()`'s navigations: a replace to the same path, only the query
   * changed. Both, since a pushed link to the same page with another query is
   * somebody going there and opens at the top as any other does.
   */
  private samePage(next: string): boolean {
    if (!this.router.currentNavigation()?.extras.replaceUrl) return false;
    const path = (url: string): string => this.router.parseUrl(url).root.children['primary']?.toString() ?? '';

    return path(next) === path(this.router.url);
  }

  /** A page's `?return=`, if it has one worth following. */
  private returnOf(url: string): string {
    const back = this.router.parseUrl(url).queryParams['return'];
    return typeof back === 'string' ? safeReturn(back, '') : '';
  }

  /** Compared as the router writes them: a `?return=` is hand-written. */
  private sameUrl(url: string, back: string): boolean {
    return back !== '' && this.router.parseUrl(url).toString() === this.router.parseUrl(back).toString();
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
