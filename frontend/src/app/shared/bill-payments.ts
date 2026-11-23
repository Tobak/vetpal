import { Component, computed, effect, inject, input, output, signal, untracked } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { Dialog } from '../core/dialog';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { Meta } from '../core/meta';
import { DatePicker } from './date-picker';
import { Icon } from './icons';
import { money } from './money';

/** The books' entry this record made, once there is one. */
export interface Entry {
  entry_id: string;
  kind: string;
  amount: string;
  paid_amount: string;
  status: string;
}

/** What has been paid against that entry. */
interface Payment {
  payment_id: string;
  paid_on: string;
  amount: string;
  method: string;
}

/**
 * The money of one record: what its entry came to, what has been paid against
 * it, and the taking of one more payment — on the record's **own** card,
 * rather than the books → find the entry → add a payment it used to be.
 *
 * One piece, four readers, because the money is the same money wherever it
 * is: a visit's bill, an appointment's bill (`record_id` / `appointment_id`,
 * both inside `shared/charges.ts` under the lines that make them), a
 * delivery's cost to the supplier (`batch_id`, on the batch's own card) and
 * **the entry's own card** (`entryId`, where the record *is* the entry). It is
 * told which by `column` and reads the entry itself, which is also what makes
 * it say the right word: an income entry is «billed», an expense is «cost».
 *
 * It is the **same** block on all four, down to the line over it saying what
 * was billed, what has been paid and what is still owed: the money of an entry
 * reads the same wherever the entry is met, and on its own card that line is
 * now the only place the figures are worked out at all — Paid and Status are
 * read-only boxes of the form above it (the Registry's `readonly`), moved by a
 * payment and by nothing else. Only the link is left out there, since it would
 * point at the page it is on. `changed` hands the re-read entry back, so those
 * two boxes move the moment a payment is taken or removed, without the page
 * changing at all.
 *
 * Nothing here knows anything about money that the books don't. A payment is
 * an ordinary `payments` row written through `records/payments`, and
 * `App\Services\LedgerService::recount` moves the entry's `paid_amount` and
 * `status` by itself, exactly as it does when the payment is entered on the
 * entry's own card. What moved is the **place**, not the rule.
 *
 * The entry can move under it — a charge line added or taken off, a delivery's
 * cost changed — so the host bumps `reload` and the block reads itself again.
 */
