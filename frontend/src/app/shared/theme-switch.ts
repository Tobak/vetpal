import { Component, computed, inject } from '@angular/core';
import { I18n } from '../core/i18n';
import { THEMES, ThemeChoice } from '../core/theme';
import { Icon } from './icons';

/**
 * Light or dark, as one piece wherever it is offered — the clinic's navbar,
 * the owners' portal's own top and the portal's **two public pages** all draw
 * it, and three copies would drift (SKILLS §3).
 *
 * A **switch and not a menu** [195]: one click and the page is the other
 * colour, eased (core/theme.ts). It was a dropdown of three while there was a
 * third answer to give — «Match my device» — and once that went there was
 * nothing left for a menu to do but put a list in the way of a choice between
 * two things, both of which the one button can say by itself. The icon is the
 * theme being drawn now, a sun or a moon, and `aria-pressed` carries the same
 * to a reader who is not looking at it.
 */
@Component({
  selector: 'app-theme-switch',
  imports: [Icon],
  host: { class: 'theme-switch' },
  template: `
    <button type="button" class="lang-current theme-current" [attr.aria-pressed]="theme.theme() === 'dark'"
            [attr.aria-label]="label()" [title]="label()" (click)="theme.toggle()">
      <app-icon [name]="theme.theme() === 'dark' ? 'moon' : 'sun'" />
    </button>
  `,
})
export class ThemeSwitch {
  protected i18n = inject(I18n);
  protected theme = inject(ThemeChoice);

  /** «Theme: Dark» — what is drawn, which is also what the icon shows. */
  protected label = computed(() => {
    const current = THEMES.find(t => t.code === this.theme.theme()) ?? THEMES[0];
    return this.i18n.t('Theme') + ': ' + this.i18n.t(current.name);
  });
}
