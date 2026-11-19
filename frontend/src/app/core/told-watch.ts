import { effect, inject, untracked } from '@angular/core';
import { NavCounts } from './nav-counts';

/**
 * **Somebody else here has told an owner something** [333] — do your page
 * again.
 *
 * A clinic's people share its records (`Tenant`), so telling an owner is one
 * of the acts one person does and the others must see: reception sends the
 * day's reminders while a vet has the calendar open, and that calendar went
 * on offering «Send» for messages already gone, under a tick that never
 * arrived. The vet presses it, and the owner is written to twice — which is
 * the one mistake this whole part of the app is careful about, a message not
 * being taken back.
 *
 * **There is nothing to push with.** No broadcasting is installed and the
 * server runs PHP under mod_php, where a held connection holds an Apache
 * worker (SKILLS §3), so a page that wants to know asks — and the asking is
 * already paid for. `GET /nav-counts` is read by every open page on a slow
 * timer for the badges and the meters, and it now carries one more figure:
 * how often this practice has told an owner anything
 * (`App\Services\NotifyService::told`). This watches that figure and calls
 * `again` when it has **moved**, which is the only thing the number is for —
 * it is compared with itself and never drawn, so what it counts does not
 * matter.
 *
 * So the cost of the feature is **nothing at all** until somebody sends: no
 * request of its own, ever, on any page. When somebody does, each open page
 * re-reads its own payload once — and once however many messages went, since
 * a day sent at once moves the figure many times between two polls and this
 * sees one move.
 *
 * The first figure is **not** a move. A page that re-read itself the moment
 * it learned the number would read everything twice on every load, for news
 * that is as old as the room. Null is the same silence said differently —
 * the answer has not come yet, or this reader has no clinic to be told about
 * — and it puts the watch back to knowing nothing rather than counting as a
 * change, so signing out and in again does not look like a message.
 *
 * `again` is called **untracked**: it goes and re-reads a payload, which
 * touches a page's own signals, and none of that belongs to this effect.
 *
 * Called from a component's constructor (an injection context), beside its
 * `pollWhileVisible`, and dies with the component.
 */
export function watchTold(again: () => void): void {
  const counts = inject(NavCounts);
  /** The last figure this page has acted on; null while it knows none. */
  let seen: number | null = null;

  effect(() => {
    const now = counts.told();
    if (now === null) {
      seen = null;

      return;
    }
    const moved = seen !== null && now !== seen;
    seen = now;
    if (moved) {
      untracked(again);
    }
  });
}
