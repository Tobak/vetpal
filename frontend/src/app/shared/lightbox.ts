import { Component, ElementRef, HostListener, effect, inject, viewChild } from '@angular/core';
import { I18n } from '../core/i18n';
import { Lightbox as LightboxService } from '../core/lightbox';
import { Icon } from './icons';

/**
 * The picture viewer (see core/lightbox.ts): the image on a card over the
 * dimmed page, a download button on its top right corner, and close.
 * Esc or a click outside closes; focus returns where it was afterwards.
 */
@Component({
  selector: 'app-lightbox',
  imports: [Icon],
  template: `
    @if (lightbox.current(); as img) {
      <!-- Zooms in as it opens and out as it closes; Angular holds it in the
           page until the zoom out is over (styles.css, «lb-in»/«lb-out»). -->
      <div class="dialog-backdrop lightbox-backdrop" animate.enter="lb-in" animate.leave="lb-out" (click)="lightbox.close()">
        <figure class="lightbox" role="dialog" aria-modal="true" [attr.aria-label]="img.title" (click)="$event.stopPropagation()">
          <div class="lightbox-frame">
            <img [src]="img.src" [alt]="img.title">
            <div class="lightbox-tools">
              <a class="lightbox-btn" [href]="img.download" [attr.download]="img.filename"
                 [title]="i18n.t('Download') + (img.filename ? ' · ' + img.filename : '')" [attr.aria-label]="i18n.t('Download') + ' ' + img.title"><app-icon name="download" /></a>
              <button #close type="button" class="lightbox-btn" [title]="i18n.t('Close')" [attr.aria-label]="i18n.t('Close')"
                      (click)="lightbox.close()"><app-icon name="close" /></button>
            </div>
            @if (lightbox.images().length > 1) {
              <button type="button" class="lightbox-btn lightbox-prev" aria-label="‹" (click)="lightbox.step(-1)">‹</button>
              <button type="button" class="lightbox-btn lightbox-next" aria-label="›" (click)="lightbox.step(1)">›</button>
            }
          </div>
          <figcaption>
            <span>{{ img.title }}</span>
            @if (lightbox.images().length > 1) {
              <small class="muted">{{ lightbox.index() + 1 }} / {{ lightbox.images().length }}</small>
            }
          </figcaption>
        </figure>
      </div>
    }
  `,
})
export class Lightbox {
  protected lightbox = inject(LightboxService);
  protected i18n = inject(I18n);
  private closeButton = viewChild<ElementRef<HTMLButtonElement>>('close');
  private returnFocus: HTMLElement | null = null;

  constructor() {
    effect(() => {
      const open = !!this.lightbox.current();
      const close = this.closeButton();
      if (open && close) {
        this.returnFocus ??= document.activeElement as HTMLElement | null;
        // Centred over the page and nothing to scroll to [221], as the
        // confirmation dialog's own opening focus is.
        close.nativeElement.focus({ preventScroll: true });
      } else if (!open && this.returnFocus) {
        this.returnFocus.focus?.();
        this.returnFocus = null;
      }
    });
  }

  @HostListener('document:keydown', ['$event'])
  protected key(event: KeyboardEvent): void {
    if (!this.lightbox.current()) return;
    if (event.key === 'Escape') this.lightbox.close();
    else if (event.key === 'ArrowLeft') this.lightbox.step(-1);
    else if (event.key === 'ArrowRight') this.lightbox.step(1);
  }
}
