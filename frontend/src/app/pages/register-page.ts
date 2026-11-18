import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api } from '../core/api';
import { I18n } from '../core/i18n';
import { samePage } from '../core/same-page';
import { DatePicker } from '../shared/date-picker';

interface Register {
  from: string;
  to: string;
  /** Batches received (+) and uses in visits (−), by date. */
  entries: {
    type: 'received' | 'used'; date: string; lot_number: string | null; quantity: number; notes: string | null;
    product_id: string; product: string; unit: string | null;
    batch_id?: string; usage_id?: string; record_id?: string; patient_id?: string; patient?: string; owner?: string;
  }[];
  products: { product_id: string; name: string; unit: string | null; stock: number }[];
}

/**
 * /stock/register?from=&to= — the controlled-drugs register: every batch of a
 * controlled drug received and every use in a visit (with lot, patient and
 * owner) between two dates (this month by default; the backend decides), and
 * each one's current stock. Printable.
 */
@Component({
  selector: 'app-register-page',
  imports: [RouterLink, DatePicker],
  template: `
    <div class="toolbar">
      <h1 class="h3 page-group group-stock">{{ i18n.t('Controlled drugs register') }}</h1>
      @if (data(); as d) {
        <div class="d-flex flex-wrap align-items-center gap-2 no-print">
          <app-date-picker [small]="true" [required]="true" [value]="d.from" [ariaLabel]="i18n.t('From date')" (valueChange)="setRange('from', $event)" />
          <span class="muted">–</span>
          <app-date-picker [small]="true" [required]="true" [value]="d.to" [ariaLabel]="i18n.t('To date')" (valueChange)="setRange('to', $event)" />
          <button type="button" class="btn btn-outline-secondary btn-sm" (click)="print()">{{ i18n.t('Print') }}</button>
        </div>
      }
    </div>
    @if (data(); as d) {
      <p class="muted print-only">{{ d.from }} – {{ d.to }}</p>
      <div class="data-table table-responsive">
        <table class="table table-sm table-hover align-middle">
          <thead>
            <tr>
              <th>{{ i18n.t('Date') }}</th>
              <th>{{ i18n.t('Material') }}</th>
              <th>{{ i18n.t('Lot') }}</th>
              <th class="text-end">{{ i18n.t('Quantity') }}</th>
              <th>{{ i18n.t('Patient') }}</th>
              <th class="d-none d-md-table-cell">{{ i18n.t('Owner') }}</th>
              <th class="d-none d-lg-table-cell">{{ i18n.t('Notes') }}</th>
            </tr>
          </thead>
          <tbody>
            @for (e of d.entries; track e.type + (e.batch_id ?? e.usage_id)) {
              <tr>
                <td class="text-nowrap">
                  @if (e.type === 'used') {
                    <a [routerLink]="['/records/clinical_history', e.record_id]">{{ e.date }}</a>
                  } @else {
                    <a [routerLink]="['/records/stock_batches', e.batch_id]">{{ e.date }}</a>
                  }
                </td>
                <td>{{ e.product }}</td>
                <td>{{ e.lot_number ?? '—' }}</td>
                <td class="text-end text-nowrap">
                  <span [class]="e.type === 'used' ? 'qty-out' : 'qty-in'">{{ e.type === 'used' ? '−' : '+' }}{{ e.quantity }}</span>
                  @if (e.unit) { <span class="muted small"> {{ e.unit }}</span> }
                </td>
                <td>
                  @if (e.type === 'used' && e.patient_id) {
                    <a [routerLink]="['/records/patients', e.patient_id]">{{ e.patient }}</a>
                  } @else if (e.type === 'used') {
                    <!-- A pet deleted since does not take a controlled drug out of the
                         register: the visit kept its name, and there is no card to open. -->
                    <span class="gone" [title]="i18n.t('No longer in the records.')">{{ e.patient }}</span>
                  } @else {
                    <span class="muted">{{ i18n.t('Received') }}</span>
                  }
                </td>
                <td class="d-none d-md-table-cell">{{ e.owner }}</td>
                <td class="d-none d-lg-table-cell">{{ e.notes }}</td>
              </tr>
            } @empty {
              <tr><td colspan="7" class="muted">{{ i18n.t('No controlled drugs received or used in these dates.') }}</td></tr>
            }
          </tbody>
        </table>
      </div>

      <div class="toolbar section">
        <h2 class="h5">{{ i18n.t('In stock now') }}</h2>
      </div>
      <div class="data-table table-responsive register-stock">
        <table class="table table-sm align-middle">
          <tbody>
            @for (p of d.products; track p.product_id) {
              <tr>
                <td><a [routerLink]="['/records/products', p.product_id]">{{ p.name }}</a></td>
                <td class="text-nowrap">{{ p.stock }}@if (p.unit) { <span class="muted small"> {{ p.unit }}</span> }</td>
              </tr>
            } @empty {
              <tr><td colspan="2" class="muted">{{ i18n.t('No materials in the category «%s».', i18n.t('Controlled drug')) }}</td></tr>
            }
          </tbody>
        </table>
      </div>
    }
  `,
})
export class RegisterPage {
  protected i18n = inject(I18n);
  private api = inject(Api);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private query = toSignal(this.route.queryParamMap, { requireSync: true });
  protected data = signal<Register | null>(null);
  private range = computed(() => ({ from: this.query().get('from') ?? '', to: this.query().get('to') ?? '' }));

  constructor() {
    effect(() => {
      const range = this.range();
      untracked(() => this.api.get<Register>('stock/register', range).then(d => this.data.set(d)));
    });
  }

  /** The period read, into the address and not onto the history [292]. */
  protected setRange(end: 'from' | 'to', date: string | null): void {
    const d = this.data();
    if (!date || !d) return; // cleared or half-typed
    samePage(this.router, this.route, { from: d.from, to: d.to, [end]: date }, false);
  }

  protected print(): void {
    window.print();
  }
}
