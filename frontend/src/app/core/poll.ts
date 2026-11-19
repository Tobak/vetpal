import { DestroyRef, inject } from '@angular/core';

/**
 * How often a page that is **waiting** for an answer it has just asked for
 * asks again: the owner's card and the owners list, where the clinic has sent
 * a confirmation link and the mark beside the address is the thing that has to
 * turn. Both gate the asking on such a link being out, so a page with nothing
 * outstanding on it makes no request at all.
 */
export const CONFIRM_POLL_MS = 15_000;

/**
 * And how often a page that is **not** waiting, but would show the answer,
 * asks: the calendar, whose email buttons are greyed out for an unconfirmed
 * address, and the owners' portal, where a vet may book an hour or share a
 * file at any hour of any day. Nobody is standing on these pages holding their
 * breath — the clinic sends the link from the owner's own card and an owner has
 * nothing to wait for — so the question is asked seldom and `askOnReturn` does
 * the rest.
 */
export const SLOW_POLL_MS = 60_000;

/**
 * The least time between two askings, however many times the reader comes and
 * goes. Clicking out of the window and back in is a return like any other, and
 * somebody moving between two windows does it repeatedly.
 *
 * It is the **default** floor and not a law [327]: it was written for
 * page-sized questions, where asking again before the last answer is back
 * costs something. A caller whose question is one indexed read of a few small
 * rows — the chat's poll, which exists precisely to be quicker than this —
 * says its own floor, and takes the whole of that argument with it.
 */
const AT_MOST_EVERY_MS = 5_000;

/**
 * Ask again whenever the page is **come back to** — and at no other time.
 * Nothing runs while nobody is reading, so a page left open all day costs
 * exactly nothing, which is the whole reason to prefer this to a timer.
 *
 * It answers most of what a timer would: a clinic switches tabs to ring the
 * owner and comes back, an owner switches tabs to read the mail and comes
 * back. What it cannot catch is a change arriving while the reader is already
 * looking at the page — for which `pollWhileVisible` adds an interval, and
 * only where that is worth paying for.
 *
 * Must be called from an injection context (a constructor), which is where
 * every caller calls it; the listeners go on the page's own destruction.
 *
 * The gate — whether there is anything worth asking about at all — belongs to
 * the caller and lives inside `ask`, since only the page knows what it is
 * waiting for.
 */
export function askOnReturn(ask: () => unknown): void {
  watch(once(ask));
}

/**
 * The same, and an interval besides, so a change is also seen by a reader who
 * never looks away. A hidden tab still asks nothing: the timer fires and falls
 * straight through.
 *
 * Worth it only where the answer is cheap to ask for. What a page costs per
 * question decides it, and the costs are far apart: one row of a table
 * (shared/record-table.ts) is a single primary-key lookup, a portal page about
 * six queries, and the dashboard around twenty-five — seventeen of them a
 * COUNT per Registry table — which is why the dashboard takes `askOnReturn`
 * alone. Its counters are not what the question is about.
 *
 * `atMostEvery` is the floor under `every`, and a caller asking for less than
 * `AT_MOST_EVERY_MS` has to say so on purpose: the chat polls at three
 * seconds [327], which is below the default and is the whole point of it —
 * one indexed read of what is newer than an id, almost always nothing.
 */
export function pollWhileVisible(ask: () => unknown, every: number, atMostEvery = AT_MOST_EVERY_MS): void {
  const run = once(ask, atMostEvery);
  const timer = setInterval(run, every);
  inject(DestroyRef).onDestroy(() => clearInterval(timer));
  watch(run);
}

/**
 * **Two** events, not one, and the second is the one that is easy to miss:
 * `visibilitychange` fires when a tab is hidden behind another tab of its own
 * window, and says nothing at all when a window loses or regains the focus of
 * the machine. A reader with two windows side by side, or one who switches
 * applications, never leaves `visibilityState` of `'visible'` — so a page that
 * listened for that alone would sit there unchanged however many times it was
 * come back to. The dashboard is where this showed: with an interval beside it
 * the gap is covered within fifteen seconds and invisible, and the dashboard
 * has no interval on purpose, so the event has to be right.
 *
 * `window`'s own `focus` answers the other half. Both may fire for one return,
 * which `once` below is what makes harmless.
 */
function watch(run: () => void): void {
  document.addEventListener('visibilitychange', run);
  window.addEventListener('focus', run);
  inject(DestroyRef).onDestroy(() => {
    document.removeEventListener('visibilitychange', run);
    window.removeEventListener('focus', run);
  });
}

/**
 * One asking at a time, and not twice within AT_MOST_EVERY_MS: the two events
 * above can both report one return, a reader may click in and out of the
 * window, and the answer to a page-sized question takes long enough that
 * another could be asked while it is on its way.
 */
function once(ask: () => unknown, atMostEvery = AT_MOST_EVERY_MS): () => void {
  let asking = false;
  let asked = 0;

  return () => {
    const now = Date.now();
    if (asking || document.visibilityState !== 'visible' || now - asked < atMostEvery) {
      return;
    }
    [asking, asked] = [true, now];
    void Promise.resolve(ask()).finally(() => {
      asking = false;
    });
  };
}
