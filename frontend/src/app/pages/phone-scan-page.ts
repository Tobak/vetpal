import { Component, ElementRef, inject, signal, viewChild } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { I18n } from '../core/i18n';
import { BarcodeCamera } from '../shared/barcode-camera';
import { Icon } from '../shared/icons';

/** What a pairing says about itself (App\Services\ScanRelayService::look). */
interface Pairing {
  clinic: string;
  claimed: boolean;
}

/** Where this phone keeps the pairing's device secret, so a reload goes on scanning. */
const DEVICE_KEY = 'vetpal.scan-device.';

/**
 * /phone-scan/:token — **the phone lent to a desktop as its scanner** [455].
 * Opened from the QR code the desktop shows (shared/phone-scan-button.ts), and
 * public: the phone signs in to nothing, which is the whole point — with «one
 * login per account» a phone signed in would put the desktop out. The token
 * is all there is, and the first phone to open it is handed a device secret
 * (`POST …/claim`) that every scan carries, so a photo of the code taken
 * later scans nothing.
 *
 * The camera reads on (`keep`), each code going to the desktop's next poll and
 * listed here as sent. Where the browser cannot read codes itself (an iPhone:
 * Safari has no `BarcodeDetector`) the box is the way: typed, or filled by the
 * keyboard's own «scan text».
 *
 * Nothing of the clinic's records is shown or read here — only the practice's
 * name, which the desktop showed the code beside anyway.
 */
@Component({
  selector: 'app-phone-scan-page',
  imports: [BarcodeCamera, Icon],
  template: `
    <div class="login-box login-screen card card-body phone-scan-page">
      <h1 class="h4 mb-3"><img class="logo" src="favicon.svg?v=6" alt="" width="32" height="32">VetPal</h1>

      @if (loading()) {
        <p class="muted mb-0">{{ i18n.t('Loading…') }}</p>
      } @else if (ready() && pairing(); as p) {
        <p class="mb-2">{{ i18n.t('This phone is the scanner for %s. What it reads appears on the computer.', p.clinic) }}</p>
        <div class="pack-scan-row mb-2">
          <input #box class="form-control" autocomplete="off" spellcheck="false" autocapitalize="off"
                 [placeholder]="i18n.t('Barcode, or a code typed in')" (keydown.enter)="sendBox()">
          <button type="button" class="btn btn-primary" (click)="sendBox()">{{ i18n.t('Send') }}</button>
        </div>
        <app-barcode-camera [keep]="true" (read)="send($event)" />
        @for (e of errors(); track $index) { <div class="alert alert-danger mt-2 mb-0">{{ e }}</div> }
        @if (sent().length) {
          <ul class="phone-scan-sent">
            @for (c of sent(); track $index) { <li><app-icon name="check" [size]="14" /> {{ c }}</li> }
          </ul>
        }
      } @else {
        @for (e of errors(); track $index) { <div class="alert alert-danger">{{ e }}</div> }
        <p class="muted mb-0">{{ i18n.t('Show a new code on the computer and scan it again.') }}</p>
      }
    </div>
  `,
})
export class PhoneScanPage {
  protected i18n = inject(I18n);
  private api = inject(Api);
  private token = inject(ActivatedRoute).snapshot.paramMap.get('token') ?? '';

  protected loading = signal(true);
  protected ready = signal(false);
  protected pairing = signal<Pairing | null>(null);
  protected errors = signal<string[]>([]);
  /** What went to the computer, newest first: the last few, so the reader sees each scan land. */
  protected sent = signal<string[]>([]);
  private device = '';
  private box = viewChild<ElementRef<HTMLInputElement>>('box');

  constructor() {
    this.begin();
  }

  private async begin(): Promise<void> {
    try {
      const p = await this.api.get<Pairing>(`phone-scan/${this.token}`);
      this.pairing.set(p);
      this.device = this.kept();
      if (!this.device) {
        if (p.claimed) {
          this.errors.set([this.i18n.t('Another phone is already the scanner for this computer. Pair again from the computer.')]);
          return;
        }
        const r = await this.api.post<{ device: string }>(`phone-scan/${this.token}/claim`);
        this.device = r.device;
        this.keep(r.device);
      }
      this.ready.set(true);
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.loading.set(false);
    }
  }

  protected sendBox(): void {
    const box = this.box()?.nativeElement;
    if (box?.value.trim()) {
      this.send(box.value);
      box.value = '';
    }
  }

  protected async send(code: string): Promise<void> {
    this.errors.set([]);
    try {
      await this.api.post(`phone-scan/${this.token}`, { device: this.device, code }, undefined, true);
      this.sent.update(s => [code.replace(/\x1D/g, ' '), ...s].slice(0, 5));
    } catch (e) {
      this.errors.set(apiErrors(e));
      if ((e as { status?: number }).status === 404) this.ready.set(false);
    }
  }

  /** Session storage only: the secret is worth this tab's life, and a private window may refuse it. */
  private kept(): string {
    try {
      return sessionStorage.getItem(DEVICE_KEY + this.token) ?? '';
    } catch {
      return '';
    }
  }

  private keep(device: string): void {
    try {
      sessionStorage.setItem(DEVICE_KEY + this.token, device);
    } catch {
      // Not kept: a reload asks the computer for a new code, nothing worse.
    }
  }
}
