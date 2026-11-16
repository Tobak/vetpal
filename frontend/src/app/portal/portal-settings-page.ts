import { Component, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { apiErrors } from '../core/api';
import { Dialog } from '../core/dialog';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { PortalAuth, goToPortalLogin } from '../core/portal-auth';
import { Push } from '../core/push';
import { Icon } from '../shared/icons';

/**
 * /portal/settings — the little an owner's account holds: their name, the
 * language they read in, their password, whether this device is told when
 * their clinic does something, and the way to close it.
 *
 * The notifications card is the one place in the app that asks the browser
 * for permission to show one, and it asks only on the switch being clicked
 * (core/push.ts says why). Every case it cannot do is a sentence rather than
 * a switch that does nothing: a browser that is blocking them, an iPhone
 * where the portal has not been added to the home screen, a browser that
 * cannot do it at all — and where the server has no key pair there is no
 * card.
 *
 * Their **address** is not among them, and can't be: it is what a clinic has
 * on their record, and it is the whole of the link between this account and
 * the records it reads. Only the clinic can change it, and when the last one
 * does the account goes with it — which the page says, because it is better
 * read here than discovered.
 */
@Component({
  selector: 'app-portal-settings-page',
  imports: [Icon, RouterLink],
  template: `
    <h1 class="h3 mb-3">{{ i18n.t('My details') }}</h1>

    @if (errors().length) {
      <div class="alert alert-danger"><ul class="mb-0">
        @for (e of errors(); track $index) { <li>{{ i18n.t(e) }}</li> }
      </ul></div>
    }

    <div class="card card-body mb-3">
      <h2 class="h5">{{ i18n.t('Your name') }}</h2>
      <form class="row g-2 align-items-end" (submit)="saveName($event, name.value)">
        <div class="col-sm">
          <label class="form-label" for="portal-name">{{ i18n.t('Your name') }}</label>
          <input #name class="form-control" id="portal-name" maxlength="100" required
                 [value]="auth.user()?.name ?? ''">
        </div>
        <div class="col-sm-auto">
          <button class="btn btn-primary" type="submit" [disabled]="busy()">{{ i18n.t('Save') }}</button>
        </div>
      </form>
      <hr>
      <h2 class="h5">Email</h2>
      <p class="mb-1"><strong>{{ auth.user()?.email }}</strong></p>
      <p class="muted small mb-0">
        {{ i18n.t('This is the address your clinic has for you, and what you sign in with. Only the clinic can change it — ask them, and sign in with the new one afterwards.') }}
      </p>
    </div>

    <div class="card card-body mb-3">
      <h2 class="h5">{{ i18n.t('Password') }}</h2>
      <form (submit)="savePassword($event, current, password, confirm)">
        <div class="mb-3">
          <label class="form-label" for="portal-current">{{ i18n.t('Your current password') }}</label>
          <div class="input-group">
            <input #current class="form-control" id="portal-current" type="password"
                   autocomplete="current-password" autocapitalize="off" spellcheck="false" required>
            <button type="button" class="btn btn-outline-secondary password-toggle" aria-controls="portal-current"
                    [attr.aria-pressed]="showPassword()"
                    [attr.aria-label]="showPassword() ? i18n.t('Hide password') : i18n.t('Show password')"
                    [title]="showPassword() ? i18n.t('Hide password') : i18n.t('Show password')"
                    (mousedown)="$event.preventDefault()" (click)="showAsText(!showPassword(), current, password, confirm)">
              <app-icon [name]="showPassword() ? 'eye-off' : 'eye'" />
            </button>
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label" for="portal-new">{{ i18n.t('New password') }}</label>
          <input #password class="form-control" id="portal-new" type="password"
                 autocomplete="new-password" autocapitalize="off" spellcheck="false" minlength="10" maxlength="72" required>
          <div class="form-text">{{ i18n.t('At least 10 characters, with upper and lower case and a number') }}</div>
        </div>
        <div class="mb-3">
          <label class="form-label" for="portal-again">{{ i18n.t('Password again') }}</label>
          <input #confirm class="form-control" id="portal-again" type="password"
                 autocomplete="new-password" autocapitalize="off" spellcheck="false" minlength="10" maxlength="72" required>
        </div>
        <button class="btn btn-primary" type="submit" [disabled]="busy()">{{ i18n.t('Change password') }}</button>
      </form>
    </div>

    <!-- Being told on this device. The whole card is left off where the server
         has no key pair ('unavailable'), rather than drawn as a dead switch. -->
    @if (push.state() && push.state() !== 'unavailable') {
      <div class="card card-body mb-3">
        <h2 class="h5">{{ i18n.t('Notifications on this device') }}</h2>
        <p class="muted small mb-2">
          {{ i18n.t('Your clinic can let you know here when an appointment is booked, moved or called off, when a reminder is set, when a document is shared with you and when a prescription is written. Nothing more than that is ever sent, and nothing medical.') }}
        </p>
        @if (push.state() === 'on' || push.state() === 'off') {
          <!-- The switch is put back from the signal after every click (toggle
               below), because a native checkbox toggles itself whatever becomes
               of the handler: a click the browser refuses would otherwise leave
               it showing «on» for a device that is being told nothing. -->
          <div class="form-check form-switch">
            <input #sw class="form-check-input" type="checkbox" role="switch" id="portal-push"
                   [checked]="push.state() === 'on'" [disabled]="busy()" (change)="toggle(sw)">
            <label class="form-check-label" for="portal-push">{{ i18n.t('Tell me on this device') }}</label>
          </div>
          @if (push.state() === 'on' && push.devices() > 1) {
            <p class="muted small mb-0 mt-2">{{ i18n.t('You are being told on %d devices in all.', push.devices()) }}</p>
          }
          @if (push.state() === 'off' && push.devices() > 0) {
            <p class="muted small mb-0 mt-2">{{ i18n.t('You are being told on %d other devices.', push.devices()) }}</p>
          }
        } @else if (push.state() === 'denied') {
          <p class="muted small mb-0">
            {{ i18n.t('This browser is blocking notifications from this site. Allow them in its own settings — the padlock beside the address — and then come back here.') }}
          </p>
        } @else if (push.state() === 'install') {
          <p class="muted small mb-0">
            {{ i18n.t('On an iPhone or iPad, notifications only work once this page has been added to the home screen: open the share menu and choose «Add to Home Screen», then open VetPal from there and come back to this page.') }}
          </p>
        } @else {
          <p class="muted small mb-0">{{ i18n.t('This browser cannot show notifications.') }}</p>
        }
      </div>
    }

    <div class="card card-body">
      <h2 class="h5">{{ i18n.t('Close my portal account') }}</h2>
      <p class="muted small">
        {{ i18n.t('This only closes your way in. The records of your animals stay with your clinic, and you can set a password again whenever you like.') }}
      </p>
      <button type="button" class="btn btn-outline-danger align-self-start" [disabled]="busy()" (click)="close()">
        {{ i18n.t('Close my portal account') }}
      </button>
    </div>

    <p class="mt-3"><a routerLink="/portal">{{ i18n.t('My animals') }}</a></p>
  `,
})
export class PortalSettingsPage {
  protected i18n = inject(I18n);
  protected auth = inject(PortalAuth);
  private flash = inject(Flash);
  private dialog = inject(Dialog);

  protected push = inject(Push);

  protected busy = signal(false);
  protected errors = signal<string[]>([]);
  protected showPassword = signal(false);

  /**
   * The browser's permission prompt is asked for **here and nowhere else**:
   * from the reader's own click on the switch, never from a page loading —
   * see core/push.ts. A prompt nobody asked for is the one every reader has
   * learned to dismiss, and a dismissal in Chrome is close to permanent.
   */
  protected async toggle(box: HTMLInputElement): Promise<void> {
    const wanted = box.checked;
    await this.doing(async () => {
      if (!wanted) {
        await this.push.disable();
        this.flash.next(this.i18n.t('You will not be told on this device any more.'));

        return;
      }
      const state = await this.push.enable();
      if (state === 'on') {
        this.flash.next(this.i18n.t('You will be told on this device.'));
      } else if (state === 'denied') {
        this.errors.set(['This browser is blocking notifications from this site. Allow them in its own settings — the padlock beside the address — and then come back here.']);
      } else if (this.push.problem()) {
        // The browser's own failure, said as that: `apiErrors` would report «a
        // database error» for a service worker that would not start.
        this.errors.set([this.push.problem()]);
      }
    });
    // Whatever came of it, the switch shows what is true. The binding alone
    // cannot: Angular writes a property it believes is already there, and the
    // box has toggled itself in the meantime.
    box.checked = this.push.state() === 'on';
  }

  protected showAsText(show: boolean, ...inputs: HTMLInputElement[]): void {
    this.showPassword.set(show);
    for (const input of inputs) input.type = show ? 'text' : 'password';
  }

  protected async saveName(event: Event, name: string): Promise<void> {
    event.preventDefault();
    await this.doing(async () => this.flash.next(await this.auth.updateName(name)));
  }

  protected async savePassword(event: Event, current: HTMLInputElement, password: HTMLInputElement, confirm: HTMLInputElement): Promise<void> {
    event.preventDefault();
    this.showAsText(false, current, password, confirm); // never leave a password readable on screen
    if (password.value !== confirm.value) {
      this.errors.set(['The two passwords are not the same.']);
      return;
    }
    await this.doing(async () => {
      const message = await this.auth.changePassword(current.value, password.value, confirm.value);
      current.value = password.value = confirm.value = '';
      this.flash.next(message);
    });
  }

  /** Closing it needs the app's own dialog, never a browser pop-up (SKILLS §4). */
  protected async close(): Promise<void> {
    const ok = await this.dialog.confirm({
      title: this.i18n.t('Close my portal account?'),
      message: this.i18n.t('You will be signed out. The records of your animals stay with your clinic, and you can set a password again whenever you like.'),
      confirm: this.i18n.t('Close my portal account'),
      danger: true,
    });
    if (!ok) {
      return;
    }
    await this.doing(async () => {
      await this.auth.closeAccount();
      goToPortalLogin();
    });
  }

  private async doing(work: () => Promise<void>): Promise<void> {
    this.busy.set(true);
    this.errors.set([]);
    try {
      await work();
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.busy.set(false);
    }
  }
}
