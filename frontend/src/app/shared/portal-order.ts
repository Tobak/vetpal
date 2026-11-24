import { Component, computed, effect, inject, input, output, signal, untracked } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { Dialog } from '../core/dialog';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { Meta } from '../core/meta';
import { NavCounts } from '../core/nav-counts';
import { money } from './money';

/** One order as its card reads it (App\Services\ProductOrderService::show). */
export interface PortalOrderCard {
  id: string;
  status: string;
  message: string | null;
  total: string;
  ordered_at: string | null;
  ready_at: string | null;
  answered_at: string | null;
  owner_id: string | null;
  owner: string | null;
  entry_id: string | null;
  lines: { name: string; unit: string | null; quantity: number; price: string; product_id: string | null }[];
}

/**
 * An order from the owners' portal, on its own card: what is on it, and the
 * clinic's three answers — set it aside (the owner is told it is ready),
 * hand it over, or decline it.
 *
 * Handing it over is the one answer that moves anything: the stock comes off
 * each material and the order goes into the books as income from the owner.
 * The box beside the button says how it was paid, as the money is usually
 * taken at the counter as the bag is handed across; «Not paid yet» leaves it
 * owed, to be taken later on the entry's own card like any other bill.
 *
 * The state moves here and nowhere else — the card's form draws it read-only
 * — and each answer is exactly once on the server, so two people at two
 * desks pressing at once answer it once and the second is told so.
 */
@Component({
  selector: 'app-portal-order',
  imports: [RouterLink],
  template: `
    @if (order(); as o) {
      <div class="card card-body mb-3">
        <h2 class="h5">{{ i18n.t('On the order') }}</h2>
        <div class="data-table table-responsive">
          <table class="table table-sm align-middle mb-2">
            <thead><tr>
              <th>{{ meta.singular('products') }}</th>
              <th class="text-end">{{ i18n.t('Quantity') }}</th>
              <th class="text-end d-none d-md-table-cell">{{ i18n.t('Price each') }}</th>
              <th class="text-end">{{ i18n.t('Amount') }}</th>
            </tr></thead>
            <tbody>
              @for (l of o.lines; track $index) {
                <tr>
                  <td>
                    @if (l.product_id) {
                      <a [routerLink]="['/records', 'products', l.product_id]">{{ l.name }}</a>
                    } @else { {{ l.name }} }
                    @if (l.unit) { <small class="muted"> · {{ l.unit }}</small> }
                  </td>
                  <td class="text-end">{{ l.quantity }}</td>
                  <td class="text-end text-nowrap d-none d-md-table-cell">{{ euro(l.price) }}</td>
                  <td class="text-end text-nowrap">{{ euro(+l.price * l.quantity) }}</td>
                </tr>
              }
            </tbody>
            <tfoot><tr>
              <th colspan="2">{{ i18n.t('Total') }}</th>
              <th class="d-none d-md-table-cell"></th>
              <th class="text-end text-nowrap">{{ euro(o.total) }}</th>
            </tr></tfoot>
          </table>
        </div>

        @if (open()) {
          <p class="muted small mb-2">
            {{ i18n.t('The owner pays at the clinic. Handing it over takes it off the stock and puts it in the books.') }}
          </p>
          <div class="d-flex flex-wrap gap-2 align-items-center">
            @if (o.status === 'pending') {
              <button type="button" class="btn btn-outline-primary" [disabled]="busy()" (click)="answer('ready')">
                {{ i18n.t('Ready to collect') }}
              </button>
            }
            <select class="form-select form-select-sm w-auto" [attr.aria-label]="i18n.t('How it was paid')"
                    (change)="method.set($any($event.target).value)">
              <option value="" [selected]="method() === ''">{{ i18n.t('Not paid yet') }}</option>
              @for (c of methods(); track c) {
                <option [value]="c" [selected]="c === method()">{{ methodLabel(c) }}</option>
              }
            </select>
            <button type="button" class="btn btn-primary" [disabled]="busy()" (click)="answer('collected')">
              {{ i18n.t('Handed over') }}
            </button>
            <button type="button" class="btn btn-outline-danger" [disabled]="busy()" (click)="decline()">
              {{ i18n.t('Decline') }}
            </button>
          </div>
        } @else if (o.entry_id) {
          <p class="mb-0">
            <a [routerLink]="['/records', 'ledger_entries', o.entry_id]" [queryParams]="{ return: returnTo() }">
              {{ i18n.t('The entry in the books') }}
            </a>
          </p>
        }
      </div>
    }
  `,
})
export class PortalOrderCardComponent {
  protected i18n = inject(I18n);
  protected meta = inject(Meta);
  private api = inject(Api);
  private dialog = inject(Dialog);
  private flash = inject(Flash);
  private counts = inject(NavCounts);

  readonly orderId = input.required<string>();
  /** This card's address, for the entry to come back to. */
  readonly returnTo = input('');
  /** The state moved: the card's read-only boxes follow it. */
  readonly changed = output<PortalOrderCard>();

  protected order = signal<PortalOrderCard | null>(null);
  protected busy = signal(false);
  protected method = signal('');

  /** Still to be answered: waiting, or set aside. */
  protected open = computed(() => ['pending', 'ready'].includes(this.order()?.status ?? ''));

  /** The payments' own methods, less «Written off», which is not a way of being paid at a counter. */
  protected methods = computed(() => Object.keys(this.meta.table('payments')?.fields['method']?.options ?? {})
    .filter(c => c !== 'write_off'));

  constructor() {
    effect(() => {
      const id = this.orderId();
      untracked(() => void this.load(id));
    });
  }

  protected euro(amount: string | number): string {
    return money(+amount, this.i18n.lang());
  }

  protected methodLabel(code: string): string {
    const label = this.meta.table('payments')?.fields['method']?.options?.[code];

    return this.i18n.t(label ?? code);
  }

  protected async decline(): Promise<void> {
    const o = this.order();
    if (!o) return;
    const ok = await this.dialog.confirm({
      title: this.i18n.t('Decline this order?'),
      message: [o.owner, this.euro(o.total)].filter(Boolean).join(' — '),
      confirm: this.i18n.t('Decline'),
      danger: true,
    });
    if (ok) {
      await this.answer('declined');
    }
  }

  protected async answer(to: 'ready' | 'collected' | 'declined'): Promise<void> {
    if (this.busy()) return;
    this.busy.set(true);
    try {
      const r = await this.api.post<{ message: string; data: PortalOrderCard }>(
        `product-orders/${encodeURIComponent(this.orderId())}/${to}`, to === 'collected' ? { method: this.method() || null } : {});
      this.order.set(r.data);
      this.changed.emit(r.data);
      this.flash.next(r.message);
      this.counts.changed('product_orders');
    } catch (e) {
      // Answered meanwhile at another desk: said, and the card reads itself again.
      this.flash.next(apiErrors(e).map(m => this.i18n.t(m)).join(' '), 'danger');
      await this.load(this.orderId());
    } finally {
      this.busy.set(false);
    }
  }

  private async load(id: string): Promise<void> {
    try {
      const r = await this.api.get<{ data: PortalOrderCard }>(`product-orders/${encodeURIComponent(id)}`, {}, true);
      if (id === this.orderId()) {
        this.order.set(r.data);
        this.changed.emit(r.data);
      }
    } catch {
      // The card above still reads; only the lines and the buttons are missing.
    }
  }
}
