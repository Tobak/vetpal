import { Component, computed, inject, signal } from '@angular/core';
import { Api, apiErrors } from '../core/api';
import { Dialog } from '../core/dialog';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { money } from '../shared/money';
import { PortalOrder, PortalProduct, PortalShopPayload, dayAndTime } from './portal-data';

/** The words for an order's state, the Registry's own options (product_orders.status). */
const ORDER_WORDS: Record<string, string> = {
  pending: 'Pending', ready: 'Ready to collect', collected: 'Picked up', declined: 'Declined', withdrawn: 'Withdrawn',
};

/**
 * /portal/shop — ordering from your clinic, to collect and **pay for at the
 * clinic**.
 *
 * What is here is what the practice has marked as sold in the portal and
 * priced: food, consumables, the odd lead — never a medicine, which is
 * supplied on a prescription. An item that is not on the shelf right now can
 * still be ordered; the page says the clinic will get it in, and never how
 * many there are.
 *
 * Nothing is paid here and nothing is promised: the bar says the order was
 * sent, the clinic sets it aside and the owner is told it is ready (a push,
 * where they asked for those), and the money changes hands at the counter.
 * One basket per practice, because an order is one clinic's to fill.
 */
@Component({
  selector: 'app-portal-shop-page',
  template: `
    <h1 class="h3 mb-1">{{ i18n.t('Order from your clinic') }}</h1>
    <p class="muted mb-3">{{ i18n.t('You collect your order at the clinic and pay for it there.') }}</p>

    @if (errors().length) {
      <div class="alert alert-danger"><ul class="mb-0">
        @for (e of errors(); track $index) { <li>{{ i18n.t(e) }}</li> }
      </ul></div>
    }

    @if (data(); as d) {
      @for (c of selling(); track c.id) {
        @if (selling().length > 1) { <h2 class="h5 section-head"><span class="section-plain">{{ c.name }}</span></h2> }
        <ul class="portal-shop">
          @for (p of productsOf(c.id); track p.id) {
            <li>
              <span class="portal-shop-what">
                <strong>{{ p.name }}</strong>
                <small class="muted">
                  {{ euro(p.price) }}@if (p.unit) { · {{ p.unit }} }
                  @if (!p.available) { · {{ i18n.t('Not in stock: the clinic will order it in for you to collect') }} }
                </small>
              </span>
              <span class="portal-shop-qty" role="group" [attr.aria-label]="i18n.t('How many: %s', p.name)">
                <button type="button" class="btn btn-sm btn-outline-secondary" [disabled]="!qty(p)"
                        [attr.aria-label]="i18n.t('One less')" (click)="add(p, -1)">−</button>
                <output aria-live="polite">{{ qty(p) }}</output>
                <button type="button" class="btn btn-sm btn-outline-secondary" [disabled]="qty(p) >= 99"
                        [attr.aria-label]="i18n.t('One more')" (click)="add(p, 1)">+</button>
              </span>
            </li>
          }
        </ul>
        @if (totalAt(c.id); as total) {
          <div class="portal-shop-basket">
            <label class="form-label" [for]="'shop-message-' + c.id">{{ i18n.t('A word for the clinic') }}</label>
            <input class="form-control" [id]="'shop-message-' + c.id" type="text" maxlength="255" autocomplete="off"
                   [placeholder]="i18n.t('e.g. I will come by on Friday')"
                   [value]="messages()[c.id] || ''" (input)="note(c.id, $any($event.target).value)">
            <p class="mb-0 mt-2"><strong>{{ i18n.t('Total') }}: {{ euro(total) }}</strong>
              <small class="muted"> · {{ i18n.t('VAT included. You pay at the clinic.') }}</small></p>
            <div class="portal-ask mt-2">
              <button type="button" class="btn btn-primary" [disabled]="sending()" (click)="send(c.id)">
                {{ sending() ? i18n.t('Saving…') : i18n.t('Send the order') }}
              </button>
            </div>
          </div>
        }
      } @empty {
        <div class="alert alert-warning">{{ i18n.t('Your clinic does not sell anything through the portal yet.') }}</div>
      }

      @if (d.orders.length) {
        <h2 class="h5 section-head"><span class="section-plain">{{ i18n.t('Your orders') }}</span></h2>
        <ul class="portal-orders">
          @for (o of d.orders; track o.clinic_id + o.id) {
            <li>
              <div class="portal-order-head">
                <span>
                  {{ o.ordered_at ? dayAndTime(o.ordered_at, i18n.lang()) : '' }}
                  @if (manyClinics()) { <small class="muted"> · {{ clinicName(o.clinic_id) }}</small> }
                </span>
                <span class="tag" [class]="'tag ' + o.status">{{ i18n.t(word(o.status)) }}</span>
              </div>
              <ul class="portal-order-lines">
                @for (l of o.lines; track $index) {
                  <li>{{ l.quantity }} × {{ l.name }} <span class="muted">{{ euro(+l.price * l.quantity) }}</span></li>
                }
              </ul>
              <div class="portal-order-head">
                <strong>{{ i18n.t('Total') }}: {{ euro(o.total) }}</strong>
                @if (o.status === 'pending') {
                  <button type="button" class="btn btn-sm btn-outline-secondary" [disabled]="busy() === key(o)" (click)="withdraw(o)">
                    {{ i18n.t('Withdraw') }}
                  </button>
                }
              </div>
              @if (o.message) { <small class="muted d-block">«{{ o.message }}»</small> }
            </li>
          }
        </ul>
      }
    }
  `,
})
export class PortalShopPage {
  protected i18n = inject(I18n);
  private api = inject(Api);
  private dialog = inject(Dialog);
  private flash = inject(Flash);

