/**
 * **A box that folds open and away, and the scroll that rides along with it.**
 *
 * The rail's groups [286]–[290] and a card's folding parts [293] are the same
 * movement in two places: one grid row growing from `0fr` to what is in it over
 * `--fold-ms`, and the thing it is read in scrolled **just far enough to hold
 * it** — down only until the last of it is in, never past the heading that was
 * pressed, and not at all for a fold already whole on screen. Only **where**
 * it is read differs: the rail's own list for a group (`.main-nav`), the page
 * itself for a part of a card. So the measuring and the nudging are written
 * once, here, and each caller says which band its fold is read in.
 */

/**
 * How long a fold takes to open or away — **the stylesheet's own figure**,
 * read once, so the halves of one movement cannot drift apart
 * [288]: the fold is the CSS animation's, the scrolling that rides along with
 * it and the moment a box on its way out is taken out of the page are the
 * app's, and all three are the same length by construction. Read lazily
 * because the first call happens long after the stylesheet is there, and kept,
 * because it cannot change under a running app.
 *
 * **A fold has the time its own movement wants** [293]: the rail's groups take
 * `--fold-ms`, a card's parts the slower `--fold-card-ms`, because a group is
 * a hundred pixels of items at the side of the page and a part is six hundred
 * of rows under the reader's eye — the same clock over that much more ground
 * reads as a snap. One figure per kind, each of them the stylesheet's.
 */
const times = new Map<string, number>();

export function FOLD_MS(prop = '--fold-ms'): number {
  let ms = times.get(prop);
  if (ms === undefined) {
    // In seconds or in milliseconds: the stylesheet is written in `ms` and the
    // build's minifier rewrites it to `.3s`, which read as a figure alone is
    // a third of a millisecond — a box would be taken out of the page before
    // the first frame of the fold.
    const token = getComputedStyle(document.documentElement).getPropertyValue(prop).trim();
    const figure = parseFloat(token);
    ms = figure > 0 ? (token.endsWith('ms') ? figure : figure * 1000) : 300;
    times.set(prop, ms);
  }

  return ms;
}

/** The space an element keeps under it, which is part of what it takes up and is in no height. */
export function below(el: HTMLElement): number {
  return parseFloat(getComputedStyle(el).marginBottom) || 0;
}

/** The band a fold is read in: where it is on the screen, and how it is scrolled. */
export interface Band {
  /** Its top edge, in the same coordinates as `getBoundingClientRect`. */
  top(): number;
  /** How tall it is. */
  height(): number;
  /** Scroll it by this much, at once — never smoothly (see `followFold`). */
  by(px: number): void;
}

/** A box that scrolls what is inside it: the rail's list of items. */
export function bandOf(box: HTMLElement): Band {
  return {
    top: () => box.getBoundingClientRect().top + box.clientTop,
    height: () => box.clientHeight,
    by: px => box.scrollBy({ top: px, behavior: 'instant' }),
  };
}

/**
 * The page itself, **under whatever is stuck over the top of it**: the navbar
 * and the bars below it (`.app-top`, `.portal-top`) are drawn over the page
 * and not beside it, so a heading held at the window's own top edge would be
 * held underneath them and the reader would be shown a part of a card whose
 * headline is behind the bar.
 */
export function pageBand(): Band {
  const over = (): number => {
    const bar = document.querySelector<HTMLElement>('.app-top, .portal-top');
    // Only what is actually over the page, and never more than half of it: a
    // sticky bar is at the top or it is nothing to stand clear of.
    return Math.min(Math.max(bar ? bar.getBoundingClientRect().bottom : 0, 0), window.innerHeight / 2);
  };

  return {
    top: over,
    height: () => document.documentElement.clientHeight - over(),
    by: px => window.scrollBy({ top: px, behavior: 'instant' }),
  };
}

/**
 * **Glide a scrolling box by `px`** — `glideToTop`'s movement for a box of
 * its own rather than the page: over `ms`, easing in and out, clamped to what
 * the box can scroll. Stops the moment the box is anywhere other than where
 * its own last step left it (the reader scrolling takes it over) or `ours()`
 * says a newer ask has. Instant under reduced motion.
 */
export function glideBy(box: HTMLElement, px: number, ms: number, ours: () => boolean = () => true): void {
  const from = box.scrollTop;
  const to = Math.min(Math.max(0, from + px), Math.max(0, box.scrollHeight - box.clientHeight));
  if (matchMedia('(prefers-reduced-motion: reduce)').matches || Math.abs(to - from) < 2) {
    box.scrollTo({ top: to, behavior: 'instant' });
    return;
  }
  const start = performance.now();
  let left = from;
  const step = (now: number): void => {
    if (!ours() || Math.abs(box.scrollTop - left) > 1) return;
    const t = Math.min(1, (now - start) / ms);
    const eased = t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2;
    box.scrollTo({ top: Math.round(from + (to - from) * eased), behavior: 'instant' });
    left = box.scrollTop;
    if (t < 1) requestAnimationFrame(step);
  };
  requestAnimationFrame(step);
}

