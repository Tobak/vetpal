import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api } from '../core/api';
import { I18n } from '../core/i18n';
import { Meta } from '../core/meta';
import { samePage } from '../core/same-page';
import { DatePicker } from '../shared/date-picker';
import { money } from '../shared/money';
import { MoneyChart, MoneyMonth } from '../shared/money-chart';

/** What a kind came to over the period. Both kinds are always sent, zeroed if nothing happened. */
interface Total {
  gross_eur: number;
  vat_eur: number;
  paid_eur: number;
  owed_eur: number;
  entries: number;
}

/** What a kind still has outstanding, whatever the period. */
interface Owed {
  owed_eur: number;
  entries: number;
}

/** A month of the books: the gross each way and the VAT inside it. */
interface Month extends MoneyMonth {
  income_vat_eur: number;
  expense_vat_eur: number;
}

/**
 * GET /accounting/report — what the books come to over a period.
 *
 * Amounts in the books are gross, so each one arrives with the VAT in it and
 * the net left over: `*_net_eur` is «καθαρά», what was earned or spent, and
 * `vat_due_eur` is what the clinic owes the state of it (below zero: to claim
 * back). `result_*` is income less expenses, which is the other thing «net»
 * could mean and so is not called that.
 */
interface Report {
  from: string;
  to: string;
  income_eur: number;
  expense_eur: number;
  result_eur: number;
  income_net_eur: number;
  expense_net_eur: number;
  result_net_eur: number;
  vat_due_eur: number;
  totals: { income: Total; expense: Total };
  months: Month[];
  categories: { kind: string; category: string; gross_eur: number; vat_eur: number; net_eur: number; entries: number }[];
  taken: { kind: string; method: string; taken_eur: number; payments: number }[];
  outstanding: { income: Owed; expense: Owed };
  entries: {
    entry_id: string; kind: string; entry_date: string; category: string; description: string;
    amount_eur: number; vat_eur: number; paid_eur: number; owed_eur: number; status: string;
    owner_id: string | null; owner: string | null;
    record_id: string | null; appointment_id: string | null; batch_id: string | null;
  }[];
  entries_total: number;
}

/**
 * /accounting/report?from=&to= — the clinic's own income and expenses over a
 * period: what it came to, month by month, by category, what was taken and
 * how, what is still owed, and the entries themselves.
 *
 * Built on pages/register-page.ts, the controlled-drugs register, down to the
 * idioms: the URL is the only state, the two date pickers are bound to the
 * range the **server** hands back (so a half-typed or impossible date can't
 * break the page), and Print is CSS — the controls wear .no-print and the
 * range prints as a caption instead.
 */