  protected data = signal<PortalShopPayload | null>(null);
  protected errors = signal<string[]>([]);
  /** The baskets: `clinic:product` → how many. */
  protected basket = signal<Record<string, number>>({});
  protected messages = signal<Record<number, string>>({});
  protected sending = signal(false);
  protected busy = signal('');
  protected readonly dayAndTime = dayAndTime;

  /** The practices that sell something here, in the order the server names them. */
  protected selling = computed(() => {
    const d = this.data();
    const ids = new Set(d?.products.map(p => p.clinic_id) ?? []);

    return d?.clinics.filter(c => ids.has(c.id)) ?? [];
  });

  protected manyClinics = computed(() => (this.data()?.clinics.length ?? 0) > 1);

  constructor() {
    void this.load();
  }

  protected productsOf(clinic: number): PortalProduct[] {
    return this.data()?.products.filter(p => p.clinic_id === clinic) ?? [];
  }

  protected clinicName(id: number): string {
    return this.data()?.clinics.find(c => c.id === id)?.name ?? '';
  }

  protected qty(p: PortalProduct): number {
    return this.basket()[`${p.clinic_id}:${p.id}`] ?? 0;
  }

  protected add(p: PortalProduct, by: number): void {
    const k = `${p.clinic_id}:${p.id}`;
    this.basket.update(b => {
      const n = Math.max(0, Math.min(99, (b[k] ?? 0) + by));
      const next = { ...b };
      if (n) next[k] = n; else delete next[k];

      return next;
    });
  }

  /** What one practice's basket comes to, in cents' honesty; 0 draws no basket. */
  protected totalAt(clinic: number): number {
    return this.productsOf(clinic).reduce((sum, p) => sum + Math.round(+p.price * 100) * this.qty(p), 0) / 100;
  }

  protected note(clinic: number, text: string): void {
    this.messages.update(m => ({ ...m, [clinic]: text }));
  }

  protected euro(amount: string | number): string {
    return money(+amount, this.i18n.lang());
  }

  protected word(status: string): string {
    return ORDER_WORDS[status] ?? status;
  }

  protected key(o: PortalOrder): string {
    return `${o.clinic_id}:${o.id}`;
  }

  protected async send(clinic: number): Promise<void> {
    if (this.sending()) return;
    const lines = this.productsOf(clinic).filter(p => this.qty(p)).map(p => ({ product_id: p.id, quantity: this.qty(p) }));
    if (!lines.length) return;
    this.sending.set(true);
    this.errors.set([]);
    try {
      const r = await this.api.post<{ message: string; data: PortalOrder }>(`portal/orders/${clinic}`, {
        lines, message: (this.messages()[clinic] ?? '').trim(),
      });
      this.flash.next(r.message);
      this.basket.update(b => Object.fromEntries(Object.entries(b).filter(([k]) => !k.startsWith(`${clinic}:`))));
      this.messages.update(m => ({ ...m, [clinic]: '' }));
      await this.reread();
    } catch (e) {
      this.errors.set(apiErrors(e));
      // A price list that changed meanwhile is read again, so the page says what is really for sale.
      await this.reread();
    } finally {
      this.sending.set(false);
    }
  }

  protected async withdraw(o: PortalOrder): Promise<void> {
    if (this.busy()) return;
    const ok = await this.dialog.confirm({
      title: this.i18n.t('Withdraw this order?'),
      message: `${this.clinicName(o.clinic_id)} — ${this.euro(o.total)}. ` + this.i18n.t('The clinic has not answered it yet.'),
      confirm: this.i18n.t('Withdraw'),
      danger: true,
    });
    if (!ok) return;
    this.busy.set(this.key(o));
    try {
      const r = await this.api.delete<{ message: string }>(`portal/orders/${o.clinic_id}/${encodeURIComponent(o.id)}`);
      this.flash.next(r.message);
    } catch (e) {
      this.flash.next(apiErrors(e).map(m => this.i18n.t(m)).join(' '), 'danger');
    } finally {
      this.busy.set('');
      await this.reread();
    }
  }

  private async load(): Promise<void> {
    try {
      this.data.set(await this.api.get<PortalShopPayload>('portal/shop'));
    } catch (e) {
      this.errors.set(apiErrors(e));
    }
  }

  /** Read again in the background: a page left standing where it fails. */
  private async reread(): Promise<void> {
    try {
      this.data.set(await this.api.get<PortalShopPayload>('portal/shop', {}, true));
    } catch {
      // Still right as far as it goes.
    }
  }
}
