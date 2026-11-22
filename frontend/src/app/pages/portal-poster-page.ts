import { Component, computed, inject } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Auth } from '../core/auth';
import { I18n } from '../core/i18n';
import { QrCode, qrPngFile, qrSvgFile, saveBlob } from '../shared/qr-code';

/**
 * /portal-poster — a sheet for the waiting room, the counter or the back of a
 * receipt: what the owners' portal gives a client, and a QR code that opens it.
 *
 * The one QR code VetPal makes, and deliberately a **link to the portal and
 * nothing else**: no clinic in it, no owner, no token. The portal finds an
 * owner's animals by the email address the clinic keeps for them, so the same
 * code works for every client of every practice, and a photo of the poster
 * says nothing about anybody. What makes it this clinic's poster is the sheet
 * around the code — its name, address and phone, from the letterhead.
 *
 * A sheet like the other four (`.sheet`, light in the dark theme too, the
 * toolbar the only `no-print` part), and the code is downloadable on its own
 * — SVG for a printer or a designer, PNG for anything else — for a clinic
 * that would rather put it on its own leaflet or window sticker.
 */
@Component({
  selector: 'app-portal-poster-page',
  imports: [RouterLink, QrCode],
  template: `
    <div class="toolbar no-print">
      <h1 class="h3">{{ i18n.t('Poster for the owners’ portal') }}</h1>
      <div class="d-flex flex-wrap gap-2 align-items-center ms-auto">
        <button type="button" class="btn btn-primary btn-sm" (click)="print()">{{ i18n.t('Print') }}</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" (click)="svg()">{{ i18n.t('Download the code (SVG)') }}</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" (click)="png()">{{ i18n.t('Download the code (PNG)') }}</button>
        <a class="btn btn-outline-secondary btn-sm" routerLink="/profile">{{ i18n.t('Profile') }}</a>
      </div>
    </div>

    @if (url(); as link) {
      <article class="sheet poster">
        <p class="poster-practice">{{ auth.user()?.clinic }}</p>
        <h2 class="poster-title">{{ i18n.t('Your pet’s records, on your phone') }}</h2>
        <p class="poster-lead">{{ i18n.t('Point your phone’s camera at the code.') }}</p>
        <app-qr-code class="poster-code" [text]="link" [label]="i18n.t('Your pet’s page')" />
        <p class="poster-url">{{ shown() }}</p>
        <ul class="poster-list">
          <li>{{ i18n.t('Your appointments and reminders') }}</li>
          <li>{{ i18n.t('Vaccinations, visits and the treatment your pet is on') }}</li>
          <li>{{ i18n.t('Lab results and files the clinic shares with you') }}</li>
          <li>{{ i18n.t('Ask for an appointment, day or night') }}</li>
        </ul>
        <p class="poster-how">{{ i18n.t('Sign up with the email address you gave the clinic. It is free.') }}</p>
        @if (where(); as w) { <p class="poster-where">{{ w }}</p> }
      </article>
    }
  `,
})
export class PortalPosterPage {
  protected i18n = inject(I18n);
  protected auth = inject(Auth);

  protected url = computed(() => this.auth.user()?.portal_url ?? '');

  /** The address as a person would type it: no «https://», no trailing slash. */
  protected shown = computed(() => this.url().replace(/^https?:\/\//, '').replace(/\/$/, ''));

  /** Where the practice is and how it is reached, from its letterhead: «Οδός 1, 11111 Αθήνα · Τηλ. 210…». */
  protected where = computed(() => {
    const p = this.auth.user()?.practice;
    if (!p) return '';
    const place = [p.address, [p.postal_code, p.town].filter(Boolean).join(' ')].filter(Boolean).join(', ');

    return [place, p.phone ? `${this.i18n.t('Tel.')} ${p.phone}` : ''].filter(Boolean).join(' · ');
  });

  protected print(): void {
    window.print();
  }

  protected svg(): void {
    saveBlob(qrSvgFile(this.url()), 'vetpal-portal-qr.svg');
  }

  protected async png(): Promise<void> {
    saveBlob(await qrPngFile(this.url()), 'vetpal-portal-qr.png');
  }
}
