import { Component, ElementRef, Injector, afterNextRender, computed, effect, inject, input, output, signal, untracked, viewChild } from '@angular/core';
import { Band, FOLD_MS, followFold, pageBand } from '../core/fold';
import { Loading } from '../core/loading';

let nextId = 0;

/**
 * **The page has one movement at a time** [293], whichever part it belongs to:
 * a press anywhere takes the scroll over and whatever was watching gives it up.
 * A part's own content goes on arriving long after the fold has run — a related
 * list loads when it is opened [194] and goes on loading as it is read [277] —
 * and a watcher left over from the part before would go on holding **its**
 * headline against a page the reader has moved on from: measured, a card with
 * the appointments open and the history pressed under them asked for 1377.3
 * down and 589.7 **up** in the same frame, the second of them an older part
 * pulling its own headline back to the top edge.
 */
let moving = 0;

/** The reader's own hand on the page: what hands a movement back to them [246]. */
const HANDS = ['wheel', 'touchmove', 'keydown'];
/** How long a part drawn for the first time waits to see anything fetched at all. */
const ASKED_MS = 200;
/** And how long it waits for what was fetched to arrive, for a line that never answers. */
const PATIENCE_MS = 6000;

/**
 * A part of a record's card under a headline: the record's own fields, each
 * section of them, its files, each list of related records.
 *
 * A part folds away (▾ / ▸) and starts **folded** on a saved record — the
 * card opens as a list of its parts and the reader opens what they came for
 * — and **open** on a new one, where everything is still to be filled in.
 * Two kinds don't fold, and then the headline is plain text with no arrow to
 * press: one the card itself holds open (`foldable` false — Details,
 * everywhere but a patient's card, where little else is on the card to open),
 * and one holding an empty required field (`keepOpen`), which folded away
 * would make the browser refuse to save without saying why.
 *
 * Folded content stays in the page (hidden) — but a part whose content costs a
 * request can be left out of it until it is opened, which is what `opened`
 * says (`pages/edit-page.html`: the related lists, the files and the weight
 * chart). The number in the headline is then **not** the content's to report
 * any more, which is why a card is handed its children's counts with the
 * record itself (`?children=1`).
 *
 * **It opens the way a group of the rail opens** [293], because they are the
 * same thing to press and were two things to watch: one grid row growing from
 * `0fr` to what is in it over `--fold-ms`, and the page scrolled just far
 * enough to hold what arrived — down only until the last of it is in, never
 * past the headline that was pressed, and not at all for a part already whole
 * on screen. A card's parts stand at the foot of a long page and each opens
 * **in place**, exactly as the rail's groups do, so pressing «Επισκέψεις» at
 * the bottom of a patient's card used to turn an arrow and draw a table nobody
 * could see. The measuring and the nudging are `core/fold.ts`'s and the rail's
 * own; what is this file's is the box, the headline and the states below.
 */
@Component({
  selector: 'app-section',
  template: `
    @if (heading()) {
      <h2 #head class="h5 section-head">
        @if (folds()) {
          <button type="button" [attr.aria-expanded]="shown()" [attr.aria-controls]="bodyId" (click)="fold()">
            <span class="fold-arrow" aria-hidden="true">{{ shown() ? '▾' : '▸' }}</span>
            {{ heading() }}
            @if (count() !== null) {
              <small class="muted">({{ count() }})</small>
            }
            @if (badge()) {
              <span class="badge text-bg-warning ms-2">{{ badge() }}</span>
            }
          </button>
        } @else {
          <span class="section-plain">
            {{ heading() }}
            @if (count() !== null) {
              <small class="muted">({{ count() }})</small>
            }
          </span>
        }
      </h2>
    }
    <!-- The box that folds, and the content inside it: the animation is on the
         wrapper and the clipping on the child, which is the one way a box whose
         height nobody knows is animated open (.section-fold in styles.css).
         A part on its way out is **kept in the page** for as long as the fold
         takes — hidden is what it ends in and not how it goes — and is inert
         while it does, so the fields a reader has just folded away are a tab
         stop for nobody, read by no screen reader and no stop of the arrows'
         own grid (core/key-nav.ts) on their way out.
         A part being **drawn for the first time** waits in the same box at no
         height at all (waiting): its content is in the page and laid out, so
         what it will be worth is known the moment its rows are here, and
         nothing of it is seen, reachable or read until it unfolds. -->
    <div #box class="section-fold" [class.opening]="opening()" [class.shutting]="shutting()"
         [class.waiting]="waiting()" [hidden]="!shown() && !shutting()"
         [attr.inert]="shutting() || waiting() ? '' : null">
      <div class="section-body" [id]="bodyId">
        <ng-content />
      </div>
    </div>
  `,
})
export class Section {
  /** Empty: no headline, and never folded. */
  readonly heading = input('');
  /** Shown beside the headline, e.g. the number of related records. */
  readonly count = input<number | null>(null);
  /**
   * What is **wrong** with what is inside, in a word, on an amber pill beside
   * the headline: how many of the lines pet.gov.gr asks for this animal has
   * not got [293]. A count says how much is in a part and this says what the
   * reader would open it for, which is why it is not the same input.
   */
  readonly badge = input('');
  /** Whether this part folds at all: a card holds Details open (see above). */
  readonly foldable = input(true);
  /** Whether it starts open: a new record's parts do, a saved one's are folded. */
  readonly open = input(false);
  /** Holds something that has to be seen (an empty required field): can't be folded away. */
  readonly keepOpen = input(false);
  /**
   * The first time this part is shown — on the click that unfolds it, or at
   * once for a part that starts open. What it holds can be loaded then and
   * not before; it is said once, so folding it away again throws nothing
   * away and opening it a second time asks for nothing.
   */
  readonly opened = output<void>();
  /**
   * What the card is showing — its record's id. One card is **one component**
   * for every record it is pointed at (the router reuses it, and a merge lands
   * on another record in the same page), so a part of it is reused too, with
   * whatever the last reader did to it: a different key folds it back to its
   * default and arms `opened` again, or a list left unfolded on one animal
   * would stay unfolded on the next with nothing in it.
   */
  readonly key = input('');