/** The gap a box brought to the top of the page keeps between itself and the bar over it. */
const CLEAR_PX = 12;

/**
 * **Put `el` at the top of the page** — under the bar stuck over it and not
 * behind it, which is the whole reason this is not `scrollIntoView({ block:
 * 'start' })`: that holds an element at the **window's** top edge, and here
 * the window's top edge is the navbar. `pageBand()` already knows where the
 * page really begins, so the two readings cannot drift apart.
 *
 * Instant, as every scroll of ours is (see `followFold`), and it clamps by
 * itself where there is not page enough below to bring the box that far up.
 */
export function toTop(el: HTMLElement): void {
  const page = pageBand();
  page.by(el.getBoundingClientRect().top - page.top() - CLEAR_PX);
}

/**
 * **Glide `el` to the top of the page** [389] — where `toTop` puts it, but
 * over `ms` and easing in and out, for the one place a scroll of ours is
 * asked to be seen: a meter in the bar opening its card on the profile page.
 * Stops the moment the page is anywhere other than where its own last step
 * left it — the reader scrolling takes it over — or `ours()` says a newer
 * ask has. Instant under reduced motion.
 */
export function glideToTop(el: HTMLElement, ms: number, ours: () => boolean = () => true): void {
  const page = pageBand();
  const from = window.scrollY;
  const most = Math.max(0, document.documentElement.scrollHeight - window.innerHeight);
  const to = Math.min(Math.max(0, from + el.getBoundingClientRect().top - page.top() - CLEAR_PX), most);
  if (matchMedia('(prefers-reduced-motion: reduce)').matches || Math.abs(to - from) < 2) {
    window.scrollTo({ top: to, behavior: 'instant' });
    return;
  }
  const start = performance.now();
  let left = from;
  const step = (now: number): void => {
    if (!ours() || Math.abs(window.scrollY - left) > 1) return;
    const t = Math.min(1, (now - start) / ms);
    const eased = t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2;
    window.scrollTo({ top: Math.round(from + (to - from) * eased), behavior: 'instant' });
    left = window.scrollY;
    if (t < 1) requestAnimationFrame(step);
  };
  requestAnimationFrame(step);
}

/** One movement: what is opening, what is folding away with it, and where both are read. */
export interface Folding {
  /** What is opening: the heading that was pressed and the box growing under it. */
  open: { head: HTMLElement; fold: HTMLElement } | null;
  /**
   * What is folding away, where anything is, and the space that box keeps
   * under it — part of what it takes up and in no height of it.
   */
  shut: { fold: HTMLElement; under: () => number } | null;
  /** The band the fold has to fit into. */
  seen: Band;
  /** Whether this is still the movement to hold: a second press takes it over. */
  ours: () => boolean;
  /** Said once, the moment the shutting fold is worth nothing at all. */
  gone?: () => void;
  /**
   * Asked **after** each nudge, never before it: whether there is anything
   * left to bring into view. A fold taller than the band is one — its heading
   * stands on the top edge and the rest is read by scrolling — and what is
   * behind the question is that a fold does not stop growing when the movement
   * ends: a card's part goes on loading rows as it is read [277], and every
   * batch of them would otherwise pull the page back up. Asked after the nudge
   * because the frame in which it first comes true is the frame that puts the
   * heading on that edge, and in a throttled tab it can be the first one.
   */
  done?: () => boolean;
}

