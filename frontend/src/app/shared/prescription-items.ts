import { Component, effect, inject, input, model, output, signal, untracked } from '@angular/core';
import { Api } from '../core/api';
import { I18n } from '../core/i18n';
import { Meta, Option } from '../core/meta';
import { Combobox } from './combobox';
import { Icon } from './icons';

/** One medicine on the prescription; item_id once saved. */
export interface MedicineRow {
  item_id?: string;
  product_id: string | null;
  medicine: string | null;
  form: string | null;
  strength: string | null;
  quantity: string | null;
  dose: string | null;
  frequency: string | null;
  route: string | null;
  days: string | null;
  /** 'yes' makes the whole prescription valid five days instead of three weeks. */
  antimicrobial: string;
  withdrawal_period: string | null;
  warnings: string | null;
  /** 'yes': saving also records it among what the animal takes at home. */
  add_to_medications: string;
  /** The medication that tick already made, if it has; written by the server. */
  medication_id?: string | null;
}

/**
 * An empty medicine, as the form offers one. The tick that sends it home is
 * the table's own answer (Registry: 'yes') and not this file's, so the card,
 * the API and an import all start from the same one.
 */
function blank(addToMedications: string): MedicineRow {
  return {
    product_id: null, medicine: null, form: null, strength: null, quantity: null, dose: null,
    frequency: null, route: null, days: null, antimicrobial: 'no', withdrawal_period: null,
    warnings: null, add_to_medications: addToMedications, medication_id: null,
  };
}

/**
 * The medicines on a prescription, written inside its form and saved with it
 * (POST/PUT /api/prescriptions) — the shape App\Services\VisitService gave a
 * visit's materials, for the same reason: a document and its lines are one
 * thing to save, and a refused line must leave nothing behind.
 *
 * A medicine is a block and not a table row: it carries what the law asks for
 * about each one (form, strength, quantity, the dosage regimen, warnings), and
 * a row of twelve boxes would be unreadable at any width.
 *
 * Choosing a material fills in the name and the antimicrobial answer — the way
 * a charge takes its price off the price list (shared/charges.ts) — and both
 * stay editable, because what is prescribed is the vet's words and not the
 * shelf's. A medicine the clinic does not stock needs no material at all.
 *
 * `fromMedication` is the other pre-fill, and the renewal of something the
 * animal is already on: the medication's own words (what it is, how much, how
 * often, how) come up as the first medicine, with **«Add to the medications»
 * off** — what is being renewed is on that list already, and a second row of
 * the same drug is not what anybody asked for.
 */
