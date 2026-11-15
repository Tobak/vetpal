import { Component, computed, effect, input, output, signal, untracked } from '@angular/core';

let nextId = 0;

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
 */
@Component({
  selector: 'app-section',
  template: `
    @if (heading()) {
      <h2 class="h5 section-head">
        @if (folds()) {
          <button type="button" [attr.aria-expanded]="shown()" [attr.aria-controls]="bodyId" (click)="fold()">
            <span class="fold-arrow" aria-hidden="true">{{ shown() ? '▾' : '▸' }}</span>
            {{ heading() }}
            @if (count() !== null) {
              <small class="muted">({{ count() }})</small>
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
    <div class="section-body" [id]="bodyId" [hidden]="!shown()">
      <ng-content />
    </div>
  `,
})
export class Section {
  /** Empty: no headline, and never folded. */
  readonly heading = input('');
  /** Shown beside the headline, e.g. the number of related records. */
  readonly count = input<number | null>(null);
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

  protected folds = computed(() => this.foldable() && !!this.heading() && !this.keepOpen());
  protected shown = computed(() => !this.folds() || (this.folded() ?? this.open()));

  constructor() {
    // Another record: back to the default, and what it holds is owed again.
    effect(() => {
      this.key();
      untracked(() => {
        this.folded.set(null);
        this.said.set(null);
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
    this.folded.set(!this.shown());
  }
}
