import { Component, computed, effect, inject, input, signal, untracked } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { Dialog } from '../core/dialog';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { Meta, Option } from '../core/meta';
import { BillPayments } from './bill-payments';
import { Combobox } from './combobox';
import { Icon } from './icons';
import { money } from './money';

/** One billed line as the API hands it back. */
interface Charge {
  charge_id: string;
  service_id: string | null;
  description: string;
  quantity: number | string;
  price: string;
  discount: number | string | null;
  vat_rate: number | string;
}

/**
 * What a line comes to: its discount off price × quantity, rounded to cents
 * there — the way the books add it up (AccountingRepository::chargeTotals).
 */
function lineAmount(r: Charge): number {
  return Math.round(+r.price * +r.quantity * (100 - +(r.discount ?? 0))) / 100;
}


/**
 * What a visit or an appointment was charged, on its own card: pick a service
 * from the price list (which fills in the description, the price and the VAT,
 * all still changeable), a quantity, Add. Underneath, the entry the lines roll
 * up into — what it comes to, what has been paid and what is still owed.
 *
 * It **saves its own rows** through records/charges, the way shared/attachments.ts
 * manages its own files, rather than travelling with the parent form the way
 * shared/visit-materials.ts does through /api/visits. The reason is the
 * appointment: that endpoint is the visit's alone, and a clinic bills a
 * nail-clip appointment that never becomes a visit, so saving with the parent
 * would mean a second transactional endpoint and a second service for the same
 * component. The cost — lines only after the record itself is saved — is
 * exactly what files and every child list already ask for.
 *
 * The entry is never written here: adding or removing a line is what moves it
 * (App\Services\LedgerService, through the Registry's 'ledger' flag), so this
 * only has to read it again afterwards.
 *
 * **The money is taken under it**, by `shared/bill-payments.ts` — the entry
 * these lines make, what has been paid against it and the taking of one more,
 * at the counter where the animal is handed back. That piece is not this one's
 * because the money is the same money wherever it is: a delivery's cost to its
 * supplier is paid from the batch's own card by the very same block.
 */
@Component({
  selector: 'app-charges',
  imports: [BillPayments, Combobox, Icon],
  template: `
    <div class="card card-body mb-3 charges">
      <h2 class="h5">{{ i18n.t('Charges') }}</h2>

      @if (rows().length) {
        <div class="data-table table-responsive">
          <table class="table table-sm align-middle mb-0">
            <thead><tr>
              <th>{{ i18n.t('Description') }}</th>
              <th class="text-end">{{ i18n.t('Quantity') }}</th>
              <th class="text-end">{{ i18n.t('Price each') }}</th>
              @if (anyDiscount()) { <th class="text-end">{{ i18n.t('Discount (%)') }}</th> }
              <th class="text-end d-none d-md-table-cell">{{ i18n.t('VAT rate (%)') }}</th>
              <th class="text-end">{{ i18n.t('Amount') }}</th>
              <th></th>
            </tr></thead>
            <tbody>
              @for (r of rows(); track r.charge_id) {
                <tr>
                  <td>{{ r.description }}</td>
                  <td class="text-end">{{ r.quantity }}</td>
                  <td class="text-end text-nowrap">{{ euro(+r.price) }}</td>
                  @if (anyDiscount()) { <td class="text-end">{{ +(r.discount ?? 0) ? r.discount : '' }}</td> }
                  <td class="text-end d-none d-md-table-cell">{{ r.vat_rate }}</td>
                  <td class="text-end text-nowrap">{{ euro(amount(r)) }}</td>
                  <td class="row-actions">
                    <button type="button" class="icon-btn danger" [disabled]="busy()"
                            [title]="i18n.t('Remove')" [attr.aria-label]="i18n.t('Remove')" (click)="remove(r)">
                      <app-icon name="delete" />
                    </button>
                  </td>
                </tr>
              }
            </tbody>
            <tfoot><tr>
              <th [attr.colspan]="anyDiscount() ? 5 : 4">{{ i18n.t('Total') }}</th>
              <th class="text-end text-nowrap">{{ euro(total()) }}</th>
              <th></th>
            </tr></tfoot>
          </table>
        </div>
      } @else {
        <p class="muted mb-2">{{ i18n.t('Nothing charged yet.') }}</p>
      }

      <!-- Adding a line. The service fills the rest in; a one-off line needs no service. -->
      <div class="charge-row mt-3">
        <app-combobox inputId="charge-service" [options]="services()" [value]="pickedService()"
                      (valueChange)="pickService($event)" />
        <input class="form-control" type="text" [attr.aria-label]="i18n.t('Description')"
               [placeholder]="i18n.t('Description')" [value]="description()"
               (input)="description.set($any($event.target).value)">
        <input class="form-control" type="number" inputmode="numeric" min="1" step="1"
               [attr.aria-label]="i18n.t('Quantity')" [value]="quantity()"
               (input)="quantity.set($any($event.target).value)">
        <input class="form-control" type="text" inputmode="decimal" [attr.aria-label]="i18n.t('Price each')"
               [placeholder]="i18n.t('Price each')" [value]="price()" (input)="price.set($any($event.target).value)">
        <input class="form-control" type="number" inputmode="numeric" min="0" max="100" step="1"
               [attr.aria-label]="i18n.t('Discount (%)')" [title]="i18n.t('Discount (%)')"
               [placeholder]="i18n.t('Discount (%)')" [value]="discount()"
               (input)="discount.set($any($event.target).value)">
        <input class="form-control" type="number" inputmode="numeric" min="0" max="100" step="1"
               [attr.aria-label]="i18n.t('VAT rate (%)')" [value]="vatRate()"
               (input)="vatRate.set($any($event.target).value)">
        <button type="button" class="btn btn-outline-secondary" [disabled]="!canAdd() || busy()" (click)="add()">+ {{ i18n.t('Add') }}</button>
      </div>

      @if (errors().length) {
        <div class="alert alert-danger mt-3 mb-0"><ul class="mb-0">@for (e of errors(); track e) { <li>{{ e }}</li> }</ul></div>
      }

      <!-- The bill these lines make, and the money taken against it: the same
           piece a delivery's cost to its supplier is paid from. It reads the
           entry itself, so a line added or taken off here only has to tell it
           to look again (billVersion). -->
      <app-bill-payments [column]="column()" [recordId]="recordId()" [returnTo]="returnTo()"
                         [reload]="billVersion()"
                         [nothingYet]="rows().length ? i18n.t('The bill appears as soon as a charge is saved.') : ''" />
    </div>
  `,
})
export class Charges {
  protected i18n = inject(I18n);
  private api = inject(Api);
  protected meta = inject(Meta);
  private flash = inject(Flash);
  private dialog = inject(Dialog);

