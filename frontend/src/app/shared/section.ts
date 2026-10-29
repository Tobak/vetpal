import { Component, computed, inject, input } from '@angular/core';
import { Sections } from '../core/sections';

let nextId = 0;

/**
 * A part of a record's card under a headline that folds it away: the record's
 * own fields, each section of them, its files, each list of related records.
 * The headline is a button (▾ open, ▸ folded) and every part is **folded to
 * begin with**, so a card opens as a list of its parts and the reader opens
 * what they came for; what they open or fold is remembered per card and part
 * (core/sections.ts), so it opens that way the next time.
 *
 * Folded content stays in the page (hidden), so the counts in the headlines
 * and a child list's own loading are the same either way.
 */
@Component({
  selector: 'app-section',
  template: `
    @if (heading()) {
      <h2 class="h5 section-head">
        <button type="button" [attr.aria-expanded]="shown()" [attr.aria-controls]="bodyId" (click)="fold()">
          <span class="fold-arrow" aria-hidden="true">{{ shown() ? '▾' : '▸' }}</span>
          {{ heading() }}
          @if (count() !== null) {
            <small class="muted">({{ count() }})</small>
          }
        </button>
      </h2>
    }
    <div class="section-body" [id]="bodyId" [hidden]="!shown()">
      <ng-content />
    </div>
  `,
})
export class Section {
  private sections = inject(Sections);

  /** What the fold is remembered under, e.g. 'patients.Health' or 'patients.files'. */
  readonly key = input.required<string>();
  /** Empty: no headline, and never folded. */
  readonly heading = input('');
  /** Shown beside the headline, e.g. the number of related records. */
  readonly count = input<number | null>(null);
  /** Whether it starts open: folded, until the reader opens it. */
  readonly open = input(false);
  /** Holds something that has to be seen (an empty required field): can't be folded away. */
  readonly keepOpen = input(false);

  protected bodyId = `section-${++nextId}`;
  protected shown = computed(() => !this.heading() || this.keepOpen() || this.sections.open(this.key(), this.open()));

  protected fold(): void {
    if (!this.keepOpen()) this.sections.set(this.key(), !this.shown());
  }
}
