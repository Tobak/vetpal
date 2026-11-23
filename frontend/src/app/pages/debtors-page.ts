import { Component, computed, inject, signal } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { Api } from '../core/api';
import { I18n } from '../core/i18n';
import { money } from '../shared/money';

/** GET /accounting/debtors — who owes the clinic money, aged as of today. */
interface Debtors {
  as_of: string;
  /** The days a debt is grouped by: [30, 60, 90]. */
  ageing: number[];
  debtors: {
    owner_id: string; name: string; phone: string | null; email: string | null;
    owed_eur: number; oldest: string; entries: number;
    owed_30_eur: number; owed_60_eur: number; owed_90_eur: number; owed_older_eur: number;
  }[];
  /** Income nobody is down as owing — a walk-in who never paid. */
  unassigned_eur: number;
  unassigned_entries: number;
}

/**
 * /accounting/debtors — the οφειλέτες report: every owner with a balance
 * outstanding, the oldest debt first, and how old each part of it is.
 *
 * No date range, unlike the summary: a debt is owed today or it is not, and
 * the ageing is worked out from today on the server (`as_of`). Each owner
 * links to their card, and to their own unpaid entries — which the enum filter
 * on a list makes a real question to ask of it.
 *
 * Printable the same way the register and the summary are: pure CSS, with the
 * controls under .no-print.
 */
@Component({
  selector: 'app-debtors-page',
  imports: [RouterLink],
  template: `
    <div class="toolbar">
      <h1 class="h3 page-group group-accounting">{{ i18n.t('Debtors') }}</h1>
      @if (data(); as d) {
        <div class="d-flex flex-wrap align-items-center gap-2 no-print">
          <a class="btn btn-outline-secondary btn-sm" routerLink="/accounting/report">{{ i18n.t('Income and expenses') }}</a>
          <button type="button" class="btn btn-outline-secondary btn-sm" (click)="print()">{{ i18n.t('Print') }}</button>
        </div>
      }
    </div>

    @if (data(); as d) {
      <p class="muted">{{ i18n.t('What is owed on %s, oldest debt first.', d.as_of) }}</p>

      @if (d.debtors.length) {
        <div class="data-table table-responsive debtors">
          <table class="table table-sm table-hover align-middle mb-0">
            <thead><tr>
              <th class="c-who">{{ i18n.t('Owner') }}</th>
              <th class="c-when d-none d-md-table-cell">{{ i18n.t('Oldest') }}</th>
              <th class="text-end c-owed">{{ i18n.t('Owed') }}</th>
              <th class="text-end c-age d-none d-lg-table-cell">{{ i18n.t('Up to %d days', d.ageing[0]) }}</th>
              <th class="text-end c-age d-none d-lg-table-cell">{{ i18n.t('%d–%d days', d.ageing[0] + 1, d.ageing[1]) }}</th>
              <th class="text-end c-age d-none d-xl-table-cell">{{ i18n.t('%d–%d days', d.ageing[1] + 1, d.ageing[2]) }}</th>
              <th class="text-end c-age">{{ i18n.t('Over %d days', d.ageing[2]) }}</th>
            </tr></thead>
            <tbody>
              @for (o of d.debtors; track o.owner_id) {
                <tr>
                  <td>
                    <a [routerLink]="['/records', 'owners', o.owner_id]" [queryParams]="{ return: returnUrl() }">{{ o.name }}</a>
                    <div class="muted small">
                      @if (o.phone) { <span class="me-2">{{ o.phone }}</span> }
                      <!-- Their account: what to go through with them on the phone. Not
                           narrowed to «Owed», because the count beside it is of everything
                           outstanding — part-paid bills included — and one enum code cannot
                           mean both. All of their income, newest first, with what is owed
                           on each. -->
                      <a [routerLink]="['/records', 'ledger_entries']"
                         [queryParams]="{ owner_id: o.owner_id, kind: 'income', sort: 'entry_date', dir: 'desc', return: returnUrl() }">{{
                         i18n.t('%d entries', o.entries) }}</a>
                    </div>
                  </td>
                  <td class="text-nowrap d-none d-md-table-cell">{{ o.oldest }}</td>
                  <td class="text-end text-nowrap"><strong>{{ euro(o.owed_eur) }}</strong></td>
                  <td class="text-end text-nowrap d-none d-lg-table-cell">{{ zero(o.owed_30_eur) }}</td>
                  <td class="text-end text-nowrap d-none d-lg-table-cell">{{ zero(o.owed_60_eur) }}</td>
                  <td class="text-end text-nowrap d-none d-xl-table-cell">{{ zero(o.owed_90_eur) }}</td>
                  <td class="text-end text-nowrap">
                    @if (o.owed_older_eur > 0) { <span class="money-out">{{ euro(o.owed_older_eur) }}</span> } @else { <span class="muted">–</span> }
                  </td>
                </tr>
              }
            </tbody>
            <tfoot><tr>
              <th>{{ i18n.t('Total') }}</th>
              <th class="d-none d-md-table-cell"></th>
              <th class="text-end text-nowrap">{{ euro(total('owed_eur')) }}</th>
              <th class="text-end text-nowrap d-none d-lg-table-cell">{{ euro(total('owed_30_eur')) }}</th>
              <th class="text-end text-nowrap d-none d-lg-table-cell">{{ euro(total('owed_60_eur')) }}</th>
              <th class="text-end text-nowrap d-none d-xl-table-cell">{{ euro(total('owed_90_eur')) }}</th>
              <th class="text-end text-nowrap">{{ euro(total('owed_older_eur')) }}</th>
            </tr></tfoot>
          </table>
        </div>
      } @else {
        <p class="muted">{{ i18n.t('Nobody owes the clinic anything.') }}</p>
      }

      <!-- Income owed by nobody has to be somewhere, or this report and the
           summary's «still owed» would not add up to the same money. -->
      @if (d.unassigned_entries) {
        <div class="section">
          <h2 class="h5">{{ i18n.t('Owed by nobody') }}</h2>
          <p class="mb-0">
            <strong>{{ euro(d.unassigned_eur) }}</strong>
            <span class="muted ms-1">{{ i18n.t('on %d entries with no owner on them.', d.unassigned_entries) }}</span>
            <a class="ms-2 no-print" [routerLink]="['/records', 'ledger_entries']"
               [queryParams]="{ kind: 'income', sort: 'entry_date', dir: 'desc', return: returnUrl() }">{{
               i18n.t('Show List') }} →</a>
          </p>
        </div>
      }
    }
  `,
})
export class DebtorsPage {
  protected i18n = inject(I18n);
  private api = inject(Api);
  private router = inject(Router);

  protected data = signal<Debtors | null>(null);

  constructor() {
    this.api.get<Debtors>('accounting/debtors').then(d => this.data.set(d));
  }

  protected returnUrl = computed(() => this.router.url);

  protected print(): void {
    window.print();
  }

  protected euro(eur: number): string {
    return money(eur, this.i18n.lang());
  }

  /** A column of a row that owes nothing in that bucket stays quiet. */
  protected zero(eur: number): string {
    return eur > 0 ? this.euro(eur) : '–';
  }

  protected total(key: 'owed_eur' | 'owed_30_eur' | 'owed_60_eur' | 'owed_90_eur' | 'owed_older_eur'): number {
    return (this.data()?.debtors ?? []).reduce((sum, o) => sum + o[key], 0);
  }
}
