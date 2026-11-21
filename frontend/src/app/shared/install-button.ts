import { Component, inject, signal } from '@angular/core';
import { Dialog } from '../core/dialog';
import { I18n } from '../core/i18n';
import { Install } from '../core/install';

/**
 * «Install the app» [207], the portal's alone. Drawn by the portal's top once
 * an owner is signed in, and by the two pages they read **before** that — the
 * login and the page a link opens to choose a password — because those are
 * where an owner arriving from their clinic's message first lands, and an
 * owner who installs before signing in signs in once, in the app, rather than
 * in a browser tab and then again from the home screen.
 *
 * Not drawn in the installed app, where it would offer a thing already done,
 * and not drawn where it could do nothing — core/install.ts decides both.
 */
@Component({
  selector: 'app-install-button',
  template: `
    @if (install.offered()) {
      <button type="button" class="btn btn-primary btn-sm" [disabled]="installing()" (click)="addToHomeScreen()">
        {{ i18n.t('Install the app') }}
      </button>
    }
  `,
})
export class InstallButton {
  protected i18n = inject(I18n);
  protected install = inject(Install);
  private dialog = inject(Dialog);

  protected installing = signal(false);

  /**
   * Where the browser has an offer of its own we spend it; where it has none —
   * every browser on an iPhone, and Chrome once its own offer has been
   * answered — the only thing left is to say **how**. That is worth saying
   * either way: neither the share menu nor the ⋮ menu is somewhere anybody
   * looks for this, which is the whole reason the button exists. So pressing
   * it always does something [208].
   *
   * The dialog is the app's own, never the browser's (SKILLS §4).
   */
  protected async addToHomeScreen(): Promise<void> {
    this.installing.set(true);
    try {
      // 'installed': the browser did it, and `appinstalled` takes the button
      // away. 'dismissed': it asked and they said no — they have just answered,
      // so asking again in our own words would be asking twice.
      if (await this.install.install() !== 'unavailable') {
        return;
      }
      await this.dialog.confirm({
        title: this.i18n.t('Install the app'),
        message: this.install.iosLike()
          ? this.i18n.t('Open the share menu at the bottom of the screen, choose «Add to Home Screen», and open VetPal from there. Notifications only work once it has been added.')
          : this.i18n.t('Open your browser\'s menu and choose «Install app», then open VetPal from the home screen. Notifications only work once it has been added.'),
        confirm: this.i18n.t('Close'),
      });
    } finally {
      this.installing.set(false);
    }
  }
}
