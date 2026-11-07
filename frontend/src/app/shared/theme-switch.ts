import { Component, HostListener, computed, inject, output, signal } from '@angular/core';
import { I18n } from '../core/i18n';
import { THEMES, Theme, ThemeChoice } from '../core/theme';
import { Icon } from './icons';

/**
 * Light or dark, as one piece wherever it is offered — the twin of
 * shared/lang-switch.ts beside it, and in `shared/` for the same reason
 * (SKILLS §3): the clinic's navbar, the owners' portal's own top and the
 * portal's **two public pages** all draw it, and three copies of a dropdown
 * would drift. Its manners are that one's too: a click anywhere else or
 * Escape closes it, and `opened` lets a navbar close its own menus.
 *
 * The button shows what is actually drawn (a sun or a moon), not what was
 * chosen — on 'auto' the answer is the machine's and «auto» names no colour,
 * so a reader glancing at the bar would learn nothing. The list says which of
 * the three is ticked.
 */
@Component({
  selector: 'app-theme-switch',
  imports: [Icon],
  host: { class: 'lang-switch dropdown' },
  template: `
    <button type="button" class="lang-current theme-current" aria-haspopup="true" [attr.aria-expanded]="open()"
            [attr.aria-label]="i18n.t('Theme') + ': ' + i18n.t(current().name)" [title]="i18n.t('Theme')"
            (click)="toggle($event)">
      <app-icon [name]="theme.resolved() === 'dark' ? 'moon' : 'sun'" />
    </button>
    @if (open()) {
      <ul class="dropdown-menu dropdown-menu-end show" [attr.aria-label]="i18n.t('Theme')">
        @for (t of themes; track t.code) {
          <li>
            <a href="#" class="dropdown-item" [class.active]="theme.theme() === t.code"
               [attr.aria-current]="theme.theme() === t.code ? 'true' : null"
               (click)="$event.preventDefault(); choose(t.code)">
              <app-icon [name]="icon(t.code)" /><span>{{ i18n.t(t.name) }}</span>
            </a>
          </li>
        }
      </ul>
    }
  `,
})
export class ThemeSwitch {
  protected i18n = inject(I18n);
  protected theme = inject(ThemeChoice);
  protected readonly themes = THEMES;
  /** The list was opened, so a menu bar can close its own dropdowns. */
  readonly opened = output<void>();

  protected open = signal(false);
  protected current = computed(() => THEMES.find(t => t.code === this.theme.theme()) ?? THEMES[0]);

  protected icon(code: Theme): 'sun' | 'moon' | 'auto-theme' {
    return code === 'dark' ? 'moon' : code === 'light' ? 'sun' : 'auto-theme';
  }

  protected toggle(event: Event): void {
    event.stopPropagation(); // or the document click below closes it the moment it opens
    const open = !this.open();
    this.open.set(open);
    if (open) {
      this.opened.emit();
    }
  }

  protected choose(code: Theme): void {
    this.theme.set(code);
    this.open.set(false);
  }

  @HostListener('document:click')
  @HostListener('document:keydown.escape')
  protected close(): void {
    this.open.set(false);
  }
}