@Component({
  selector: 'app-bill-payments',
  imports: [DatePicker, Icon, RouterLink],
  template: `
    @if (entry(); as e) {
      <div class="bill-block">
        <!-- What this came to, what has been paid of it and what is left:
             drawn on the entry's own card as well as on the record that made
             it, the figures being the same figures and the card's own Paid
             and Status boxes no longer something anybody can type into. -->
        <div>
          <strong>{{ euro(+e.amount) }}</strong>
          <span class="muted ms-1">{{ e.kind === 'expense' ? i18n.t('cost') : i18n.t('billed') }}</span>
          <span class="tag ms-2" [class]="e.status">{{ statusLabel(e.status) }}</span>
        </div>
        <div class="muted small">
          {{ i18n.t('Paid %s of %s.', euro(+e.paid_amount), euro(+e.amount)) }}
          @if (+e.amount > +e.paid_amount) {
            <strong class="ms-1">{{ i18n.t('Owed: %s', euro(+e.amount - +e.paid_amount)) }}</strong>
          }
        </div>

        <!-- What has already been paid. The dates read down the left edge as
             every date column here does; the figures are set right. -->
        @if (payments().length) {
          <div class="data-table table-responsive mt-3">
            <table class="table table-sm align-middle mb-0">
              <thead><tr>
                <th class="text-start">{{ meta.fieldLabel('payments', 'paid_on') }}</th>
                <th>{{ meta.fieldLabel('payments', 'method') }}</th>
                <th class="text-end">{{ meta.fieldLabel('payments', 'amount') }}</th>
                <th></th>
              </tr></thead>
              <tbody>
                @for (p of payments(); track p.payment_id) {
                  <tr>
                    <td class="text-start nowrap">{{ p.paid_on }}</td>
                    <td>{{ methodLabel(p.method) }}</td>
                    <td class="text-end nowrap">{{ euro(+p.amount) }}</td>
                    <td class="row-actions">
                      <button type="button" class="icon-btn danger" [disabled]="busy()"
                              [title]="i18n.t('Remove')" [attr.aria-label]="i18n.t('Remove')" (click)="removePayment(p)">
                        <app-icon name="delete" />
                      </button>
                    </td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
        }

        <!-- Taking one: the day, the sum and how it was paid. The box opens at
             what is still owed, which is what is handed over at the counter
             nine times in ten, and is typed over for a part payment or a
             deposit — a payment over the bill is a real thing, and what is
             owed is read as GREATEST(amount - paid, 0) wherever it counts. -->
        <div class="payment-row mt-3">
          <app-date-picker [inputId]="(column() || 'entry') + '-paid-on'" [small]="true" [required]="true" [value]="payOn()"
                           [ariaLabel]="meta.fieldLabel('payments', 'paid_on')" (valueChange)="payOn.set($event ?? '')" />
          <input class="form-control" type="text" inputmode="decimal"
                 [attr.aria-label]="meta.fieldLabel('payments', 'amount')"
                 [placeholder]="meta.fieldLabel('payments', 'amount')" [value]="payAmount()"
                 (input)="payAmount.set($any($event.target).value)">
          <select class="form-select" [attr.aria-label]="meta.fieldLabel('payments', 'method')"
                  (change)="payMethod.set($any($event.target).value)">
            @for (c of methods(); track c) {
              <option [value]="c" [selected]="c === payMethod()">{{ methodLabel(c) }}</option>
            }
          </select>
          <button type="button" class="btn btn-outline-primary" [disabled]="!canPay() || busy()" (click)="pay()">
            + {{ i18n.t('Record payment') }}
          </button>
        </div>

        @if (errors().length) {
          <div class="alert alert-danger mt-3 mb-0"><ul class="mb-0">@for (er of errors(); track er) { <li>{{ er }}</li> }</ul></div>
        }

        <!-- The entry's own card is still where its notes, its category and a
             correction to the books themselves are — unless this is that card. -->
        @if (!entryId()) {
          <a [routerLink]="['/records', 'ledger_entries', e.entry_id]" [queryParams]="{ return: returnTo() }">{{
            i18n.t('Open the entry') }} →</a>
        }
      </div>
    } @else if (nothingYet()) {
      <p class="muted small mt-3 mb-0">{{ nothingYet() }}</p>
    }
  `,
})
export class BillPayments {
  protected i18n = inject(I18n);
  protected meta = inject(Meta);
  private api = inject(Api);
  private flash = inject(Flash);
  private dialog = inject(Dialog);

  /** Which link of `ledger_entries` this record is: record_id, appointment_id or batch_id. */
  readonly column = input('');
  /** The saved record the entry hangs off. */
  readonly recordId = input('');
  /** The entry itself, on its own card: given this, the two above are not read. */
  readonly entryId = input('');
  /** Where the entry's own card comes back to. */
  readonly returnTo = input('');
  /** Bumped by the host when the entry may have moved under us (a charge line). */
  readonly reload = input(0);
  /** What to say while there is no entry at all; nothing is drawn when it is empty. */
  readonly nothingYet = input('');
  /**
   * The entry as it stands after a payment was taken or taken back, for a host
   * showing its figures itself: the entry's own card moves its Paid and Status
   * boxes with it, so the money changes in front of the reader rather than the
   * next time the card is opened.
   */
  readonly changed = output<Entry>();

  protected entry = signal<Entry | null>(null);
  protected payments = signal<Payment[]>([]);
  protected errors = signal<string[]>([]);
  protected busy = signal(false);

  /** The payment being taken: today, what is still owed, and cash at the counter. */
  protected payOn = signal(today());
  protected payAmount = signal('');
  protected payMethod = signal('cash');

