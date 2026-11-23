import { Component, inject, input } from '@angular/core';
import { I18n } from '../core/i18n';
import { money } from './money';
import { PLAN_NAMES } from './plans';

/**
 * What one charging period comes to — a month from the day a plan was entered:
 * the plan whole, the space by whole months of it, and the SMS ordered inside
 * it. The period that is running is an `estimate`: where it is heading
 * if nothing changes.
 */
export interface Bill {
  /** The first and the last day the period covers (Y-m-d). */
  from: string; to: string;
  /** The plan it is a month of: a period is always on one plan. */
  plan: string;
  plan_eur: number; space_eur: number; sms_eur: number; total_eur: number;
  /** The space it held on average while the period lasted. */
  space_gb: number;
  estimate: boolean;
}

// money() is in shared/money.ts: the clinic's own books show euro as well, and
// they should not import a component module to format a number. Re-exported
// here so nothing that already asks this module for it has to change.
export { money } from './money';

/**
 * The periods, newest first, with what made each one up — the same table for
 * the clinic's own settings and for an administrator looking at an account
 * (pages/profile-page.ts, pages/admin/admin-account.ts), so both read the same.
 */
@Component({
  selector: 'app-bill-table',
  template: `
    <div class="data-table table-responsive">
      <table class="table table-sm mb-0">
        <thead>
          <tr>
            <th>{{ i18n.t('Period') }}</th>
            <th class="text-end">{{ i18n.t('Plan') }}</th>
            <th class="text-end">{{ i18n.t('Space') }}</th>
            <th class="text-end">SMS</th>
            <th class="text-end">{{ i18n.t('Total') }}</th>
          </tr>
        </thead>
        <tbody>
          @for (m of months(); track m.from) {
            <tr>
              <td class="text-nowrap">
                {{ span(m) }}
                <!-- Not "so far": the period running is charged whole, to its end
                     (the note under the table says so). -->
                @if (m.estimate) { <span class="badge text-bg-light border">{{ i18n.t('running') }}</span> }
              </td>
              <td class="text-end text-nowrap">
                {{ euro(m.plan_eur) }}
                <div class="bill-note muted">{{ planName(m.plan) }}</div>
              </td>
              <td class="text-end text-nowrap">
                {{ euro(m.space_eur) }}
                @if (m.space_gb > 0) { <div class="bill-note muted">{{ i18n.t('%s GB on average', m.space_gb) }}</div> }
              </td>
              <td class="text-end text-nowrap">{{ euro(m.sms_eur) }}</td>
              <td class="text-end text-nowrap"><strong>{{ euro(m.total_eur) }}</strong></td>
            </tr>
          } @empty {
            <tr><td colspan="5" class="muted">{{ i18n.t('Nothing to charge.') }}</td></tr>
          }
        </tbody>
      </table>
    </div>
    <!-- What the month after the one that is running comes to, if nothing changes:
         its plan whole and a whole month of the space held now
         (App\Services\BillingService::next). Nothing at all where there is no next
         month to charge — a subscription ending with the period, or an account of
         ours — which is the same null the server answers with. -->
    @if (next(); as n) {
      <p class="small mt-3 mb-0">
        {{ i18n.t('Next month:') }}
        <strong>{{ euro(n.total_eur) }}</strong>
        <span class="muted ms-1">{{ span(n) }}</span>
      </p>
    }
    <p class="muted small mt-3 mb-0">
      {{ i18n.t('A charging period starts the day a plan is entered and lasts a month. The plan is charged whole, or for the days it was used when another plan is entered during the period; extra space is charged a whole month at a time, and SMS in the period they are ordered.') }}
      {{ i18n.t('The period that is running is where it is heading if nothing changes.') }}
      {{ i18n.t('Prices without VAT.') }}
      {{ i18n.t('SMS and extra space are paid for when you order them: the SMS in full, the space for the rest of the period you take it on in. The plan itself is not charged automatically — we get in touch first.') }}
    </p>
  `,
})
export class BillTable {
  readonly months = input.required<Bill[]>();
  /** The month after the one that is running, if there is one to charge. */
  readonly next = input<Bill | null>(null);

  protected i18n = inject(I18n);

  protected euro(eur: number): string {
    return money(eur, this.i18n.lang());
  }

  /** The days a period runs between, as the language writes them ("10 Aug – 9 Sep 2026"). */
  protected span(bill: Bill): string {
    const day = (date: string, year = false) => new Date(date + 'T00:00:00').toLocaleDateString(this.i18n.lang(),
      { day: 'numeric', month: 'short', ...(year ? { year: 'numeric' } : {}) });

    return `${day(bill.from)} – ${day(bill.to, true)}`;
  }

  /** The plan the period is a month of. */
  protected planName(plan: string): string {
    return PLAN_NAMES[plan] ?? plan;
  }
}
