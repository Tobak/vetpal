import { Component, computed, inject, input } from '@angular/core';
import { I18n } from '../core/i18n';
import { dayAndTime, longDate, shortDate, shortDayAndTime } from './portal-data';

/**
 * When something is, in a table cell: «5 Φεβρουαρίου 2027» where there is room
 * and «5 Φεβ 2027» on a phone — one line either way, which is the point.
 *
 * An owner reads a day and not a code, so the portal writes its dates out in
 * the reader's own language (`portal-data.ts`). The month written out is 174px
 * of a phone's 346 in a cell that must not wrap, and that was being taken from
 * the column saying what the day is **about**: «Αντιπαρασιτικό spot-on» had 34
 * pixels and stood nine lines tall. Shortening the month is the one thing in
 * the row that costs nothing — the year and the day are still there, and at md
 * the full date comes back.
 *
 * Both forms are in the page and CSS picks between them, as the dashboard's
 * own «· Λούσι» does: a date is not worth a resize listener, and a width the
 * stylesheet already knows cannot go stale.
 */
@Component({
  selector: 'app-portal-when',
  template: `
    <span class="d-md-none">{{ short() }}</span><span class="d-none d-md-inline">{{ long() }}</span>
  `,
})
export class PortalWhen {
  /** The day (`Y-m-d`) or the moment (`Y-m-d H:i:s`) being written. */
  readonly at = input.required<string>();
  /** true: the hour is read as well — an appointment rather than a date due. */
  readonly withTime = input(false);
  private i18n = inject(I18n);

  protected short = computed(() => (this.withTime()
    ? shortDayAndTime(this.at(), this.i18n.lang())
    : shortDate(this.at(), this.i18n.lang())));

  protected long = computed(() => (this.withTime()
    ? dayAndTime(this.at(), this.i18n.lang())
    : longDate(this.at(), this.i18n.lang())));
}