  protected bodyId = `section-${++nextId}`;
  /** What the reader has done to it since the card opened; until then, the default. */
  private folded = signal<boolean | null>(null);
  /** The key whose opening has been announced; null while it is still owed. */
  private said = signal<string | null>(null);
  /**
   * The two states of the movement [293], and **neither is on at rest**: the
   * fold is a grid with its content clipped only while it moves, because a
   * card's parts hold comboboxes, date pickers and dialogs whose own boxes
   * stand outside them, and `overflow: hidden` round those for the rest of the
   * card's life would cut off every one of them. `shutting` is also what keeps
   * the content in the page while it folds away: a box cannot be animated shut
   * after it has been hidden.
   */
  protected opening = signal(false);
  protected shutting = signal(false);
  /**
   * **And a part being drawn for the first time waits** [293]: its content is
   * in the page, laid out and clipped to nothing, while what it is made of is
   * fetched. A card's related lists and its files are loaded when they are
   * opened [194], so the box has nothing in it at the moment it is pressed —
   * unfolded then, it animated an empty box, scrolled to where that empty box
   * would be, and the rows arrived in one step afterwards: two movements, and
   * the first of them about nothing. It now unfolds **once**, with its rows in
   * it: **nothing moves between the press and that**, the arrow and the loading
   * screen being what say the press was heard, and the one movement then opens
   * the part and brings it into view together. Carrying the page up to the
   * headline while the rows were on their way was tried in between and is what
   * this is the answer to — it is a movement about nothing, and a press is
   * worth one movement.
   */
  protected waiting = signal(false);
  /**
   * The **headline** and not the button inside it: what the fold needs room
   * for is measured from the top of the heading to the bottom of what opened,
   * and the gap between the two is the heading's own margin (`.section-head`)
   * — left out, the last 12px of every part opened at the foot of a page
   * stayed under the bottom edge.
   */
  private headEl = viewChild<ElementRef<HTMLElement>>('head');
  private foldEl = viewChild<ElementRef<HTMLElement>>('box');
  /** Which press this part's own states belong to: a later one of **its** own ends them. */
  private press = 0;
  private timer?: ReturnType<typeof setTimeout>;
  /** For `afterNextRender` outside the constructor: the fold is measured after it is drawn. */
  private injector = inject(Injector);
  /** Whether anything is being fetched: what a part drawn for the first time waits on. */
  private loading = inject(Loading);
  /** Taken off when this part's movement is over: see `watch`. */
  private release?: () => void;

  protected folds = computed(() => this.foldable() && !!this.heading() && !this.keepOpen());
  protected shown = computed(() => !this.folds() || (this.folded() ?? this.open()));

  constructor() {
    // Another record: back to the default, and what it holds is owed again —
    // and whatever was folding is over, this being another card's part now.
    effect(() => {
      this.key();
      untracked(() => {
        this.folded.set(null);
        this.said.set(null);
        this.still();
      });
    });
    // Shown for the first time for this record: once, and never again until
    // the record changes.
    effect(() => {
      const [key, shown] = [this.key(), this.shown()];
      untracked(() => {
        if (!shown || this.said() === key) return;
        this.said.set(key);
        this.opened.emit();
      });
    });
  }

