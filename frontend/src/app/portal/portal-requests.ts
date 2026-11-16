import { Component, inject, input, output, signal } from '@angular/core';
import { Api, apiErrors } from '../core/api';
import { Dialog } from '../core/dialog';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { PART_WORDS, STATUS_WORDS, wordFor } from '../shared/request-words';
import { PortalRequest, longDate } from './portal-data';

/**
 * What the owner has asked for, on the first page and on an animal's own.
 *
 * One block for both, as the file list is one component for both: a request
 * reads the same wherever it is met, and the only difference is whether the
 * animal's name is worth a column.
 *
 * It shows a **day and a part of the day** and no hour, because there is
 * none: the clinic books the time. A request the clinic has booked says so
 * and nothing more — the appointment itself is then in «what is coming» with
 * its real hour, which is where an owner reads it, so repeating it here
 * would be two answers to one question.
 *
 * Pending ones can be taken back. The confirm is the app's own dialog and
 * never the browser's (SKILLS §4), and a second press is told plainly that
 * the clinic has answered rather than pretending to withdraw again.
 */
@Component({
  selector: 'app-portal-requests',
  template: `
    @if (requests().length) {
      <div class="data-table table-responsive">
        <table class="table table-sm align-middle">
          <thead><tr>
            <th>{{ i18n.t('Preferred day') }}</th>
            @if (withPatient()) { <th>{{ i18n.t('Animal') }}</th> }
            <th>{{ i18n.t('Part of the day') }}</th>
            <th class="d-none d-md-table-cell">{{ i18n.t('Reason') }}</th>
            <th>{{ i18n.t('Status') }}</th>
            <th class="row-actions"><span class="visually-hidden">{{ i18n.t('Withdraw') }}</span></th>
          </tr></thead>
          <tbody>
            @for (r of requests(); track r.clinic_id + r.id) {
              <tr>
                <td class="text-nowrap">
                  {{ longDate(r.preferred_date, i18n.lang()) }}
                  @if (r.second_date) {
                    <small class="muted d-block">{{ i18n.t('Second choice') }}: {{ longDate(r.second_date, i18n.lang()) }}</small>
                  }
                </td>
                @if (withPatient()) { <td>{{ r.patient }}</td> }
                <td>{{ i18n.t(wordFor(PART_WORDS, r.part_of_day)) }}</td>
                <td class="d-none d-md-table-cell">{{ r.reason }}</td>
                <td><span class="tag" [class]="'tag ' + r.status">{{ i18n.t(wordFor(STATUS_WORDS, r.status)) }}</span></td>
                <td class="row-actions">
                  @if (r.status === 'pending') {
                    <button type="button" class="btn btn-sm btn-outline-secondary"
                            [disabled]="busy() === r.clinic_id + r.id" (click)="withdraw(r)">
                      {{ i18n.t('Withdraw') }}
                    </button>
                  }
                </td>
              </tr>
            }
          </tbody>
        </table>
      </div>
      <p class="muted small">{{ i18n.t('The clinic will confirm the time.') }}</p>
    } @else {
      <p class="muted">{{ i18n.t('You have asked for nothing at the moment.') }}</p>
    }
  `,
})
export class PortalRequests {
  protected i18n = inject(I18n);
  private api = inject(Api);
  private dialog = inject(Dialog);
  private flash = inject(Flash);

  readonly requests = input.required<PortalRequest[]>();
  /** Whether the animal is worth a column: on the first page it is, on a pet's own it is not. */
  readonly withPatient = input(false);

  /** Taken back, so the page that holds the list can read itself again. */
  readonly withdrawn = output<void>();

  protected readonly longDate = longDate;
  protected busy = signal('');

  /**
   * The Registry's own labels: `shared/request-words.ts`, the one place they
   * are written, so the portal and the clinic's own pages say a part of the
   * day in exactly the same words [203].
   */
  protected readonly PART_WORDS = PART_WORDS;

  protected readonly STATUS_WORDS = STATUS_WORDS;

  protected readonly wordFor = wordFor;

  protected async withdraw(request: PortalRequest): Promise<void> {
    const key = request.clinic_id + request.id;
    if (this.busy()) return;
    const ok = await this.dialog.confirm({
      title: this.i18n.t('Withdraw this request?'),
      // The record by name and the day it is about, never a code (SKILLS §4);
      // `details` is left alone, its heading being «This will also delete:».
      message: `${request.patient} — ${longDate(request.preferred_date, this.i18n.lang())}. `
        + this.i18n.t('The clinic has not answered it yet.'),
      confirm: this.i18n.t('Withdraw'),
      danger: true,
    });
    if (!ok) return;

    this.busy.set(key);
    try {
      const r = await this.api.delete<{ message: string }>(
        `portal/requests/${request.clinic_id}/${encodeURIComponent(request.id)}`);
      this.flash.next(r.message);
      this.withdrawn.emit();
    } catch (e) {
      // A request the clinic has answered meanwhile is said plainly, and the
      // page re-reads itself so the row shows what it really is now.
      this.flash.next(apiErrors(e).map(m => this.i18n.t(m)).join(' '), 'danger');
      this.withdrawn.emit();
    } finally {
      this.busy.set('');
    }
  }
}
