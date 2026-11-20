import { Component, ElementRef, OnDestroy, inject, input, output, signal, viewChild } from '@angular/core';
import { Api, apiErrors } from '../core/api';
import { I18n } from '../core/i18n';

/** What GET /api/stock/scan answers about a pack (StockService::scan). */
export interface Pack {
  gtin: string;
  lot: string | null;
  expiry: string | null;
  serial: string | null;
  product: { product_id: string; name: string; unit: string | null } | null;
  batch: { batch_id: string; lot_number: string; expiry_date: string | null; quantity: number | null } | null;
}

/** The browser's own barcode reader (Chrome on Android and macOS; not Safari, not Windows): not in TypeScript's lib yet. */
interface Detector {
  detect(source: HTMLVideoElement): Promise<{ rawValue: string }[]>;
}
interface DetectorClass {
  new (options: { formats: string[] }): Detector;
  getSupportedFormats(): Promise<string[]>;
}

/** The codes a pack carries: the 2D one on medicines and vaccines, and the linear ones on everything. */
const FORMATS = ['data_matrix', 'ean_13', 'ean_8', 'upc_a', 'code_128', 'qr_code'];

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
 * The camera is offered only where `BarcodeDetector` reads at least one of a
 * pack's codes; elsewhere there is no button rather than one that fails. No
 * library is loaded for it: the box and a scanner are the way in on a desk.
 */
@Component({
  selector: 'app-pack-scan',
  template: `
    <div class="pack-scan">
      <label class="form-label" [for]="inputId()">{{ i18n.t('Scan the pack') }}</label>
      <div class="pack-scan-row">
        <input #box class="form-control" [id]="inputId()" autocomplete="off" spellcheck="false" autocapitalize="off"
               [placeholder]="i18n.t('Barcode on the pack')" [disabled]="busy()" (keydown)="onKey($event)">
        @if (camera()) {
          <button type="button" class="btn btn-outline-secondary" (click)="toggleCamera()">
            {{ watching() ? i18n.t('Stop the camera') : i18n.t('Camera') }}
          </button>
        }
      </div>
      @if (watching()) {
        <video #video class="pack-scan-video" muted playsinline></video>
      }
      @if (said(); as s) {
        <div class="form-text" [class.text-danger]="s.bad">{{ s.text }}</div>
      }
      <div class="form-text">{{ i18n.t('With a barcode scanner, or typed. The 2D code on a medicine’s pack fills in the material, the lot and the expiry date; a plain barcode, the material.') }}</div>
    </div>
  `,
})
export class PackScan implements OnDestroy {
  protected i18n = inject(I18n);
  private api = inject(Api);

  readonly inputId = input('pack-scan');
  /** What to say when the barcode is on none of the clinic's materials: the card knows what happens next. */
  readonly unknownHint = input('');
  readonly scanned = output<Pack>();

  private box = viewChild<ElementRef<HTMLInputElement>>('box');
  private video = viewChild<ElementRef<HTMLVideoElement>>('video');
  protected busy = signal(false);
  protected said = signal<{ text: string; bad: boolean } | null>(null);
  protected camera = signal(false);
  protected watching = signal(false);
  private stream: MediaStream | null = null;
  private detector: Detector | null = null;
  private timer = 0;

  constructor() {
    const Reader = (window as unknown as { BarcodeDetector?: DetectorClass }).BarcodeDetector;
    if (Reader && 'mediaDevices' in navigator) { // none outside https and localhost
      Reader.getSupportedFormats().then(have => {
        const formats = FORMATS.filter(f => have.includes(f));
        if (formats.length) {
          this.detector = new Reader({ formats });
          this.camera.set(true);
        }
      }).catch(() => undefined);
    }
  }

  ngOnDestroy(): void {
    this.stopCamera();
  }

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

  private async ask(code: string): Promise<void> {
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

  protected async toggleCamera(): Promise<void> {
    if (this.watching()) {
      this.stopCamera();
      return;
    }
    try {
      this.stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false });
    } catch {
      this.said.set({ text: this.i18n.t('The camera could not be opened.'), bad: true });
      return;
    }
    this.watching.set(true);
    // The <video> is drawn by the change detection that follows.
    setTimeout(() => {
      const video = this.video()?.nativeElement;
      if (!video || !this.stream) return;
      video.srcObject = this.stream;
      video.play().catch(() => undefined);
      this.timer = window.setInterval(() => this.look(video), 250);
    });
  }

  private looking = false;

  private async look(video: HTMLVideoElement): Promise<void> {
    if (this.looking || !this.detector || video.readyState < 2) return;
    this.looking = true;
    try {
      const [code] = await this.detector.detect(video);
      if (code?.rawValue) {
        this.stopCamera();
        await this.ask(code.rawValue);
      }
    } catch {
      // A frame it could not read: the next one.
    } finally {
      this.looking = false;
    }
  }

  private stopCamera(): void {
    window.clearInterval(this.timer);
    this.stream?.getTracks().forEach(t => t.stop());
    this.stream = null;
    this.watching.set(false);
  }
}
