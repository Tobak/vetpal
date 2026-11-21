import { Component, computed, inject, input } from '@angular/core';
import { RouterLink } from '@angular/router';
import { I18n } from '../core/i18n';
import { QrCode, cageLink } from './qr-code';

/**
 * A saved cage's card, below its form [449]: the code its printed card
 * carries, what scanning it does, and the sheet that prints it — this cage's
 * card alone, or every cage's at once.
 */
@Component({
  selector: 'app-cage-qr',
  imports: [RouterLink, QrCode],
  template: `
    <div class="card card-body mb-3">
      <h2 class="h5">{{ i18n.t('Cage card') }}</h2>
      <div class="qr-card">
        <app-qr-code class="qr-card-code" [text]="link()" [label]="name() || cageId()" />
        <div>
          <p class="muted">{{ i18n.t('Put the card on the cage. A phone signed in to VetPal that scans it opens the hospitalization sheet of the animal in the cage, or a new hospitalization when the cage is empty.') }}</p>
          <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-outline-secondary btn-sm" routerLink="/cage-cards" [queryParams]="{ id: cageId() }">{{ i18n.t('Print this card') }}</a>
            <a class="btn btn-outline-secondary btn-sm" routerLink="/cage-cards">{{ i18n.t('Every cage’s card') }}</a>
          </div>
        </div>
      </div>
    </div>
  `,
})
export class CageQr {
  protected i18n = inject(I18n);

  readonly cageId = input.required<string>();
  readonly name = input('');
  protected link = computed(() => cageLink(this.cageId()));
}
