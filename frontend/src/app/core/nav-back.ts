import { Injectable, computed, inject, signal } from '@angular/core';
import { NavigationEnd, NavigationStart, Router } from '@angular/router';

/** What this keeps on each of the tab's own history entries. */
interface Depth {
  /** How many entries of the app are behind this one. */
  vpBack?: number;
}

/**
 * The way back to the page before [246]: the arrow beside the search in the
 * bar, which a card draws (app.html).
 *
 * It goes back through the **browser's** history and not to an address worked
 * out from this one, for the two things only history knows: where the reader
 * actually came from (a list, the calendar, an owner's card, a search), and
 * how far down they had read it — `history.back()` is a popstate, which is
 * what ScrollMemory puts the page back by.
 *
 * So the one question here is whether there **is** a page of the app behind
 * this one: `history.back()` on the first page of a tab leaves VetPal
 * altogether, which is not what an arrow inside the app may do. `history.length`
 * cannot answer it (it counts whatever the tab did before it ever reached us)
 * and counting navigations cannot either (a `replaceUrl` is a navigation that
 * pushes nothing, and the lists, the calendar and the sheets all use it on
 * purpose). So each entry is **stamped** with its own depth as it is arrived
 * at: an entry that comes back without one was pushed by somebody else — or by
 * a replace, which keeps the depth it replaced — and one that comes back with
 * one is an entry of ours being revisited, forwards or backwards, at the depth
 * it always had. A stamp lives in `history.state`, so it survives a reload of
 * a page deep in the trail and the arrow goes on working there.
 *
 * The stamp is written **beside** the router's own state and never over it
 * (`{...history.state}`): Angular keeps its `navigationId` there and reads it
 * back on every popstate.
 */
@Injectable({ providedIn: 'root' })
export class NavBack {
  private router = inject(Router);
  /** How many entries are behind the one open; -1 until the first page has arrived. */
  private depth = signal(-1);
  /** Whether the navigation under way replaces the entry it is on instead of pushing one. */
  private replacing = false;

  /** Whether there is a page of the app behind this one to go back to. */
  readonly canGoBack = computed(() => this.depth() > 0);

  start(): void {
    this.router.events.subscribe(e => {
      if (e instanceof NavigationStart) {
        this.replacing = this.router.getCurrentNavigation()?.extras.replaceUrl === true;
      } else if (e instanceof NavigationEnd) {
        this.arrived();
      }
    });
  }

  /**
   * Where the whole page before it goes: back if there is one, and otherwise to
   * `fallback` — the address the page itself says it belongs under, since an
   * arrow that does nothing is worse than one that goes somewhere sensible.
   */
  back(fallback: string): void {
    if (this.canGoBack()) history.back();
    else void this.router.navigateByUrl(fallback);
  }

  /** The entry just arrived at: how deep it is, and its stamp if it has none. */
  private arrived(): void {
    const stamped = (history.state as Depth | null)?.vpBack;
    const depth = typeof stamped === 'number' ? stamped
      // The first page of the tab is the bottom of the trail; a replace stays
      // where it was, because it took the place of the entry that was there.
      : this.depth() < 0 ? 0 : this.depth() + (this.replacing ? 0 : 1);
    this.depth.set(depth);
    if (stamped !== depth) history.replaceState({ ...history.state, vpBack: depth }, '');
  }
}
