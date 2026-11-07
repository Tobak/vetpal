import { Component, inject } from '@angular/core';
import { RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';
import { Flash } from '../core/flash';
import { I18n, Lang } from '../core/i18n';
import { PortalAuth, goToPortalLogin } from '../core/portal-auth';
import { LangSwitch } from '../shared/lang-switch';
import { ThemeSwitch } from '../shared/theme-switch';
import { Icon } from '../shared/icons';

/**
 * The owners' portal's own top, and the only `router-outlet` its pages hang
 * off.
 *
 * It is a top of its own rather than the app's: the clinic's navbar is a menu
 * of work — the calendar, the lists, the books — and every one of its entries
 * would be a door painted on a wall for a reader who is a client and not a
 * clinic. So the portal's routes are drawn bare (`data.bare`, read by app.ts)
 * and this stands in: who is signed in, the two pages there are, the language,
 * and the way out.
 *
 * The flash bar is the app's own (core/flash.ts), drawn here because the app's
 * — which lives inside the top this page does without — is left off with it.
 */
@Component({
  selector: 'app-portal-shell',
  imports: [Icon, LangSwitch, ThemeSwitch, RouterLink, RouterLinkActive, RouterOutlet],
  template: `
    <div class="portal-top">
      <div class="portal-bar">
        <a class="portal-brand" routerLink="/portal">
          <img class="logo" src="favicon.svg?v=2" alt="" width="28" height="28">VetPal
        </a>
        <nav class="portal-nav" [attr.aria-label]="i18n.t('Menu')">
          <a routerLink="/portal" routerLinkActive="active" [routerLinkActiveOptions]="{ exact: true }">{{ i18n.t('My animals') }}</a>
          <a routerLink="/portal/settings" routerLinkActive="active">{{ i18n.t('My details') }}</a>
        </nav>
        <!-- The language, the one piece the clinic's navbar and the portal's own
             public pages draw as well (shared/lang-switch.ts). -->
        <app-theme-switch />
        <app-lang-switch (chosen)="keepLang($event)" />
        <span class="portal-who">
          <app-icon name="user" />
          <span>{{ auth.user()?.name }}</span>
        </span>
        <button type="button" class="btn btn-outline-secondary btn-sm" (click)="signOut()">{{ i18n.t('Sign out') }}</button>
      </div>
      @if (flash.message(); as f) {
        <div class="flash flash-{{ f.kind }}" [class.flash-leaving]="flash.leaving()" role="status" aria-live="polite">
          <span>{{ i18n.t(f.text) }}</span>
          <button type="button" class="btn-close" [attr.aria-label]="i18n.t('Close')" (click)="flash.close()"></button>
        </div>
      }
    </div>
    <router-outlet />
  `,
})
export class PortalShell {
  protected i18n = inject(I18n);
  protected auth = inject(PortalAuth);
  protected flash = inject(Flash);

  /** The switcher has already changed what is read; the account keeps it too (best effort). */
  protected keepLang(code: Lang): void {
    this.auth.saveLocale(code).catch(() => undefined);
  }

  /**
   * Out, and back to the portal's own login page — never the clinic's, and
   * with a page load rather than a route change, which is what lets a password
   * manager see the next login happen (core/portal-auth.ts).
   */
  protected async signOut(): Promise<void> {
    await this.auth.logout();
    this.flash.close();
    goToPortalLogin();
  }
}
