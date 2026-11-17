import { Component, NgZone, OnDestroy, inject, signal } from '@angular/core';
import { I18n } from '../core/i18n';
import { Icon } from './icons';

/**
 * How far down the page has to be read before the button is offered, in
 * pixels: **any** of it. The button is there from the first notch of a wheel,
 * because a threshold is a rule the reader cannot see — 300px of waiting read
 * as the button turning up late and at random rather than as a page being
 * long enough to deserve one. It costs nothing to offer early: the button is
 * 44px in a corner nothing else is drawn in, and the page it offers to go
 * back to is one the reader has by then left.
 */
const SHOW_AT = 0;
/** The ride up: never shorter than this, never longer, and in between by how far there is to go. */
const MIN_MS = 400;
const MAX_MS = 1000;
/** How long a pixel of the way is worth, which is what puts the ride between the two. */
const MS_PER_PX = 0.6;

/**
 * **Linear**: the page moves at one speed from the first frame to the last.
 * It was eased at both ends first, and the slow start read as the button not
 * having worked — a third of the ride went by with the page barely moving,
 * which on a press is a delay and not a flourish. What makes this smooth is
 * not a curve but that it is a ride at all and not a jump, and that it begins
 * the instant it is asked to. Written out rather than given to CSS because
 * `window.scrollTo` is not a property and so cannot be given a `transition`.
 */
const ease = (t: number): number => t;

/**
 * The way back to the top of a page [246]: a round button floating over its
 * lower right corner, drawn only once there is something above the fold to go
 * back to, and nothing on it but the arrow.
 *
 * The clinic's long pages are long for good reasons — a patient's card with
 * every section open, a list of a year's entries, the ward's sheet — and the
 * top of each of them is where the heading, the buttons and the search are.
 * It is **not** the bar's job: the bar is sticky and already on the screen, so
 * a reader who has scrolled is looking at it and has nothing to scroll to.
 *
 * The corner, not the middle: the lower right is where a thumb is on a phone
 * and where nothing of a page's own is drawn, and it keeps clear of the flash
 * bar's × and of a card's own save row.
 *
 * It is the **window** that is scrolled and nowhere else, which is what the
 * whole app scrolls; the two panes that scroll inside themselves (the DICOM
 * viewer, a dialog) draw no frame of the app's at all.
 */
@Component({
  selector: 'app-scroll-top',
  imports: [Icon],
  template: `
    @if (shown()) {
      <button type="button" class="scroll-top no-print" [title]="i18n.t('Back to top')"
              [attr.aria-label]="i18n.t('Back to top')" (click)="toTop()">
        <app-icon name="arrow-up" [size]="20" />
      </button>
    }
  `,
})
export class ScrollTop implements OnDestroy {
  protected i18n = inject(I18n);
  private zone = inject(NgZone);
  /** Whether the page has been read far enough down for the button to be worth drawing. */
  protected shown = signal(false);
  /** The frame the next look at the scroll position is waiting for. */
  private frame?: number;
  /** The frame the ride up is waiting for. */
  private riding?: number;
  private offScroll?: () => void;
  private unwatch?: () => void;

  constructor() {
    // Outside Angular, and a frame at a time: a scroll handler inside the zone
    // runs change detection over the whole page on every wheel notch, for the
    // sake of one boolean. The signal is what brings the app back in, and only
    // when the answer has actually changed.
    this.zone.runOutsideAngular(() => {
      const look = (): void => {
        if (this.frame !== undefined) return;
        this.frame = requestAnimationFrame(() => {
          this.frame = undefined;
          this.shown.set(window.scrollY > SHOW_AT);
        });
      };
      window.addEventListener('scroll', look, { passive: true });
      this.offScroll = () => window.removeEventListener('scroll', look);
      look(); // a page opened part-way down: ScrollMemory puts it back there
    });
  }

  ngOnDestroy(): void {
    this.offScroll?.();
    this.stopRide();
    if (this.frame !== undefined) cancelAnimationFrame(this.frame);
  }

  /** Up to the top at one speed — or straight there for a reader who has asked for no motion. */
  protected toTop(): void {
    const from = window.scrollY;
    this.stopRide();
    if (from <= 0) return;
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) {
      window.scrollTo({ top: 0, left: 0, behavior: 'instant' });
      return;
    }
    const ms = Math.min(MAX_MS, Math.max(MIN_MS, from * MS_PER_PX));
    // The clock starts on the **first frame**, not on the press. A frame's
    // timestamp is the moment that frame began, which is already a frame or
    // more after the click was handled — measured from the press, the very
    // first thing drawn was the page some way up the ride, and a linear ride
    // starts with a visible tick. Measured from the frame itself, the first
    // one is `t = 0`, which asks for the position the page is already at, and
    // the page moves from there.
    let started: number | undefined;
    const step = (now: number): void => {
      started ??= now;
      const t = Math.min(1, (now - started) / ms);
      // `behavior: 'instant'` on every write, and it is the whole of what
      // makes this a ride and not a chase [246]. Bootstrap's reboot sets
      // `:root { scroll-behavior: smooth }` (under `prefers-reduced-motion:
      // no-preference`), and a `scrollTo` that does not say otherwise takes
      // that value — so each frame's target was itself **animated**, the
      // browser easing towards a mark that had already moved on. What was
      // drawn was the chase and not the tween: it crawled away from the foot
      // of the page, caught up through the middle and arrived late, which is
      // exactly «starts slowly and then accelerates», and it is why a 180 ms
      // ride measured 600. 'instant' and not 'auto', which resolves to the
      // stylesheet's value and is what the two-argument call means.
      window.scrollTo({ top: Math.round(from * (1 - ease(t))), left: 0, behavior: 'instant' });
      if (t < 1) this.riding = requestAnimationFrame(step);
      else this.stopRide();
    };
    // Anything the reader does themselves while the page is on its way — a
    // wheel, a swipe, a key — hands it back to them at once, as it does while
    // a page's position is being restored (core/scroll-memory.ts).
    this.watch();
    this.riding = requestAnimationFrame(step);
  }

  private watch(): void {
    const give = (): void => this.stopRide();
    const opts = { passive: true, capture: true };
    for (const type of ['wheel', 'touchmove', 'keydown']) window.addEventListener(type, give, opts);
    this.unwatch = () => {
      for (const type of ['wheel', 'touchmove', 'keydown']) window.removeEventListener(type, give, opts);
    };
  }

  private stopRide(): void {
    if (this.riding !== undefined) cancelAnimationFrame(this.riding);
    this.riding = undefined;
    this.unwatch?.();
    this.unwatch = undefined;
  }
}