@Component({
  selector: 'app-accounting-page',
  imports: [RouterLink, DatePicker, MoneyChart],
  template: `
    <div class="toolbar">
      <h1 class="h3 page-group group-accounting">{{ i18n.t('Income and expenses') }}</h1>
      @if (data(); as d) {
        <div class="d-flex flex-wrap align-items-center gap-2 no-print">
          <app-date-picker [small]="true" [required]="true" [value]="d.from"
                           [ariaLabel]="i18n.t('From date')" (valueChange)="setRange('from', $event)" />
          <span class="muted">–</span>
          <app-date-picker [small]="true" [required]="true" [value]="d.to"
                           [ariaLabel]="i18n.t('To date')" (valueChange)="setRange('to', $event)" />
          <button type="button" class="btn btn-outline-secondary btn-sm" (click)="print()">{{ i18n.t('Print') }}</button>
        </div>
      }
    </div>

    @if (data(); as d) {
      <p class="print-only">{{ d.from }} – {{ d.to }}</p>

      <!-- What it all came to. The result is the figure a clinic looks for
           first; under each one is the same money without the VAT in it — the
           «καθαρά» the books are really kept in. The VAT card is the clinic's
           own share of it, charged less paid, never the two added together. -->
      <div class="row g-3 mb-4">
        <div class="col-6 col-lg-3">
          <div class="card card-body stat"><strong class="money-in">{{ euro(d.income_eur) }}</strong>
            <span>{{ i18n.plural('Income') }}</span>
            <span class="muted small">{{ i18n.t('Net %s', euro(d.income_net_eur)) }}</span></div>
        </div>
        <div class="col-6 col-lg-3">
          <div class="card card-body stat"><strong class="money-out">{{ euro(d.expense_eur) }}</strong>
            <span>{{ i18n.plural('Expense', 'Expenses') }}</span>
            <span class="muted small">{{ i18n.t('Net %s', euro(d.expense_net_eur)) }}</span></div>
        </div>
        <div class="col-6 col-lg-3">
          <div class="card card-body stat">
            <strong [class]="d.result_eur < 0 ? 'money-out' : 'money-in'">{{ euro(d.result_eur) }}</strong>
            <span>{{ i18n.t('Result') }}</span>
            <span class="muted small">{{ i18n.t('Net %s', euro(d.result_net_eur)) }}</span>
          </div>
        </div>
        <div class="col-6 col-lg-3">
          <div class="card card-body stat"><strong>{{ euro(d.vat_due_eur) }}</strong>
            <span>{{ i18n.t('VAT payable') }}</span>
            <span class="muted small">{{ i18n.t('On income %s · on expenses %s',
              euro(d.totals.income.vat_eur), euro(d.totals.expense.vat_eur)) }}</span></div>
        </div>
      </div>
      <p class="muted small mb-4">{{ i18n.t('The VAT on income is worked out from the rates of the services charged. On an expense it is whatever was entered on the entry itself, so an expense with none counts whole.') }}</p>

      <!-- Month by month, drawn and then said in numbers: the table is the
           accessible version of the chart and what prints if it ever isn't. -->
      <div class="section">
        <h2 class="h5">{{ i18n.t('By month') }}</h2>
        <div class="money-chart-box"><app-money-chart [months]="d.months" /></div>
        <div class="data-table table-responsive mt-3">
          <table class="table table-sm table-hover align-middle mb-0">
            <thead><tr>
              <th>{{ i18n.t('Month') }}</th>
              <th class="text-end">{{ i18n.plural('Income') }}</th>
              <th class="text-end">{{ i18n.plural('Expense', 'Expenses') }}</th>
              <th class="text-end">{{ i18n.t('Result') }}</th>
              <th class="text-end d-none d-md-table-cell">{{ i18n.t('VAT payable') }}</th>
              <th class="text-end d-none d-md-table-cell">{{ i18n.t('Net result') }}</th>
            </tr></thead>
            <tbody>
              @for (m of d.months; track m.month) {
                <tr>
                  <td class="text-nowrap">{{ monthName(m.month) }}</td>
                  <td class="text-end text-nowrap">{{ euro(m.income_eur) }}</td>
                  <td class="text-end text-nowrap">{{ euro(m.expense_eur) }}</td>
                  <td class="text-end text-nowrap"
                      [class]="m.income_eur - m.expense_eur < 0 ? 'money-out' : 'money-in'">{{ euro(m.income_eur - m.expense_eur) }}</td>
                  <td class="text-end text-nowrap d-none d-md-table-cell">{{ euro(monthVat(m)) }}</td>
                  <td class="text-end text-nowrap d-none d-md-table-cell"
                      [class]="monthNet(m) < 0 ? 'money-out' : 'money-in'">{{ euro(monthNet(m)) }}</td>
                </tr>
              }
            </tbody>
          </table>
        </div>
      </div>

      <!-- Where it came from and where it went. -->
      <div class="section">
        <h2 class="h5">{{ i18n.t('By category') }}</h2>
        @if (d.categories.length) {
          <div class="data-table table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
              <thead><tr>
                <th>{{ i18n.t('Kind') }}</th>
                <th>{{ i18n.t('Category') }}</th>
                <th class="text-end">{{ i18n.t('Entry') }}</th>
                <th class="text-end">{{ i18n.t('Amount') }}</th>
                <th class="text-end d-none d-md-table-cell">{{ i18n.t('VAT') }}</th>
                <th class="text-end">{{ i18n.t('Net') }}</th>
              </tr></thead>
              <tbody>
                @for (c of d.categories; track c.kind + c.category) {
                  <tr>
                    <td><span class="tag" [class]="c.kind">{{ kindLabel(c.kind) }}</span></td>
                    <td>{{ categoryLabel(c.category) }}</td>
                    <td class="text-end">{{ c.entries }}</td>
                    <td class="text-end text-nowrap" [class]="c.kind === 'income' ? 'money-in' : 'money-out'">{{ euro(c.gross_eur) }}</td>
                    <td class="text-end text-nowrap d-none d-md-table-cell">{{ euro(c.vat_eur) }}</td>
                    <td class="text-end text-nowrap">{{ euro(c.net_eur) }}</td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
        } @else {
          <p class="muted">{{ i18n.t('Nothing in this period.') }}</p>
        }
      </div>

      <!-- What actually changed hands, by how it was paid. A written-off balance
           settles an entry without a cent moving, so it is in none of this. -->
      <div class="section">
        <h2 class="h5">{{ i18n.t('Taken in this period') }}</h2>
        @if (d.taken.length) {
          <div class="data-table table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
              <thead><tr>
                <th>{{ i18n.t('Kind') }}</th>
                <th>{{ i18n.t('Method') }}</th>
                <th class="text-end">{{ i18n.t('Payments') }}</th>
                <th class="text-end">{{ i18n.t('Amount') }}</th>
              </tr></thead>
              <tbody>
                @for (t of d.taken; track t.kind + t.method) {
                  <tr>
                    <td><span class="tag" [class]="t.kind">{{ kindLabel(t.kind) }}</span></td>
                    <td>{{ methodLabel(t.method) }}</td>
                    <td class="text-end">{{ t.payments }}</td>
                    <td class="text-end text-nowrap" [class]="t.kind === 'income' ? 'money-in' : 'money-out'">{{ euro(t.taken_eur) }}</td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
        } @else {
          <p class="muted">{{ i18n.t('Nothing was paid in this period.') }}</p>
        }
        <p class="muted small mt-2 mb-0">{{ i18n.t('A written-off balance settles an entry without any money changing hands, so it is not counted here.') }}</p>
      </div>

      <!-- Still owed, whatever its date: a debt is owed today or it is not. -->
      <div class="section">
        <h2 class="h5">{{ i18n.t('Still owed') }}</h2>
        <div class="d-flex flex-wrap gap-4">
          <div><strong class="money-in">{{ euro(d.outstanding.income.owed_eur) }}</strong>
            <div class="muted small">{{ i18n.t('Owed to the clinic (%d entries)', d.outstanding.income.entries) }}</div></div>
          <div><strong class="money-out">{{ euro(d.outstanding.expense.owed_eur) }}</strong>
            <div class="muted small">{{ i18n.t('Owed by the clinic (%d entries)', d.outstanding.expense.entries) }}</div></div>
          <div class="no-print"><a routerLink="/accounting/debtors">{{ i18n.t('Debtors') }} →</a></div>
        </div>
      </div>

      <!-- And the entries themselves. -->
      <div class="section">
        <h2 class="h5">{{ i18n.t('Entries') }} <small class="muted">({{ d.entries_total }})</small></h2>
        @if (d.entries.length) {
          <div class="data-table table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
              <thead><tr>
                <th>{{ i18n.t('Date') }}</th>
                <th>{{ i18n.t('Description') }}</th>
                <th class="d-none d-md-table-cell">{{ i18n.t('Category') }}</th>
                <th class="d-none d-lg-table-cell">{{ i18n.t('Debtor') }}</th>
                <th class="text-end">{{ i18n.t('Amount') }}</th>
                <th class="text-end d-none d-xl-table-cell">{{ i18n.t('VAT') }}</th>
                <th class="text-end d-none d-md-table-cell">{{ i18n.t('Paid') }}</th>
                <th class="text-end">{{ i18n.t('Owed') }}</th>
              </tr></thead>
              <tbody>
                @for (e of d.entries; track e.entry_id) {
                  <tr>
                    <td class="text-nowrap"><a [routerLink]="['/records', 'ledger_entries', e.entry_id]"
                        [queryParams]="{ return: returnUrl() }">{{ e.entry_date }}</a></td>
                    <td>{{ e.description }}</td>
                    <td class="d-none d-md-table-cell">{{ categoryLabel(e.category) }}</td>
                    <td class="d-none d-lg-table-cell">
                      @if (e.owner_id) {
                        <a [routerLink]="['/records', 'owners', e.owner_id]" [queryParams]="{ return: returnUrl() }">{{ e.owner }}</a>
                      } @else { <span class="muted">–</span> }
                    </td>
                    <!-- An expense is money out, and says so with its sign as well as its colour. -->
                    <td class="text-end text-nowrap" [class]="e.kind === 'income' ? 'money-in' : 'money-out'">{{ euro(e.kind === 'income' ? e.amount_eur : -e.amount_eur) }}</td>
                    <td class="text-end text-nowrap d-none d-xl-table-cell">
                      @if (e.vat_eur > 0) { {{ euro(e.vat_eur) }} } @else { <span class="muted">–</span> }
                    </td>
                    <td class="text-end text-nowrap d-none d-md-table-cell">{{ euro(e.paid_eur) }}</td>
                    <td class="text-end text-nowrap">
                      @if (e.owed_eur > 0) { <strong>{{ euro(e.owed_eur) }}</strong> } @else { <span class="muted">–</span> }
                    </td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
          @if (d.entries_total > d.entries.length) {
            <p class="muted small mt-2 mb-0">{{ i18n.t('The first %d of %d are listed. Narrow the dates to see the rest.', d.entries.length, d.entries_total) }}</p>
          }
        } @else {
          <p class="muted">{{ i18n.t('Nothing in this period.') }}</p>
        }
      </div>
    }
  `,
})
export class AccountingPage {
  protected i18n = inject(I18n);
  private api = inject(Api);
  private meta = inject(Meta);
  private route = inject(ActivatedRoute);
  private router = inject(Router);

