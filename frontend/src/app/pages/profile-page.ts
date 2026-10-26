import { Component, computed, inject, signal } from '@angular/core';
import { apiErrors } from '../core/api';
import { Auth } from '../core/auth';
import { offerToSavePassword } from '../core/credentials';
import { I18n, LANGS, Lang } from '../core/i18n';
import { Icon } from '../shared/icons';

/** What a section of the page says after saving: done, or what went wrong. */
interface Outcome { ok?: string; errors?: string[] }

/**
 * /profile — the signed-in user's settings: name and email (a new email
 * needs the current password), password (other devices are signed out),
 * and the language, which the account keeps for every device.
 */
@Component({
  selector: 'app-profile-page',
  imports: [Icon],
  template: `
    <h1 class="h3">{{ i18n.t('Profile') }}</h1>
    <div class="profile">
      <!-- Name and email -->
      <form class="card card-body mb-3" (submit)="saveDetails($event, name.value, email.value, detailsPassword())">
        <h2 class="h5">{{ i18n.t('Your details') }}</h2>
        @if (details().ok) { <div class="alert alert-success">{{ i18n.t(details().ok!) }}</div> }
        @for (e of details().errors ?? []; track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
        <div class="mb-3">
          <label class="form-label" for="profile-name">{{ i18n.t('Your name or the clinic’s') }}</label>
          <input #name class="form-control" id="profile-name" autocomplete="name" maxlength="100" required [value]="auth.user()?.name ?? ''">
        </div>
        <div class="mb-3">
          <label class="form-label" for="profile-email">Email</label>
          <input #email class="form-control" id="profile-email" type="email" autocomplete="username" maxlength="255" required
                 [value]="auth.user()?.email ?? ''" (input)="typedEmail.set(email.value)">
        </div>
        <!-- Only when the email changes: whoever finds a signed-in computer can't take the account. -->
        @if (emailChanged()) {
          <div class="mb-3">
            <label class="form-label" for="profile-details-password">{{ i18n.t('Current password') }}</label>
            <input class="form-control" id="profile-details-password" type="password" autocomplete="current-password" required
                   [value]="detailsPassword()" (input)="detailsPassword.set($any($event.target).value)">
            <div class="form-text">{{ i18n.t('Needed to change the email you sign in with.') }}</div>
          </div>
        }
        <div><button class="btn btn-primary" type="submit" [disabled]="busy() === 'details'">{{ i18n.t('Save') }}</button></div>
      </form>

      <!-- Password -->
      <form #passwordForm class="card card-body mb-3" (submit)="savePassword($event, current, next, again, passwordForm)">
        <h2 class="h5">{{ i18n.t('Password') }}</h2>
        @if (password().ok) { <div class="alert alert-success">{{ i18n.t(password().ok!) }}</div> }
        @for (e of password().errors ?? []; track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
        <!-- A hidden username so password managers know which account the new password is for. -->
        <input type="email" class="visually-hidden" autocomplete="username" tabindex="-1" aria-hidden="true" [value]="auth.user()?.email ?? ''">
        <div class="mb-3">
          <label class="form-label" for="profile-current">{{ i18n.t('Current password') }}</label>
          <!-- All three boxes are born type="password" (a plain attribute, never a
               binding): browsers offer to fill in and to save only what was a password
               box from the start. The eye button switches them to text, and back. -->
          <input #current class="form-control" id="profile-current" type="password"
                 autocomplete="current-password" autocapitalize="off" spellcheck="false" required>
        </div>
        <div class="mb-3">
          <label class="form-label" for="profile-new">{{ i18n.t('New password') }}</label>
          <div class="input-group">
            <input #next class="form-control" id="profile-new" type="password"
                   autocomplete="new-password" autocapitalize="off" spellcheck="false" minlength="8" maxlength="255" required>
            <button type="button" class="btn btn-outline-secondary password-toggle" aria-controls="profile-new"
                    [attr.aria-pressed]="showPasswords()"
                    [attr.aria-label]="showPasswords() ? i18n.t('Hide password') : i18n.t('Show password')"
                    [title]="showPasswords() ? i18n.t('Hide password') : i18n.t('Show password')"
                    (mousedown)="$event.preventDefault()" (click)="showAsText(!showPasswords(), current, next, again)">
              <app-icon [name]="showPasswords() ? 'eye-off' : 'eye'" />
            </button>
          </div>
          <div class="form-text">{{ i18n.t('At least 8 characters') }}</div>
        </div>
        <div class="mb-3">
          <label class="form-label" for="profile-again">{{ i18n.t('Password again') }}</label>
          <input #again class="form-control" id="profile-again" type="password"
                 autocomplete="new-password" autocapitalize="off" spellcheck="false" minlength="8" maxlength="255" required>
        </div>
        <p class="form-text mt-0">{{ i18n.t('Changing it signs you out on every other device.') }}</p>
        <div><button class="btn btn-primary" type="submit" [disabled]="busy() === 'password'">{{ i18n.t('Change password') }}</button></div>
      </form>

      <!-- Language -->
      <div class="card card-body mb-3">
        <h2 class="h5">{{ i18n.t('Language') }}</h2>
        @for (e of language().errors ?? []; track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
        <label class="form-label" for="profile-language">{{ i18n.t('VetPal opens in this language on any device you sign in on.') }}</label>
        <select class="form-select profile-language" id="profile-language" (change)="saveLanguage($any($event.target).value)">
          @for (l of langs; track l.code) {
            <option [value]="l.code" [selected]="l.code === i18n.lang()">{{ l.name }}</option>
          }
        </select>
      </div>
    </div>
  `,
})
export class ProfilePage {
  protected i18n = inject(I18n);
  protected auth = inject(Auth);
  protected readonly langs = LANGS;