@Component({
  selector: 'app-prescription-items',
  imports: [Combobox, Icon],
  template: `
    <div class="rx-items">
      @for (r of rows(); track $index; let i = $index, count = $count) {
        <fieldset class="rx-item">
          <legend class="rx-item-head">
            <span>{{ i18n.t('Medicine %d of %d', i + 1, count) }}</span>
            <button type="button" class="icon-btn danger" [title]="i18n.t('Remove')" [attr.aria-label]="i18n.t('Remove')" (click)="remove(i)">
              <app-icon name="delete" />
            </button>
          </legend>

          <div class="row g-2">
            <div class="col-md-6">
              <label class="form-label" [for]="'rx-product-' + i">{{ label('product_id') }}</label>
              <app-combobox [inputId]="'rx-product-' + i" [options]="products()" [value]="r.product_id"
                            (valueChange)="pickProduct(i, $event)" />
            </div>
            <div class="col-md-6">
              <label class="form-label" [for]="'rx-medicine-' + i">
                {{ label('medicine') }}<span class="text-danger">*</span>
              </label>
              <input class="form-control" [id]="'rx-medicine-' + i" required maxlength="150"
                     [value]="r.medicine ?? ''" (input)="update(i, { medicine: text($event) })">
            </div>
            <div class="col-md-4">
              <label class="form-label" [for]="'rx-form-' + i">{{ label('form') }}</label>
              <input class="form-control" [id]="'rx-form-' + i" maxlength="100" [placeholder]="hint('form')"
                     [value]="r.form ?? ''" (input)="update(i, { form: text($event) })">
            </div>
            <div class="col-md-4">
              <label class="form-label" [for]="'rx-strength-' + i">{{ label('strength') }}</label>
              <input class="form-control" [id]="'rx-strength-' + i" maxlength="100" [placeholder]="hint('strength')"
                     [value]="r.strength ?? ''" (input)="update(i, { strength: text($event) })">
            </div>
            <div class="col-md-4">
              <label class="form-label" [for]="'rx-quantity-' + i">{{ label('quantity') }}</label>
              <input class="form-control" [id]="'rx-quantity-' + i" maxlength="100"
                     [value]="r.quantity ?? ''" (input)="update(i, { quantity: text($event) })">
            </div>
            <div class="col-md-3">
              <label class="form-label" [for]="'rx-dose-' + i">{{ label('dose') }}</label>
              <input class="form-control" [id]="'rx-dose-' + i" maxlength="100"
                     [value]="r.dose ?? ''" (input)="update(i, { dose: text($event) })">
            </div>
            <div class="col-md-3">
              <label class="form-label" [for]="'rx-frequency-' + i">{{ label('frequency') }}</label>
              <input class="form-control" [id]="'rx-frequency-' + i" maxlength="100"
                     [value]="r.frequency ?? ''" (input)="update(i, { frequency: text($event) })">
            </div>
            <div class="col-md-3">
              <label class="form-label" [for]="'rx-route-' + i">{{ label('route') }}</label>
              <select class="form-select" [id]="'rx-route-' + i" (change)="update(i, { route: value($event) })">
                <option value="">—</option>
                @for (code of routeCodes(); track code) {
                  <option [value]="code" [selected]="code === r.route">{{ routeLabel(code) }}</option>
                }
              </select>
            </div>
            <div class="col-md-3">
              <label class="form-label" [for]="'rx-days-' + i">{{ label('days') }}</label>
              <input class="form-control" type="number" inputmode="numeric" step="1" min="1" max="365" [id]="'rx-days-' + i"
                     [value]="r.days ?? ''" (input)="update(i, { days: text($event) })">
            </div>
            <div class="col-12">
              <label class="form-label" [for]="'rx-warnings-' + i">{{ label('warnings') }}</label>
              <input class="form-control" [id]="'rx-warnings-' + i" maxlength="255"
                     [value]="r.warnings ?? ''" (input)="update(i, { warnings: text($event) })">
            </div>
            <!-- For a food-producing animal the sheet must say the withdrawal
                 period, even when it is zero. Out of the way of a clinic that
                 never treats one, and there the moment it does. -->
            <div class="col-12">
              <details class="rx-food">
                <summary>{{ i18n.t('For food-producing animals') }}</summary>
                <label class="form-label mt-2" [for]="'rx-withdrawal-' + i">{{ label('withdrawal_period') }}</label>
                <input class="form-control" [id]="'rx-withdrawal-' + i" maxlength="100"
                       [value]="r.withdrawal_period ?? ''" (input)="update(i, { withdrawal_period: text($event) })">
              </details>
            </div>
            <div class="col-12 rx-ticks">
              <div class="form-check">
                <input class="form-check-input" type="checkbox" [id]="'rx-anti-' + i" [checked]="r.antimicrobial === 'yes'"
                       (change)="update(i, { antimicrobial: checked($event) })">
                <label class="form-check-label" [for]="'rx-anti-' + i">{{ label('antimicrobial') }}</label>
                <div class="form-text">{{ hint('antimicrobial') }}</div>
              </div>
              <div class="form-check">
                <!-- Already there: the tick has done its work and is left alone,
                     so saving again makes no second medication. -->
                <input class="form-check-input" type="checkbox" [id]="'rx-med-' + i" [disabled]="!!r.medication_id"
                       [checked]="r.add_to_medications === 'yes'" (change)="update(i, { add_to_medications: checked($event) })">
                <label class="form-check-label" [for]="'rx-med-' + i">{{ label('add_to_medications') }}</label>
                <div class="form-text">
                  {{ r.medication_id ? i18n.t('Already among what the animal takes at home.') : hint('add_to_medications') }}
                </div>
              </div>
            </div>
          </div>
        </fieldset>
      } @empty {
        <p class="muted mb-2">{{ i18n.t('No medicines yet. A prescription needs at least one.') }}</p>
      }
      <button type="button" class="btn btn-outline-secondary btn-sm" (click)="add()">+ {{ i18n.t('Add medicine') }}</button>
      <div class="form-text">{{ i18n.t('Saved with the prescription, which is then valid from the day it was issued.') }}</div>
    </div>
  `,
})
export class PrescriptionItems {
  protected i18n = inject(I18n);
  protected meta = inject(Meta);
  private api = inject(Api);

  /** The saved prescription whose medicines to load; null for a new one. */
  readonly prescriptionId = input<string | null>(null);
  /**
   * A new prescription renewing a medication (?from_medication=T003 on the
   * card's address): its first medicine is written out of that medication.
   */
  readonly fromMedication = input<string | null>(null);
  readonly rows = model<MedicineRow[]>([]);
  /**
   * The rows as they were **stored**, said once they are here — so the card
   * can tell a medicine the reader wrote from one it loaded itself, and asking
   * «leave without saving?» over the rows we loaded would be a question about
   * nothing (the same output a visit's materials carry).
   */
  readonly loaded = output<MedicineRow[]>();
  protected products = signal<Option[]>([]);

