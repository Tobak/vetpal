import { Component, effect, inject, input, model, output, signal, untracked } from '@angular/core';
import { Api } from '../core/api';
import { I18n } from '../core/i18n';
import { Meta, Option } from '../core/meta';
import { Combobox } from './combobox';
import { Icon } from './icons';
import { Pack, PackScan } from './pack-scan';

/** One use of a material in the visit form; usage_id once saved. */
export interface MaterialRow {
  usage_id?: string;
  product_id: string | null;
  batch_id: string | null;
  quantity: string | null;
}

/**
 * The materials used in a visit, edited inside the visit's form and saved
 * with it (POST/PUT /api/visits): material, lot (only that material's) and
 * quantity per row. A saved visit's uses are loaded into the rows.
 */
@Component({
  selector: 'app-visit-materials',
  imports: [Combobox, Icon, PackScan],
  template: `
    <div class="visit-materials">
      @if (rows().length) {
        <div class="material-rows">
          <div class="material-row material-head d-none d-md-grid">
            <span>{{ i18n.t('Material') }}</span><span>{{ i18n.t('Lot') }}</span><span>{{ i18n.t('Quantity') }}</span><span></span>
          </div>
          @for (r of rows(); track $index; let i = $index) {
            <!-- Under md the head is hidden and a row stacks, so each box carries its own label. -->
            <div class="material-row">
              <label class="material-label d-md-none" [for]="'mat-product-' + i">{{ i18n.t('Material') }}</label>
              <app-combobox [inputId]="'mat-product-' + i" [options]="products()" [required]="true"
                            [value]="r.product_id" (valueChange)="update(i, { product_id: $event, batch_id: null })" />
              <label class="material-label d-md-none" [for]="'mat-batch-' + i">{{ i18n.t('Lot') }}</label>
              <app-combobox [inputId]="'mat-batch-' + i" [options]="batches()" [value]="r.batch_id" [parentValue]="r.product_id"
                            (valueChange)="update(i, { batch_id: $event })" (parentPick)="update(i, { product_id: $event })" />
              <label class="material-label d-md-none" [for]="'mat-qty-' + i">{{ i18n.t('Quantity') }}</label>
              <input class="form-control" type="number" inputmode="numeric" min="1" step="1" required [id]="'mat-qty-' + i"
                     [attr.aria-label]="i18n.t('Quantity')" [value]="r.quantity ?? ''" (input)="update(i, { quantity: $any($event.target).value })">
              <button type="button" class="icon-btn danger" [title]="i18n.t('Remove')" [attr.aria-label]="i18n.t('Remove')" (click)="remove(i)">
                <app-icon name="delete" />
              </button>
            </div>
          }
        </div>
      } @else {
        <p class="muted mb-2">{{ i18n.t('No materials used.') }}</p>
      }
      <button type="button" class="btn btn-outline-secondary btn-sm" (click)="add()">+ {{ i18n.t('Add material') }}</button>
      <div class="form-text">{{ i18n.t('Saved with the visit; the stock and the lots change when you save.') }}</div>
      <!-- Or the pack itself: its material and lot as a row, a second pack of the same lot one more. -->
      <app-pack-scan inputId="visit-pack-scan" (scanned)="addPack($event)"
                     [unknownHint]="i18n.t('Give the material its barcode on its card, or scan the pack when you receive a batch of it.')" />
    </div>
  `,
})
export class VisitMaterials {
  protected i18n = inject(I18n);
  protected meta = inject(Meta);
  private api = inject(Api);

  /** The saved visit whose uses to load; null for a new one. */
  readonly recordId = input<string | null>(null);
  readonly rows = model<MaterialRow[]>([]);
  /**
   * The rows as they were **stored**, said once they are here. The card holding
   * this form has to know what the visit used before anybody touched it, or it
   * cannot tell a material added by the reader from one that was always there —
   * and asking «leave without saving?» over the rows we loaded ourselves would
   * be a question about nothing.
   */
  readonly loaded = output<MaterialRow[]>();
  protected products = signal<Option[]>([]);
  protected batches = signal<Option[]>([]);

  constructor() {
    this.meta.optionsFor('products').then(o => this.products.set(o));
    this.meta.optionsFor('stock_batches').then(o => this.batches.set(o));
    effect(() => {
      const id = this.recordId();
      untracked(() => this.load(id));
    });
  }

  private async load(id: string | null): Promise<void> {
    if (!id) {
      this.rows.set([]);
      this.loaded.emit([]);
      return;
    }
    const r = await this.api.get<{ data: Record<string, string | number | null>[] }>('records/stock_usage', { record_id: id, limit: 100, sort: 'usage_id' }, true);
    const rows = r.data.map(u => ({
      usage_id: String(u['usage_id']), product_id: str(u['product_id']), batch_id: str(u['batch_id']), quantity: str(u['quantity']),
    }));
    this.rows.set(rows);
    this.loaded.emit(rows);
  }

  protected add(): void {
    this.rows.update(r => [...r, { product_id: null, batch_id: null, quantity: '1' }]);
  }

  /**
   * A scanned pack: a row of its material and — where the clinic has received
   * that lot — its lot, one of it. The same material and lot scanned again is
   * the same row, one more, which is what scanning three vials is saying.
   */
  protected addPack(p: Pack): void {
    if (!p.product) return;
    const product = p.product.product_id;
    const batch = p.batch?.batch_id ?? null;
    const i = this.rows().findIndex(r => r.product_id === product && r.batch_id === batch);
    if (i >= 0) {
      this.update(i, { quantity: String((Number(this.rows()[i].quantity) || 0) + 1) });
    } else {
      this.rows.update(r => [...r, { product_id: product, batch_id: batch, quantity: '1' }]);
    }
  }

  protected remove(i: number): void {
    this.rows.update(r => r.filter((_, j) => j !== i));
  }

  protected update(i: number, change: Partial<MaterialRow>): void {
    this.rows.update(r => r.map((row, j) => (j === i ? { ...row, ...change } : row)));
  }
}

function str(v: string | number | null | undefined): string | null {
  return v == null ? null : String(v);
}
