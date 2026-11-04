import { Component, HostListener, computed, inject, output, signal } from '@angular/core';
import { I18n, LANGS, Lang } from '../core/i18n';
import { Flag } from './icons';

/**
 * The language, as one piece wherever it is offered (SKILLS §3): the clinic's
 * navbar, the owners' portal's own top, and the portal's **two public pages**
 * — signing in, and choosing a password out of the message we sent. Those two
 * are drawn bare, so there is no top to carry it, and they are exactly where
 * an owner reads VetPal for the first time: the message they followed is in
 * their clinic's language, which need not be theirs, and a page they cannot
 * read is no place to be asked for a password.
 *
 * It sets the language itself, that being the whole of what it is for, and
 * says which with `chosen` for whoever has somewhere to keep it (a clinic's
 * account, an owner's). A reader with no account keeps it in this browser,
 * which core/i18n.ts does for everybody anyway. `opened` is for a navbar with
 * menus of its own to close.
 */
@Component({
  selector: 'app-lang-switch',
  imports: [Flag],
  // The caller adds its own classes (the navbar's placement) to these.
  host: { class: 'lang-switch dropdown' },
  template: `
    <button type="button" class="lang-current" aria-haspopup="true" [attr.aria-expanded]="open()"
            [attr.aria-label]="i18n.t('Language') + ': ' + current().name" [title]="i18n.t('Language')"
            (click)="toggle($event)">
      <app-flag [lang]="current().code" /><span>{{ current().code.toUpperCase() }}</span><span class="caret" aria-hidden="true">▾</span>
    </button>
    @if (open()) {
      <ul class="dropdown-menu dropdown-menu-end show" [attr.aria-label]="i18n.t('Language')">
        @for (l of langs; track l.code) {
          <li>
            <a href="#" class="dropdown-item" [class.active]="i18n.lang() === l.code" [attr.hreflang]="l.code" [attr.lang]="l.code"
               [attr.aria-current]="i18n.lang() === l.code ? 'true' : null" (click)="$event.preventDefault(); choose(l.code)">
              <app-flag [lang]="l.code" /><span>{{ l.name }}</span>
            </a>
          </li>
        }
      </ul>
    }
  `,
})
export class LangSwitch {
  protected i18n = inject(I18n);
  protected readonly langs = LANGS;
  /** The language just picked, for whoever keeps it somewhere besides this browser. */
  readonly chosen = output<Lang>();
  /** The list was opened, so a menu bar can close its own dropdowns. */
  readonly opened = output<void>();

  protected open = signal(false);
  protected current = computed(() => LANGS.find(l => l.code === this.i18n.lang()) ?? LANGS[0]);

  protected toggle(event: Event): void {
    event.stopPropagation(); // or the document click below closes it the moment it opens
    const open = !this.open();
    this.open.set(open);
    if (open) {
      this.opened.emit();
    }
  }

  protected choose(code: Lang): void {
    this.i18n.lang.set(code);
    this.open.set(false);
    this.chosen.emit(code);
  }

  /** It closes on a click anywhere else, or Escape, as every menu here does. */
  @HostListener('document:click')
  @HostListener('document:keydown.escape')
  protected close(): void {
    this.open.set(false);
  }
}
