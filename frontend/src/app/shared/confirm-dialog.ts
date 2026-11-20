import { Component, ElementRef, HostListener, effect, inject, viewChild } from '@angular/core';
import { Dialog } from '../core/dialog';
import { I18n } from '../core/i18n';
import { Icon } from './icons';

/**
 * The app's confirmation dialog (see core/dialog.ts). Cancel has the focus
 * when it opens, so Enter alone never deletes; Esc or a click outside
 * cancels; Tab stays inside — over the boxes a question may carry as well as
 * its buttons. Focus returns where it was afterwards.
 */
@Component({
  selector: 'app-confirm-dialog',
  imports: [Icon],
  template: `
    @if (dialog.open(); as d) {
      <div class="dialog-backdrop" (click)="dialog.close(false)">
        <div #box class="dialog" role="alertdialog" aria-modal="true" aria-labelledby="dialog-title"
             [attr.aria-describedby]="d.message || d.details?.length ? 'dialog-body' : null"
             (click)="$event.stopPropagation()" (keydown.tab)="trap($event)" (keydown.shift.tab)="trap($event)">
          <div class="dialog-icon" [class.danger]="d.danger" aria-hidden="true"><app-icon [name]="d.icon ?? 'delete'" /></div>
          <div class="dialog-text">
            <h2 class="h5" id="dialog-title">{{ d.title }}</h2>
            <div id="dialog-body">
              @if (d.message) {
                <p class="dialog-message">{{ d.message }}</p>
              }
              @if (d.details?.length) {
                <div class="dialog-details">
                  <strong>{{ d.detailsTitle ?? i18n.t('This will also delete:') }}</strong>
                  <ul>
                    @for (line of d.details; track $index) {
                      <li>{{ line }}</li>
                    }
                  </ul>
                </div>
              }
              <!-- Boxes to tick with the answer: telling the owner it is off. -->
              @if (d.choices?.length) {
                <div class="dialog-choices">
                  @if (d.choicesTitle) {
                    <strong>{{ d.choicesTitle }}</strong>
                  }
                  @for (c of d.choices; track c.key) {
                    @if (c.heading) {
                      <strong class="dialog-choices-heading">{{ c.heading }}</strong>
                    }
                    <label class="form-check">
                      <input class="form-check-input" type="checkbox"
                             [checked]="dialog.picked().includes(c.key)" (change)="dialog.toggle(c.key)">
                      <span class="form-check-label">{{ c.label }}</span>
                    </label>
                  }
                </div>
              }
            </div>
          </div>
          <div class="dialog-actions">
            <button #cancel type="button" class="btn btn-outline-secondary" (click)="dialog.close(false)">{{ d.cancel ?? i18n.t('Cancel') }}</button>
            <button type="button" class="btn" [class.btn-danger]="d.danger" [class.btn-primary]="!d.danger"
                    (click)="dialog.close(true)">{{ d.confirm }}</button>
          </div>
        </div>
      </div>
    }
  `,
})
export class ConfirmDialog {
  protected dialog = inject(Dialog);
  protected i18n = inject(I18n);
  private box = viewChild<ElementRef<HTMLElement>>('box');
  private cancel = viewChild<ElementRef<HTMLButtonElement>>('cancel');
  private returnFocus: HTMLElement | null = null;

  constructor() {
    effect(() => {
      const open = !!this.dialog.open();
      const cancel = this.cancel();
      if (open && cancel) {
        this.returnFocus ??= document.activeElement as HTMLElement | null;
        // Nothing is scrolled to reach it [221]: the card is centred on the
        // screen and already whole, so the only thing a browser could do to
        // "reveal" the button is move something that was in the right place —
        // the page under the backdrop, or a tall card past its own question to
        // the buttons at its foot. Tab is left alone: a box below the fold is
        // reached by scrolling to it, which is what the trap below is for.
        cancel.nativeElement.focus({ preventScroll: true });
      } else if (!open && this.returnFocus) {
        this.returnFocus.focus?.();
        this.returnFocus = null;
      }
    });
  }

  @HostListener('document:keydown.escape')
  protected escape(): void {
    if (this.dialog.open()) this.dialog.close(false);
  }

  /** Keep Tab inside the dialog: its boxes, then its buttons. */
  protected trap(event: Event): void {
    const buttons = [...(this.box()?.nativeElement.querySelectorAll<HTMLElement>('input, button') ?? [])];
    if (!buttons.length) return;
    const back = (event as KeyboardEvent).shiftKey;
    const at = buttons.indexOf(document.activeElement as HTMLElement);
    event.preventDefault();
    buttons[(at + (back ? -1 : 1) + buttons.length) % buttons.length].focus();
  }
}