/**
 * **One effect for both halves of the movement** [290]: what is opening and
 * what is folding away are watched together, scrolled together and ended
 * together, because they are one thing happening to one band and not two
 * things that happen to take the same time. What was two — a `ResizeObserver`
 * on the opening and a timer on the closing — stopped at the opening's own
 * end, so the last frames of the fold above went uncorrected; and the leaving
 * box left the page by the clock rather than when it had actually gone. Now a
 * single observer watches whichever of the two is there, the scroll is worked
 * out again on any frame in which **either** moves, `gone` is said the moment
 * the leaving fold is worth nothing, and the watching ends when the one has
 * grown and the other has gone.
 *
 * It scrolls as **little** as it can — down only until the last of what opened
 * is in, and never past the heading itself, so a fold taller than the band is
 * read from its top and not from its middle. Something already whole on screen
 * moves nothing at all.
 *
 * It **follows the fold down** rather than jumping to where the box will be: a
 * `ResizeObserver` on the folding box scrolls by what has grown, on each frame
 * of the growth, so the motion the reader sees is the unfolding itself and the
 * last of it is in view the moment there is anything to see. Each nudge is
 * `instant` for exactly that reason — the easing is the fold's, and a smooth
 * scroll retargeted every frame would be a second animation chasing the first
 * [246].
 *
 * **What is held still is the heading's place on the screen**, and never a
 * figure in the band's own scroll [289]. A fold opened while another is folding
 * away has that other one's height disappearing above it, so the same heading
 * stands at a different place in the list on every frame — and a target worked
 * out from the list therefore drifted upwards by exactly the leaving fold's
 * height while the growth pushed the other way, which the band's end then
 * clamped: the scroll went down and came back up, and that little shudder at
 * the end is what a reader saw. Read as a **seat** instead, the sum comes out
 * the same on every frame however much has gone from above it: the clamp a
 * band's end puts on a scroll is agreed with rather than argued with, because
 * it is holding the very same thing. It is also why a nudge is a `scrollBy` of
 * the difference and not a `scrollTo` of a figure — the difference is measured
 * again every frame, so whatever the end did to the last one is already in it.
 *
 * **But the seat is a band and not a place** [290], and what is folding away
 * counts as already gone. Holding the pressed heading at the one place it was
 * pressed means pushing it back **down** when the box above it folds away —
 * the rise it was going to make anyway, paid for by scrolling everything up
 * and paid back a few frames later when the arriving content wants the room.
 * So nothing is asked while the heading is somewhere between **down to where
 * what is arriving under it needs the room** and **up to the top edge**, and
 * what counts as the top edge is the fold still to go above it: the heading
 * rides that down for free, the two folds being one movement rather than one
 * movement and a thing happening to it.
 *
 * Three things about the measurement, each of them learned the hard way:
 *
 * - The caller measures **after the render** (`afterNextRender`) and not in a
 *   `requestAnimationFrame` of its own, which runs **before** the box is in
 *   the page: the first version measured a fold that did not exist yet and
 *   moved nothing.
 * - The room asked for is the one the fold takes up **now** and not the one
 *   its content will add up to: the two end in the same place, and the one
 *   that reads the fold is the one that arrives there with it.
 * - And it cannot be asked **once**, however late, because a scroll is clamped
 *   to what there is to scroll **at the moment it is asked for**: while the
 *   content is folded the band is shorter than it is about to be, so an early
 *   ask is cut short (measured on the rail: 20.7px of the last item left under
 *   the edge) and a late one depends on knowing when late is. Two things were
 *   tried and thrown away — waiting for the fold's own animation
 *   (`getAnimations()` is empty on a box the browser has not styled yet, and
 *   in a throttled tab its `finished` never settles) and a timer of `FOLD_MS`,
 *   which in that same tab fired while the fold was still 10px tall. What the
 *   fold is actually doing is a thing the browser will tell us, so it is asked.
 *
 * Nothing here asks whether the fold has **finished**, either: a box is told
 * to measure itself only when it has changed, so the last frame of the growth
 * is the last callback and after it there is nothing to correct. Everything
 * stops the moment `ours` turns false — the reader has pressed again, or has
 * taken the scroll into their own hands — and the observer gives up by itself
 * after the folds have had many times their own time to finish.
 */
export function followFold({ open, shut, seen, ours, gone, done }: Folding): void {
  if (!open && !shut) return;
  /** Where a heading is **on the screen**: its top edge, down from the band's own. */
  const seat = (el: HTMLElement): number => el.getBoundingClientRect().top - seen.top();
  // What is still above the pressed heading and is **certainly going**: the
  // fold on its way out, when it is above this one. The heading rides it down
  // for nothing, so the band is not asked to pay for that rise.
  const over = !!open && !!shut && !!(open.head.compareDocumentPosition(shut.fold) & Node.DOCUMENT_POSITION_PRECEDING);
  const going = (): number => (over && shut ? shut.fold.getBoundingClientRect().height + shut.under() : 0);
  // The share of it the heading may ride down: all of it where that still
  // leaves the heading in the band, and exactly as much as lands it on the top
  // edge where it does not — so a heading the leaving box would carry over the
  // top comes down with the fold instead of being pulled back in one step the
  // moment it is pressed.
  const went = going();
  const share = went > 0 && open ? Math.max(Math.min(seat(open.head) / went, 1), 0) : 0;
  const show = (): void => {
    if (!open) return;
    const takes = open.head.offsetHeight + below(open.head) + open.fold.getBoundingClientRect().height;
    // The band the heading is kept inside, and nowhere in particular within
    // it: down to make room for what is arriving under it, up to keep it off
    // the top edge, and not at all between the two.
    const low = going() * share;
    const high = Math.max(seen.height() - takes, low);
    const at = seat(open.head);
    const off = at - Math.min(Math.max(at, low), high);
    if (Math.abs(off) >= 0.5) seen.by(off);
  };
  let out = !shut;
  const folding = new ResizeObserver(() => {
    // Pressed again, or scrolled by hand: this band is somebody else's to hold.
    if (!ours()) return folding.disconnect();
    show();
    if (done?.()) folding.disconnect();
    // And the leaving box is out of the page the moment its fold is worth
    // nothing — the same effect, on the same frame, rather than a clock of
    // its own.
    if (!out && shut && shut.fold.getBoundingClientRect().height < 1) {
      out = true;
      gone?.();
    }
  });
  if (open) folding.observe(open.fold);
  if (shut) folding.observe(shut.fold);
  // The cap is what ends the watching: a fold that never finishes at all (a
  // tab put in the background mid-animation, where a frame can be a second
  // apart) leaves nothing behind watching a band nobody is folding.
  setTimeout(() => folding.disconnect(), FOLD_MS() * 25);
}