  private query = toSignal(this.route.queryParamMap, { requireSync: true });
  protected data = signal<Report | null>(null);

  private range = computed(() => ({ from: this.query().get('from') ?? '', to: this.query().get('to') ?? '' }));

  constructor() {
    effect(() => {
      const range = this.range();
      untracked(() => this.api.get<Report>('accounting/report', range).then(d => this.data.set(d)));
    });
  }

  /**
   * Where a record opened from here comes back to, this page's dates and all.
   * It reads the query first on purpose: router.url is not a signal, so without
   * that dependency the computed would keep the address of the first render and
   * every link would send the reader back to the range they started on.
   */
  protected returnUrl = computed(() => {
    this.query();
    return this.router.url;
  });

  /** The period read, into the address and not onto the history [292]. */
  protected setRange(end: 'from' | 'to', date: string | null): void {
    const d = this.data();
    if (!date || !d) return; // cleared, or still being typed
    samePage(this.router, this.route, { from: d.from, to: d.to, [end]: date }, false);
  }

  protected print(): void {
    window.print();
  }

  protected euro(eur: number): string {
    return money(eur, this.i18n.lang());
  }

  /** What that month owes the state: the VAT charged on income less the VAT paid out. */
  protected monthVat(m: Month): number {
    return m.income_vat_eur - m.expense_vat_eur;
  }

  /** That month's result with the VAT out of both sides of it. */
  protected monthNet(m: Month): number {
    return (m.income_eur - m.income_vat_eur) - (m.expense_eur - m.expense_vat_eur);
  }

  /** «Οκτώβριος 2026» — the month as the language writes it. */
  protected monthName(month: string): string {
    return new Date(month + '-01T00:00:00')
      .toLocaleDateString(this.i18n.lang(), { month: 'long', year: 'numeric' });
  }

  protected kindLabel(code: string): string {
    return this.enumLabel('kind', code);
  }

  protected categoryLabel(code: string): string {
    return this.enumLabel('category', code);
  }

  protected methodLabel(code: string): string {
    const f = this.meta.table('payments')?.fields['method'];
    return f ? this.meta.enumLabel(f, code) : code;
  }

  /** A choice of the entries table, named as the Registry names it. */
  private enumLabel(field: string, code: string): string {
    const f = this.meta.table('ledger_entries')?.fields[field];
    return f ? this.meta.enumLabel(f, code) : code;
  }
}
