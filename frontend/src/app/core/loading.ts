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
  private pending = 0;
  private shownAt = 0;
  private hideTimer?: ReturnType<typeof setTimeout>;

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
