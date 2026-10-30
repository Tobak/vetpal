import { Component, computed, input, signal } from '@angular/core';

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
 * Folded content stays in the page (hidden), so the counts in the headlines
 * and a child list's own loading are the same either way.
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

  protected bodyId = `section-${++nextId}`;
  /** What the reader has done to it since the card opened; until then, the default. */
  private folded = signal<boolean | null>(null);

  protected folds = computed(() => this.foldable() && !!this.heading() && !this.keepOpen());
  protected shown = computed(() => !this.folds() || (this.folded() ?? this.open()));

  protected fold(): void {
    this.folded.set(!this.shown());
  }
}