  protected fold(): void {
    const opening = !this.shown();
    const [head, box] = [this.headEl()?.nativeElement, this.foldEl()?.nativeElement];
    // Whether what it holds is about to be **made**: a part loaded when it is
    // opened [194] has an empty box at the moment it is pressed, and a part of
    // plain fields has its fields in it already. That is the whole test — no
    // part has to say what it is, and one that turns out to ask for nothing is
    // simply one whose wait is over at once.
    const first = opening && box?.firstElementChild?.childElementCount === 0;
    const waited = this.waiting();
    this.folded.set(opening);
    const [mine, movement] = [++this.press, ++moving];
    this.still();
    if (!head || !box) return;
    const { seen, ours } = this.watch(mine, movement);
    if (!opening) {
      // Shut before it was ever drawn: there is nothing on screen to fold away,
      // so it goes without a movement rather than growing to its full height
      // for the length of one.
      if (waited) return;
      this.shutting.set(true);
      this.backstop(mine);
      afterNextRender(() => {
        followFold({
          open: null,
          shut: { fold: box, under: () => 0 },
          seen,
          ours,
          // Out of the page the moment the fold is worth nothing, rather than
          // by a clock of its own: the backstop fires after the same 0.3s, and
          // in a tab the browser has throttled it fires while the fold is still
          // standing — which would take the content out in one step.
          gone: () => {
            if (this.press === mine) this.still();
          },
        });
      }, { injector: this.injector });
      return;
    }
    if (!first) return this.unfold(head, box, mine, seen, ours);
    // Nothing in it yet: **nothing moves** until what it holds is here, and
    // then it opens, once.
    this.waiting.set(true);
    afterNextRender(() => {
      if (this.press !== mine) return;
      this.whenHere(mine, () => this.unfold(head, box, mine, seen, ours));
    }, { injector: this.injector });
  }

  /** It opens: the fold runs and the page rides it (`core/fold.ts`). */
  private unfold(head: HTMLElement, box: HTMLElement, mine: number, seen: Band, ours: () => boolean): void {
    this.waiting.set(false);
    this.opening.set(true);
    this.backstop(mine);
    afterNextRender(() => {
      followFold({
        open: { head, fold: box },
        shut: null,
        seen,
        ours,
        // And over once what opened is taller than the page: its headline is on
        // the top edge, the rest of it is read by scrolling, and a list that
        // goes on loading [277] would otherwise pull the page back up at every
        // batch of rows it adds.
        done: () => box.getBoundingClientRect().height > seen.height(),
      });
    }, { injector: this.injector });
  }

  /**
   * When what the part holds is **here**: the moment nothing is being fetched
   * any more, having seen something being fetched at all (`core/loading.ts`'s
   * `busy`, which is the pending requests themselves and not the screen that
   * waits a quarter of a second before believing them). A part that asks for
   * nothing is not kept waiting past `ASKED_MS`, and a line that never answers
   * is not waited on past `PATIENCE_MS`: a part that opens on nothing is a
   * disappointment, and one that never opens at all is a fault.
   */
  private whenHere(mine: number, then: () => void): void {
    const from = Date.now();
    let asked = this.loading.busy();
    const tick = (): void => {
      if (this.press !== mine) return;
      const busy = this.loading.busy();
      asked ||= busy;
      const since = Date.now() - from;
      if ((!busy && (asked || since >= ASKED_MS)) || since >= PATIENCE_MS) return then();
      this.timer = setTimeout(tick, 32);
    };
    tick();
  }

  /**
   * The page this movement is moving, and whether it is still **ours** to move
   * [293]. Two things take it away. A press anywhere — this part's own next
   * one, or another part's (`moving`). And the reader's own hand: a wheel, a
   * swipe or a key, as `shared/scroll-top.ts` watches for them [246], and a
   * scroll that left the page anywhere but where our own last nudge put it,
   * which is the one test that catches a scrollbar dragged, a page stepped by
   * the keyboard and the browser's own corrections alike. Without it a second
   * batch of rows landing under a reader who had scrolled on pulled the page
   * back up to the headline they had left behind.
   */
  private watch(mine: number, movement: number): { seen: Band; ours: () => boolean } {
    this.release?.();
    const page = pageBand();
    let riding = true;
    /** Where our own last nudge left the page; null until there has been one. */
    let left: number | null = null;
    const seen: Band = {
      top: page.top,
      height: page.height,
      by: px => {
        page.by(px);
        left = Math.round(window.scrollY);
      },
    };
    const theirs = (): void => {
      riding = false;
    };
    const moved = (): void => {
      if (left !== null && Math.abs(window.scrollY - left) > 1) riding = false;
    };
    const opts = { passive: true, capture: true } as const;
    for (const e of HANDS) addEventListener(e, theirs, opts);
    addEventListener('scroll', moved, opts);
    this.release = () => {
      for (const e of HANDS) removeEventListener(e, theirs, opts);
      removeEventListener('scroll', moved, opts);
      this.release = undefined;
    };
    // Watched for as long as the watching can last, and not merely for the
    // fold's own time: what arrives late is what a reader is most likely to be
    // scrolling past when it does.
    setTimeout(() => {
      if (this.press === mine) this.release?.();
    }, PATIENCE_MS + FOLD_MS('--fold-card-ms') * 25);

    return { seen, ours: () => riding && moving === movement };
  }

  /**
   * The **backstop**, and the whole of the movement for a reader who asks for
   * no motion: with the animations off there is no fold to watch and nothing to
   * be told of, so the clock ends it — and it has to, or a part folded away
   * would sit there drawn and inert.
   */
  private backstop(mine: number): void {
    this.timer = setTimeout(() => {
      if (this.press === mine) this.still();
    }, FOLD_MS('--fold-card-ms'));
  }

  /** Nothing is folding or waiting: the box is a plain box again, and a folded one is hidden. */
  private still(): void {
    clearTimeout(this.timer);
    this.opening.set(false);
    this.shutting.set(false);
    this.waiting.set(false);
  }
}
