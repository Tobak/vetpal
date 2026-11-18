import { HttpContextToken } from '@angular/common/http';
import { Injectable, signal } from '@angular/core';

/**
 * Requests marked with this run in the background (prefetching calendar
 * weeks, "load more" in lists) and don't show the loading screen.
 */
export const BACKGROUND = new HttpContextToken<boolean>(() => false);

/** Once shown, the screen stays at least this long, so it never blinks. */
const MIN_VISIBLE_MS = 250;
/** Back-to-back loads (a record, then its dropdown options) keep the screen up in between. */
const HIDE_GRACE_MS = 80;

/**
 * Drives the loading screen: it appears at once when a (foreground) API
 * request starts — so a page is never seen half-loaded — and goes away when
 * all have finished, after a minimum time and a short grace period.
 */
@Injectable({ providedIn: 'root' })
export class Loading {
  readonly visible = signal(false);
  /**
   * Whether **anything at all** is being fetched now [293] — a background
   * request as much as a foreground one, and with none of the screen's own
   * patience, which keeps it up a quarter of a second so that it never blinks.
   * The screen is one question («is the reader waiting on us?») and this is
   * another («is an answer still on its way?»), and a part of a card waiting
   * for its first rows asks the second: a patient's files are fetched in the
   * background, for the same reason the screen exists — nothing of the page
   * is missing while they come — and the part opening on them is waiting all
   * the same.
   */
  readonly busy = signal(false);
  private pending = 0;
  private inFlight = 0;
  private shownAt = 0;
  private hideTimer?: ReturnType<typeof setTimeout>;

  /** A request of any kind begins: `busy` is every one of them. */
  began(): void {
    this.inFlight++;
    this.busy.set(true);
  }

  /** And ends. */
  ended(): void {
    this.inFlight = Math.max(0, this.inFlight - 1);
    if (this.inFlight === 0) this.busy.set(false);
  }

  start(): void {
    this.pending++;
    clearTimeout(this.hideTimer);
    if (!this.visible()) {
      this.visible.set(true);
      this.shownAt = Date.now();
    }
  }

  stop(): void {
    this.pending = Math.max(0, this.pending - 1);
    if (this.pending > 0) return;
    clearTimeout(this.hideTimer);
    const wait = Math.max(HIDE_GRACE_MS, MIN_VISIBLE_MS - (Date.now() - this.shownAt));
    this.hideTimer = setTimeout(() => {
      if (this.pending === 0) this.visible.set(false);
    }, wait);
  }
}
