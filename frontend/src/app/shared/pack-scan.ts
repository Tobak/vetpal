import { Component, ElementRef, inject, input, output, signal, viewChild } from '@angular/core';
import { Api, apiErrors } from '../core/api';
import { I18n } from '../core/i18n';
import { BarcodeCamera } from './barcode-camera';

/** What GET /api/stock/scan answers about a pack (StockService::scan). */
export interface Pack {
  gtin: string;
  lot: string | null;
  expiry: string | null;
  serial: string | null;
  product: { product_id: string; name: string; unit: string | null } | null;
  batch: { batch_id: string; lot_number: string; expiry_date: string | null; quantity: number | null } | null;
}

/** The GS separator a keyboard-mode scanner sends as Ctrl+], which a box would otherwise never receive. */
const GS = '\x1D';

/**
 * «Scan the pack»: a box a barcode scanner types into (or a person types the
 * digits under the bars into), and — where the browser can read codes itself —
 * the device's camera. What was read is asked of the server
 * (`GET /api/stock/scan`), which reads it the GS1 way and names the clinic's
 * material and lot, and the answer is handed to the card that holds this
 * (`scanned`): a new batch fills in its material, lot and expiry; a visit adds
 * a material used.
 *
 * Two things a scanner does that a keyboard does not. It sends the 2D code's
 * field separator as Ctrl+], which is put back into the box here as the GS
 * character it stands for, so a lot and a serial are never run together. And
 * its Enter ends the scan: it is taken here, never left to submit the card.
 *
 * The camera is shared/barcode-camera.ts, which hands over what it read as a
 * scanner would have typed it.
 */
@Component({
  selector: 'app-pack-scan',
  imports: [BarcodeCamera],
  template: `
    <div class="pack-scan">
      <label class="form-label" [for]="inputId()">{{ i18n.t('Scan the pack') }}</label>
      <div class="pack-scan-row">
        <input #box class="form-control" [id]="inputId()" autocomplete="off" spellcheck="false" autocapitalize="off"
               [placeholder]="i18n.t('Barcode on the pack')" [disabled]="busy()" (keydown)="onKey($event)">
        <app-barcode-camera (read)="ask($event)" />
      </div>
      @if (said(); as s) {
        <div class="form-text" [class.text-danger]="s.bad">{{ s.text }}</div>
      }
      <div class="form-text">{{ i18n.t('With a barcode scanner, or typed. The 2D code on a medicine’s pack fills in the material, the lot and the expiry date; a plain barcode, the material.') }}</div>
    </div>
  `,
})
export class PackScan {
  protected i18n = inject(I18n);
  private api = inject(Api);

  readonly inputId = input('pack-scan');
  /** What to say when the barcode is on none of the clinic's materials: the card knows what happens next. */
  readonly unknownHint = input('');
  readonly scanned = output<Pack>();

  private box = viewChild<ElementRef<HTMLInputElement>>('box');
  protected busy = signal(false);
  protected said = signal<{ text: string; bad: boolean } | null>(null);

  protected onKey(e: KeyboardEvent): void {
    const box = e.target as HTMLInputElement;
    if (e.ctrlKey && (e.key === ']' || e.code === 'BracketRight')) {
      e.preventDefault();
      box.setRangeText(GS, box.selectionStart ?? box.value.length, box.selectionEnd ?? box.value.length, 'end');
    } else if (e.key === 'Enter') {
      e.preventDefault(); // the scan's end, never the card's Save
      if (box.value.trim()) this.ask(box.value);
    }
  }

  protected async ask(code: string): Promise<void> {
    this.busy.set(true);
    try {
      const pack = await this.api.get<Pack>('stock/scan', { code: code.trim() }, true);
      this.said.set({ text: this.describe(pack), bad: false });
      const box = this.box()?.nativeElement;
      if (box) box.value = '';
      this.scanned.emit(pack);
    } catch (e) {
      this.said.set({ text: apiErrors(e).map(m => this.i18n.t(m)).join(' '), bad: true });
    } finally {
      this.busy.set(false);
      // After the change detection that enables it again, so a second pack can be scanned straight away.
      setTimeout(() => this.box()?.nativeElement.focus({ preventScroll: true }));
    }
  }

  /** «Αντιλυσσικό εμβόλιο · παρτίδα AB12 · λήγει 2027-01-31», or what the card says of an unknown barcode. */
  private describe(p: Pack): string {
    const parts = [
      p.product ? `«${p.product.name}»` : this.i18n.t('No material has the barcode %s yet.', p.gtin.replace(/^0+(?=\d{13})/, '')),
      p.lot ? `${this.i18n.t('Lot')} ${p.lot}` : '',
      p.expiry ? this.i18n.t('expires %s', p.expiry) : '',
    ].filter(Boolean);

    return parts.join(' · ') + (p.product ? '' : ` ${this.unknownHint()}`.trimEnd());
  }
}