  protected details = signal<Outcome>({});
  protected password = signal<Outcome>({});
  protected language = signal<Outcome>({});
  protected busy = signal<'details' | 'password' | null>(null);
  protected showPasswords = signal(false);

  /** The email as typed; asking for the password only once it differs from the account's. */
  protected typedEmail = signal<string | null>(null);
  /** The current password, typed when the email changes. */
  protected detailsPassword = signal('');
  protected emailChanged = computed(() => {
    const typed = this.typedEmail();
    return typed !== null && typed.trim().toLowerCase() !== (this.auth.user()?.email ?? '');
  });

  protected async saveDetails(event: Event, name: string, email: string, currentPassword: string): Promise<void> {
    event.preventDefault();
    this.busy.set('details');
    try {
      this.details.set({ ok: await this.auth.updateDetails(name, email, currentPassword) });
      this.typedEmail.set(null);
      this.detailsPassword.set('');
    } catch (e) {
      this.details.set({ errors: apiErrors(e) });
    } finally {
      this.busy.set(null);
    }
  }

  /** The eye button, and the submit putting it back: the boxes' own type, so they start out masked. */
  protected showAsText(show: boolean, ...inputs: HTMLInputElement[]): void {
    this.showPasswords.set(show);
    for (const input of inputs) input.type = show ? 'text' : 'password';
  }

  protected async savePassword(event: Event, currentBox: HTMLInputElement, nextBox: HTMLInputElement, againBox: HTMLInputElement,
    form: HTMLFormElement): Promise<void> {
    event.preventDefault();
    this.showAsText(false, currentBox, nextBox, againBox); // never leave a password readable on screen
    // Read while the boxes still hold them: the form is emptied once it goes through.
    const [current, next, again] = [currentBox.value, nextBox.value, againBox.value];
    if (next !== again) {
      this.password.set({ errors: ['The two passwords are not the same.'] });
      return;
    }
    this.busy.set('password');
    try {
      this.password.set({ ok: await this.auth.changePassword(current, next, again) });
      form.reset();
      await offerToSavePassword(this.auth.user()?.email ?? '', next, this.auth.user()?.name); // update what the browser saved
    } catch (e) {
      this.password.set({ errors: apiErrors(e) });
    } finally {
      this.busy.set(null);
    }
  }

  protected async saveLanguage(code: Lang): Promise<void> {
    this.i18n.lang.set(code); // straight away; the account keeps it for other devices
    try {
      await this.auth.saveLocale(code);
      this.language.set({});
    } catch (e) {
      this.language.set({ errors: apiErrors(e) });
    }
  }
}
