import { Component, computed, effect, inject, input, signal, untracked } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { Dialog } from '../core/dialog';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { Meta, Option } from '../core/meta';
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
  vat_rate: number | string;
}

/** The entry the lines add up to, once there is one. */
interface Entry {
  entry_id: string;
  amount: string;
  paid_amount: string;
  status: string;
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
 */
@Component({
  selector: 'app-charges',
  imports: [Combobox, Icon, RouterLink],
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
                  <td class="text-end d-none d-md-table-cell">{{ r.vat_rate }}</td>
                  <td class="text-end text-nowrap">{{ euro(+r.price * +r.quantity) }}</td>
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
              <th colspan="4">{{ i18n.t('Total') }}</th>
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
               [attr.aria-label]="i18n.t('VAT rate (%)')" [value]="vatRate()"
               (input)="vatRate.set($any($event.target).value)">
        <button type="button" class="btn btn-outline-secondary" [disabled]="!canAdd() || busy()" (click)="add()">+ {{ i18n.t('Add') }}</button>
      </div>

      @if (errors().length) {
        <div class="alert alert-danger mt-3 mb-0"><ul class="mb-0">@for (e of errors(); track e) { <li>{{ e }}</li> }</ul></div>
      }

      <!-- The bill these lines make, which the clinic records payments against. -->
      @if (entry(); as e) {
        <div class="charges-bill mt-3">
          <div>
            <strong>{{ euro(+e.amount) }}</strong>
            <span class="muted">{{ i18n.t('billed') }}</span>
            <span class="tag ms-2" [class]="e.status">{{ statusLabel(e.status) }}</span>
          </div>
          <div class="muted small">
            {{ i18n.t('Paid %s of %s.', euro(+e.paid_amount), euro(+e.amount)) }}
            @if (+e.amount > +e.paid_amount) {
              <strong class="ms-1">{{ i18n.t('Owed: %s', euro(+e.amount - +e.paid_amount)) }}</strong>
            }
          </div>
          <a [routerLink]="['/records', 'ledger_entries', e.entry_id]" [queryParams]="{ return: returnTo() }">{{
            i18n.t('Open the entry to record a payment') }} →</a>
        </div>
      } @else if (rows().length) {
        <p class="muted small mt-3 mb-0">{{ i18n.t('The bill appears as soon as a charge is saved.') }}</p>
      }
    </div>
  `,
})
export class Charges {
  protected i18n = inject(I18n);
  private api = inject(Api);
  private meta = inject(Meta);
  private flash = inject(Flash);
  private dialog = inject(Dialog);

  /** 'clinical_history' or 'appointments'. */
  readonly table = input.required<string>();
  /** The saved record the charges are on. */
  readonly recordId = input.required<string>();
  /** Where the entry's own card comes back to. */
  readonly returnTo = input('');

  protected rows = signal<Charge[]>([]);
  protected entry = signal<Entry | null>(null);
  protected services = signal<Option[]>([]);
  protected errors = signal<string[]>([]);
  protected busy = signal(false);

  protected pickedService = signal<string | null>(null);
  protected description = signal('');
  protected quantity = signal('1');
  protected price = signal('');
  protected vatRate = signal('');

  /** The field of 'charges' that points at this kind of parent. */
  private column = computed(() => (this.table() === 'appointments' ? 'appointment_id' : 'record_id'));

  protected total = computed(() => this.rows().reduce((sum, r) => sum + +r.price * +r.quantity, 0));

  protected canAdd = computed(() => this.description().trim() !== '' && this.price().trim() !== '');

  constructor() {
    this.meta.optionsFor('services').then(o => this.services.set(o));
    effect(() => {
      const [table, id] = [this.table(), this.recordId()];
      untracked(() => this.load(table, id));
    });
  }

  /** The lines and the bill, in the background: this is part of a card, not the page. */
  private async load(table: string, id: string): Promise<void> {
    const column = table === 'appointments' ? 'appointment_id' : 'record_id';
    const [charges, entries] = await Promise.all([
      this.api.get<{ data: Charge[] }>('records/charges', { [column]: id, limit: 100, sort: 'charge_id' }, true),
      this.api.get<{ data: Entry[] }>('records/ledger_entries', { [column]: id, limit: 1 }, true),
    ]);
    // The card may have moved on while these were in flight.
    if (this.recordId() !== id || this.table() !== table) return;
    this.rows.set(charges.data);
    this.entry.set(entries.data[0] ?? null);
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
        vat_rate: this.vatRate() || '0',
      });
      this.flash.next(r.message);
      this.pickedService.set(null);
      this.description.set('');
      this.quantity.set('1');
      this.price.set('');
      this.vatRate.set('');
      await this.load(this.table(), this.recordId());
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
      await this.load(this.table(), this.recordId());
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.busy.set(false);
    }
  }

  protected euro(eur: number): string {
    return money(eur, this.i18n.lang());
  }

  protected statusLabel(code: string): string {
    const f = this.meta.table('ledger_entries')?.fields['status'];
    return f ? this.meta.enumLabel(f, code) : code;
  }
}
