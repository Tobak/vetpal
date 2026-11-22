import { Component, HostListener, inject, signal } from '@angular/core';
import { apiErrors } from '../core/api';
import { I18n } from '../core/i18n';
import { ScanRelay } from '../core/scan-relay';
import { Icon } from './icons';
import { QrCode } from './qr-code';

/**
 * «Scan with your phone» [455]: a button in the bar, beside the chat's, that
 * lends this desktop a phone as its scanner (core/scan-relay.ts). Pressed, it
 * opens a pairing and shows its QR code; the phone's camera opens the link,
 * signed in to nothing, so «one login per account» is never tripped. The
 * button turns the accent's colour while a phone is paired, and the panel
 * says so and offers to stop.
 *
 * Not drawn on a phone (`.phone-scan-host` in styles.css): a phone has its
 * own camera, and pairing it to itself is a puzzle, not a feature.
 */
@Component({
  selector: 'app-phone-scan-button',
  imports: [Icon, QrCode],
  host: { class: 'topbar-chat-host phone-scan-host' },
  template: `
    <button type="button" class="topbar-chat" [class.open]="open() || relay.phone()" [attr.aria-expanded]="open()"
            aria-controls="phone-scan-panel" [title]="i18n.t('Scan with your phone')"
            [attr.aria-label]="i18n.t('Scan with your phone')" (click)="toggle()">
      <app-icon name="scan-phone" [size]="18" />
      @if (relay.phone()) { <span class="phone-scan-dot" aria-hidden="true"></span> }
    </button>
    @if (open()) {
      <div class="phone-scan-panel" id="phone-scan-panel" role="dialog" [attr.aria-label]="i18n.t('Scan with your phone')">
        <h2 class="h6">{{ i18n.t('Scan with your phone') }}</h2>
        @if (relay.pairing(); as p) {
          @if (relay.phone()) {
            <p class="phone-scan-on"><app-icon name="check" [size]="16" /> {{ i18n.t('The phone is paired. What it scans lands here: in the box being scanned into, or in the search.') }}</p>
          } @else {
            <!-- Not @defer: measured, its runtime costs the first bundle more than the QR library does. -->
            <app-qr-code [text]="p.link" [label]="i18n.t('Scan with your phone')" />
            <p class="muted">{{ i18n.t('Point your phone’s camera at the code. The phone does not sign in, so this computer stays signed in.') }}</p>
          }
          <button type="button" class="btn btn-outline-secondary btn-sm" (click)="stop()">{{ i18n.t('Stop') }}</button>
        } @else {
          @if (relay.ended()) {
            <p class="text-danger">{{ i18n.t('The phone is no longer paired. Pair it again.') }}</p>
          }
          @if (failed(); as f) { <p class="text-danger">{{ f }}</p> }
          <p class="muted">{{ i18n.t('Use your phone’s camera to scan barcodes and QR codes into this computer.') }}</p>
          <button type="button" class="btn btn-primary btn-sm" [disabled]="busy()" (click)="pair()">{{ i18n.t('Show the code') }}</button>
        }
      </div>
    }
  `,
})
export class PhoneScanButton {
  protected i18n = inject(I18n);
  protected relay = inject(ScanRelay);
  protected open = signal(false);
  protected busy = signal(false);
  protected failed = signal('');

  protected toggle(): void {
    const opening = !this.open();
    this.open.set(opening);
    if (opening && !this.relay.pairing()) this.pair();
  }

  protected async pair(): Promise<void> {
    this.busy.set(true);
    this.failed.set('');
    try {
      await this.relay.start();
    } catch (e) {
      this.failed.set(apiErrors(e).join(' '));
    } finally {
      this.busy.set(false);
    }
  }

  protected stop(): void {
    this.relay.stop();
    this.open.set(false);
  }

  /** Escape, or a click anywhere else, folds the panel; the pairing goes on. */
  @HostListener('document:keydown.escape')
  protected onEscape(): void {
    this.open.set(false);
  }

  @HostListener('document:click', ['$event'])
  protected onClick(e: MouseEvent): void {
    if (this.open() && !(e.target as Element).closest?.('.phone-scan-host')) this.open.set(false);
  }
}
