import { Component, inject, signal } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { apiErrors } from '../core/api';
import { Auth } from '../core/auth';
import { offerToSavePassword } from '../core/credentials';
import { I18n } from '../core/i18n';
import { Icon } from '../shared/icons';

/**
 * /sign-up — a new account with a clinic of its own: empty but for the
 * standard species and breeds, and seen by no one else. Signed in straight
 * away, on to the dashboard.
 */
@Component({
  selector: 'app-sign-up-page',
  imports: [Icon, RouterLink],
  template: `
    <div class="login-box card card-body">
      <h1 class="h4 mb-1"><img class="logo" src="favicon.svg?v=3" alt="" width="32" height="32">VetPal</h1>
      <p class="muted mb-3">{{ i18n.t('Create an account: your own clinic, which only you can see.') }}</p>
      @if (errors().length) {
        <div class="alert alert-danger"><ul class="mb-0">
          @for (e of errors(); track $index) { <li>{{ i18n.t(e) }}</li> }
        </ul></div>
      }
      <form method="post" (submit)="submit($event, name.value, email.value, password, confirm)">
        <div class="mb-3">
          <label class="form-label" for="signup-name">{{ i18n.t('Your name or the clinic’s') }}</label>
          <input #name class="form-control" id="signup-name" autocomplete="name" maxlength="100" required autofocus>
        </div>
        <div class="mb-3">
          <label class="form-label" for="signup-email">Email</label>
          <input #email class="form-control" id="signup-email" name="email" type="email" autocomplete="username" maxlength="255" required>
        </div>
        <div class="mb-3">
          <label class="form-label" for="signup-password">{{ i18n.t('Password') }}</label>
          <!-- Both boxes are born type="password" (a plain attribute, never a binding):
               browsers offer to fill in and to save only what was a password box from
               the start. The eye button switches them to text, and back. -->
          <div class="input-group">
            <input #password class="form-control" id="signup-password" name="password" type="password"
                   autocomplete="new-password" autocapitalize="off" spellcheck="false" minlength="10" maxlength="72" required>
            <button type="button" class="btn btn-outline-secondary password-toggle" aria-controls="signup-password"
                    [attr.aria-pressed]="showPassword()"
                    [attr.aria-label]="showPassword() ? i18n.t('Hide password') : i18n.t('Show password')"
                    [title]="showPassword() ? i18n.t('Hide password') : i18n.t('Show password')"
                    (mousedown)="$event.preventDefault()" (click)="showAsText(!showPassword(), password, confirm)">
              <app-icon [name]="showPassword() ? 'eye-off' : 'eye'" />
            </button>
          </div>
          <div class="form-text">{{ i18n.t('At least 10 characters, with upper and lower case and a number') }}</div>
        </div>
        <div class="mb-3">
          <label class="form-label" for="signup-confirm">{{ i18n.t('Password again') }}</label>
          <input #confirm class="form-control" id="signup-confirm" type="password"
                 autocomplete="new-password" autocapitalize="off" spellcheck="false" minlength="10" maxlength="72" required>
        </div>
        <button class="btn btn-primary w-100" type="submit" [disabled]="busy()">{{ busy() ? i18n.t('Creating your account…') : i18n.t('Create account') }}</button>
      </form>
      <p class="text-center mt-3 mb-0">{{ i18n.t('Already have an account?') }} <a routerLink="/login">{{ i18n.t('Sign in') }}</a></p>
      <p class="text-center small mt-2 mb-0"><a routerLink="/contact">{{ i18n.t('Contact us') }}</a></p>
    </div>
  `,
})
export class SignUpPage {
  protected i18n = inject(I18n);
  private auth = inject(Auth);
  private router = inject(Router);
  protected busy = signal(false);
  protected errors = signal<string[]>([]);
  protected showPassword = signal(false);

  /** The eye button, and the submit putting it back: the boxes' own type, so they start out masked. */
  protected showAsText(show: boolean, ...inputs: HTMLInputElement[]): void {
    this.showPassword.set(show);
    for (const input of inputs) input.type = show ? 'text' : 'password';
  }

  protected async submit(event: Event, name: string, email: string, passwordBox: HTMLInputElement, confirmBox: HTMLInputElement): Promise<void> {
    event.preventDefault();
    this.showAsText(false, passwordBox, confirmBox); // never leave the password readable on screen
    const [password, confirm] = [passwordBox.value, confirmBox.value];
    if (password !== confirm) {
      this.errors.set(['The two passwords are not the same.']);
      return;
    }
    this.busy.set(true);
    this.errors.set([]);
    try {
      await this.auth.register(name, email, password, confirm);
      // As on the login page: told outright, this page stays (the bar asking whether to
      // save lives in it); left to its guesswork, the browser wants the page load.
      if (await offerToSavePassword(this.auth.user()?.email ?? email, password, this.auth.user()?.name)) {
        this.router.navigateByUrl('/');
      } else {
        location.assign(document.baseURI);
      }
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.busy.set(false);
    }
  }
}