  /** 'clinical_history' or 'appointments'. */
  readonly table = input.required<string>();
  /** The saved record the charges are on. */
  readonly recordId = input.required<string>();
  /** Where the entry's own card comes back to. */
  readonly returnTo = input('');

  protected rows = signal<Charge[]>([]);
  protected services = signal<Option[]>([]);
  protected errors = signal<string[]>([]);
  protected busy = signal(false);

  protected pickedService = signal<string | null>(null);
  protected description = signal('');
  protected quantity = signal('1');
  protected price = signal('');
  protected discount = signal('');
  protected vatRate = signal('');

  /**
   * Bumped whenever a line is added or taken off: the entry under it is the
   * server's own doing (LedgerService), so the bill block is told to read
   * itself again rather than being handed a figure from here.
   */
  protected billVersion = signal(0);

  /** The field of 'charges' — and of 'ledger_entries' — that points at this kind of parent. */
  protected column = computed(() => (this.table() === 'appointments' ? 'appointment_id' : 'record_id'));

  protected total = computed(() => this.rows().reduce((sum, r) => sum + lineAmount(r), 0));

  /** The discount column only where a line has one: most bills have none. */
  protected anyDiscount = computed(() => this.rows().some(r => +(r.discount ?? 0) > 0));

  protected amount = lineAmount;

  protected canAdd = computed(() => this.description().trim() !== '' && this.price().trim() !== '');

  constructor() {
    this.meta.optionsFor('services').then(o => this.services.set(o));
    effect(() => {
      const [table, id] = [this.table(), this.recordId()];
      untracked(() => this.load(table, id));
    });
  }

  /** The lines, in the background: this is part of a card, not the page. */
  private async load(table: string, id: string): Promise<void> {
    const column = table === 'appointments' ? 'appointment_id' : 'record_id';
    const charges = await this.api.get<{ data: Charge[] }>('records/charges',
      { [column]: id, limit: 100, sort: 'charge_id' }, true);
    // The card may have moved on while that was in flight.
    if (this.recordId() !== id || this.table() !== table) return;
    this.rows.set(charges.data);
  }

  /**
   * A line has changed, so the entry under it has: the lines again, and the
   * bill told to read itself. Not done by `load()` itself, which also runs
   * when the card opens — and the block has already read itself by then.
   */
  private async reload(): Promise<void> {
    await this.load(this.table(), this.recordId());
    this.billVersion.update(v => v + 1);
  }

  /** Choosing a service fills the line in; everything stays editable afterwards. */
  protected pickService(id: string | null): void {
    this.pickedService.set(id);
    if (!id) return;
    this.api.get<{ data: Record<string, string> }>(`records/services/${encodeURIComponent(id)}`, {}, true)
      .then(r => {
        if (this.pickedService() !== id) return;
        this.description.set(r.data['name'] ?? '');
        this.price.set(r.data['price'] ?? '');
        this.vatRate.set(r.data['vat_rate'] ?? '');
      })
      .catch(() => undefined); // the name can be typed instead
  }

  protected async add(): Promise<void> {
    if (!this.canAdd() || this.busy()) return;
    this.busy.set(true);
    this.errors.set([]);
    try {
      const r = await this.api.post<{ message: string }>('records/charges', {
        [this.column()]: this.recordId(),
        service_id: this.pickedService(),
        description: this.description().trim(),
        quantity: this.quantity() || '1',
        price: this.price(),
        discount: this.discount() || '0',
        vat_rate: this.vatRate() || '0',
      });
      this.flash.next(r.message);
      this.pickedService.set(null);
      this.description.set('');
      this.quantity.set('1');
      this.price.set('');
      this.discount.set('');
      this.vatRate.set('');
      await this.reload();
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.busy.set(false);
    }
  }

  protected async remove(row: Charge): Promise<void> {
    // Removing a line is immediate here, so it is asked for first — the app's
    // own dialog, never a browser pop-up.
    const ok = await this.dialog.confirm({
      title: this.i18n.t('Remove the charge?'),
      message: this.i18n.t('«%s» will be taken off this bill.', row.description),
      confirm: this.i18n.t('Remove'),
      danger: true,
    });
    if (!ok) return;
    this.busy.set(true);
    this.errors.set([]);
    try {
      const r = await this.api.delete<{ message: string }>(`records/charges/${encodeURIComponent(row.charge_id)}`);
      this.flash.next(r.message);
      await this.reload();
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.busy.set(false);
    }
  }

  protected euro(eur: number): string {
    return money(eur, this.i18n.lang());
  }
}