  /** How a payment can have been made, in the Registry's own order. */
  protected methods = computed(() => Object.keys(this.meta.table('payments')?.fields['method']?.options ?? {}));
  /** A sum to take, and an entry to take it against. */
  protected canPay = computed(() => this.entry() !== null && this.payOn() !== '' && +this.payAmount() > 0);

  constructor() {
    effect(() => {
      const [column, id] = [this.column(), this.recordId()];
      this.entryId();
      this.reload(); // read, so a bump re-runs this
      untracked(() => this.load(column, id));
    });
  }

  /**
   * The entry and what has been paid off it, in the background: this is part of
   * a card, not the page. The payments hang off the entry, so they can only be
   * asked for once it is known — a second trip, and only for a bill that
   * exists at all.
   */
  private async load(column: string, id: string): Promise<void> {
    const own = this.entryId();
    // The entry itself, or the one entry pointing at this record.
    const entry = own
      ? (await this.api.get<{ data: Entry }>(`records/ledger_entries/${encodeURIComponent(own)}`, {}, true)).data
      : (await this.api.get<{ data: Entry[] }>('records/ledger_entries', { [column]: id, limit: 1 }, true)).data[0] ?? null;
    if (this.recordId() !== id || this.column() !== column || this.entryId() !== own) return; // the card moved on
    this.entry.set(entry);
    const paid = entry === null ? [] : (await this.api.get<{ data: Payment[] }>('records/payments',
      { entry_id: entry.entry_id, limit: 100, sort: 'paid_on' }, true)).data;
    if (this.recordId() !== id || this.column() !== column || this.entryId() !== own) return;
    this.payments.set(paid);
    // The box opens at what is left to pay, which is what is being handed over.
    const owed = entry === null ? 0 : +entry.amount - +entry.paid_amount;
    this.payAmount.set(owed > 0 ? owed.toFixed(2) : '');
  }

  /**
   * Take a payment against this entry. Nothing is asked first: it can be taken
   * off again from the row it makes, right above.
   */
  protected async pay(): Promise<void> {
    const entry = this.entry();
    if (!entry || !this.canPay() || this.busy()) return;
    this.busy.set(true);
    this.errors.set([]);
    try {
      const r = await this.api.post<{ message: string }>('records/payments', {
        entry_id: entry.entry_id,
        paid_on: this.payOn(),
        amount: this.payAmount(),
        method: this.payMethod(),
      });
      this.flash.next(r.message);
      this.payOn.set(today());
      await this.load(this.column(), this.recordId()); // re-fills the box with what is left
      this.told();
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.busy.set(false);
    }
  }

  /** Taking one back: asked for first, as removing a charge line is. */
  protected async removePayment(row: Payment): Promise<void> {
    const ok = await this.dialog.confirm({
      title: this.i18n.t('Remove the payment?'),
      message: this.i18n.t('The payment of %s will be taken off this bill.', this.euro(+row.amount)),
      confirm: this.i18n.t('Remove'),
      danger: true,
    });
    if (!ok) return;
    this.busy.set(true);
    this.errors.set([]);
    try {
      const r = await this.api.delete<{ message: string }>(`records/payments/${encodeURIComponent(row.payment_id)}`);
      this.flash.next(r.message);
      await this.load(this.column(), this.recordId());
      this.told();
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.busy.set(false);
    }
  }

  /**
   * The entry as it now stands, for a host drawing its figures itself. Said
   * after the re-read, so what it hands over is the server's own answer —
   * `paid_amount` and `status` are the books' doing (LedgerService::recount),
   * never worked out here.
   */
  private told(): void {
    const entry = this.entry();
    if (entry) this.changed.emit(entry);
  }

  protected euro(eur: number): string {
    return money(eur, this.i18n.lang());
  }

  protected statusLabel(code: string): string {
    const f = this.meta.table('ledger_entries')?.fields['status'];

    return f ? this.meta.enumLabel(f, code) : code;
  }

  protected methodLabel(code: string): string {
    const f = this.meta.table('payments')?.fields['method'];

    return f ? this.meta.enumLabel(f, code) : code;
  }
}

/** Today as the API writes a date (the local day, never UTC). */
function today(): string {
  const d = new Date();

  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}