  constructor() {
    this.meta.optionsFor('products').then(o => this.products.set(o));
    effect(() => {
      const id = this.prescriptionId();
      const renew = this.fromMedication();
      untracked(() => this.load(id, renew));
    });
  }

  /** The field's own label and hint, out of the table definitions: no words of this component's own. */
  protected label(field: string): string {
    return this.meta.fieldLabel('prescription_items', field);
  }

  protected hint(field: string): string {
    const text = this.meta.table('prescription_items')?.fields[field]?.hint;
    return text ? this.i18n.t(text) : '';
  }

  protected routeCodes(): string[] {
    return Object.keys(this.meta.table('prescription_items')?.fields['route']?.options ?? {});
  }

  protected routeLabel(code: string): string {
    const f = this.meta.table('prescription_items')?.fields['route'];
    return f ? this.meta.enumLabel(f, code) : code;
  }

  private async load(id: string | null, renew: string | null = null): Promise<void> {
    if (!id) {
      // A new prescription opens with one medicine to write — the medication it
      // renews, where it is renewing one.
      const fresh = [renew ? await this.renewal(renew) : blank(this.tick())];
      this.rows.set(fresh);
      this.loaded.emit(fresh);
      return;
    }
    const r = await this.api.get<{ data: Record<string, string | number | null>[] }>(
      'records/prescription_items', { prescription_id: id, limit: 100, sort: 'item_id' }, true);
    const rows = r.data.map(i => ({
      item_id: String(i['item_id']),
      product_id: str(i['product_id']), medicine: str(i['medicine']), form: str(i['form']),
      strength: str(i['strength']), quantity: str(i['quantity']), dose: str(i['dose']),
      frequency: str(i['frequency']), route: str(i['route']), days: str(i['days']),
      antimicrobial: str(i['antimicrobial']) ?? 'no', withdrawal_period: str(i['withdrawal_period']),
      warnings: str(i['warnings']), add_to_medications: str(i['add_to_medications']) ?? 'no',
      medication_id: str(i['medication_id']),
    }));
    this.rows.set(rows);
    this.loaded.emit(rows);
  }

  protected add(): void {
    this.rows.update(r => [...r, blank(this.tick())]);
  }

  /** What «Add to the medications» says on a line nobody has touched yet. */
  private tick(): string {
    return String(this.meta.table('prescription_items')?.fields['add_to_medications']?.default ?? 'yes');
  }

  /**
   * A medication as the medicine that renews it. Its `drug` is the name with
   * the strength in it («Αμοξικιλλίνη 250 mg» — that is how a prescription
   * wrote it there), and it goes into the medicine box whole rather than being
   * guessed apart; the vet is reading the line anyway. A medication that has
   * gone in the meantime leaves an empty medicine and no error worth a word.
   */
  private async renewal(medicationId: string): Promise<MedicineRow> {
    const line = blank('no'); // it is already among what the animal takes
    try {
      const r = await this.api.get<{ data: Record<string, string | null> }>(
        `records/medications/${encodeURIComponent(medicationId)}`, {}, true);
      return {
        ...line,
        medicine: r.data['drug'] ?? null,
        dose: r.data['dose'] ?? null,
        frequency: r.data['frequency'] ?? null,
        route: r.data['route'] ?? null,
      };
    } catch {
      return line;
    }
  }

  protected remove(i: number): void {
    this.rows.update(r => r.filter((_, j) => j !== i));
  }

  protected update(i: number, change: Partial<MedicineRow>): void {
    this.rows.update(r => r.map((row, j) => (j === i ? { ...row, ...change } : row)));
  }

  /**
   * A material chosen: its name and whether it is an antimicrobial fill the
   * line in, and both stay editable. Emptying the box leaves what was typed —
   * the words are the vet's, and taking them away would delete work.
   */
  protected pickProduct(i: number, id: string | null): void {
    this.update(i, { product_id: id });
    if (!id) return;
    this.api.get<{ data: Record<string, string | null> }>(`records/products/${encodeURIComponent(id)}`, {}, true)
      .then(r => this.update(i, {
        medicine: r.data['name'] ?? null,
        antimicrobial: r.data['antimicrobial'] === 'yes' ? 'yes' : 'no',
      }))
      .catch(() => undefined); // the name is a convenience; a failed read leaves the line as it is
  }

  protected text(event: Event): string {
    return (event.target as HTMLInputElement).value;
  }

  protected value(event: Event): string | null {
    return (event.target as HTMLSelectElement).value || null;
  }

  protected checked(event: Event): string {
    return (event.target as HTMLInputElement).checked ? 'yes' : 'no';
  }
}

function str(v: string | number | null | undefined): string | null {
  return v == null ? null : String(v);
}
