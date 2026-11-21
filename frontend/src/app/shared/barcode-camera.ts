import { Component, ElementRef, OnDestroy, inject, input, output, signal, viewChild } from '@angular/core';
import { I18n } from '../core/i18n';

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

/**
 * «Camera»: the device's camera reading one barcode and handing over what it
 * says, as it was read (`read`) — what that means is the card's to work out.
 * Drawn beside a box in a `.pack-scan-row`: «Scan the pack» (shared/pack-scan.ts)
 * and a material's «Barcode» (pages/edit-page.html) — and in the search of the
 * materials' and the batches' lists (pages/list-page.html), `small` there.
 *
 * Offered only where `BarcodeDetector` reads at least one of a pack's codes;
 * elsewhere there is no button rather than one that fails. No library is
 * loaded for it: the box and a scanner are the way in on a desk.
 *
 * Its host takes no place of its own (styles.css), so the button sits in the
 * row beside the box and the picture and any refusal wrap under it.
 */
@Component({
  selector: 'app-barcode-camera',
  template: `
    @if (available()) {
      <button type="button" class="btn btn-outline-secondary" [class.btn-sm]="small()" (click)="toggle()">
        {{ watching() ? i18n.t('Stop the camera') : i18n.t('Camera') }}
      </button>
    }
    @if (watching()) {
      <video #video class="pack-scan-video" muted playsinline></video>
    }
    @if (failed()) {
      <div class="form-text text-danger barcode-camera-said">{{ i18n.t('The camera could not be opened.') }}</div>
    }
  `,
})
export class BarcodeCamera implements OnDestroy {
  protected i18n = inject(I18n);

  /** A toolbar's button, beside a `form-control-sm` box. */
  readonly small = input(false);
  readonly read = output<string>();

  private video = viewChild<ElementRef<HTMLVideoElement>>('video');
  protected available = signal(false);
  protected watching = signal(false);
  protected failed = signal(false);
  private stream: MediaStream | null = null;
  private detector: Detector | null = null;
  private timer = 0;
  private looking = false;

  constructor() {
    const Reader = (window as unknown as { BarcodeDetector?: DetectorClass }).BarcodeDetector;
    if (Reader && 'mediaDevices' in navigator) { // none outside https and localhost
      Reader.getSupportedFormats().then(have => {
        const formats = FORMATS.filter(f => have.includes(f));
        if (formats.length) {
          this.detector = new Reader({ formats });
          this.available.set(true);
        }
      }).catch(() => undefined);
    }
  }

  ngOnDestroy(): void {
    this.stop();
  }

  protected async toggle(): Promise<void> {
    if (this.watching()) {
      this.stop();
      return;
    }
    this.failed.set(false);
    try {
      this.stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false });
    } catch {
      this.failed.set(true);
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

  private async look(video: HTMLVideoElement): Promise<void> {
    if (this.looking || !this.detector || video.readyState < 2) return;
    this.looking = true;
    try {
      const [code] = await this.detector.detect(video);
      if (code?.rawValue) {
        this.stop();
        this.read.emit(code.rawValue);
      }
    } catch {
      // A frame it could not read: the next one.
    } finally {
      this.looking = false;
    }
  }

  private stop(): void {
    window.clearInterval(this.timer);
    this.stream?.getTracks().forEach(t => t.stop());
    this.stream = null;
    this.watching.set(false);
  }
}
