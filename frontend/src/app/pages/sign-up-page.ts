import { Component, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { apiErrors } from '../core/api';
import { Auth } from '../core/auth';
import { I18n } from '../core/i18n';

/**
 * /sign-up — a new account with a clinic of its own: empty but for the
 * standard species and breeds, and seen by no one else. Only while an
 * administrator has sign-up open (registrationGuard).
 *
 * It asks for no password: the address is sent a link to choose one
 * (/reset-password/:token?welcome=1), so an account is only ever opened by
 * whoever reads mail there, and nobody is signed in here. The answer is the
 * same sentence for any address — one that is already an account gets an
 * ordinary «new password» link instead — so the page tells nobody who uses
 * VetPal.
 *
 * A login screen in look [394]: the login-screen class, like the login page,
 * the forgotten password and the invitation.
 */
@Component({
  selector: 'app-sign-up-page',
  imports: [RouterLink],
  template: `
    <div class="login-box login-screen card card-body">
      <h1 class="h4 mb-1"><img class="logo" src="favicon.svg?v=6" alt="" width="32" height="32">VetPal</h1>
      @if (sent(); as message) {
        <div class="alert alert-success mt-3 mb-0" role="status">{{ message }}</div>
      } @else {
        <p class="muted mb-3">{{ i18n.t('Create an account: your own clinic, which only you can see.') }}</p>
        @if (errors().length) {
          <div class="alert alert-danger"><ul class="mb-0">
            @for (e of errors(); track $index) { <li>{{ i18n.t(e) }}</li> }
          </ul></div>
        }
        <form method="post" (submit)="submit($event, clinicName.value, name.value, nickname.value, email.value)">
          <!-- The practice's name and the person's apart [330], and what the
               dashboard greets them by: all three asked, none left to fall back. -->
          <div class="mb-3">
            <label class="form-label" for="signup-clinic">{{ i18n.t('Clinic name') }}</label>
            <input #clinicName class="form-control" id="signup-clinic" autocomplete="organization" maxlength="100" required autofocus>
          </div>
          <div class="mb-3">
            <label class="form-label" for="signup-name">{{ i18n.t('Your name') }}</label>
            <input #name class="form-control" id="signup-name" autocomplete="name" maxlength="100" required>
          </div>
          <div class="mb-3">
            <label class="form-label" for="signup-nickname">{{ i18n.t('What should we call you?') }}</label>
            <input #nickname class="form-control" id="signup-nickname" autocomplete="nickname" maxlength="50" required>
            <div class="form-text">{{ i18n.t('Your first name, for the greeting on your dashboard.') }}</div>
          </div>
          <div class="mb-3">
            <label class="form-label" for="signup-email">Email</label>
            <input #email class="form-control" id="signup-email" name="email" type="email" autocomplete="email" maxlength="255" required>
            <div class="form-text">{{ i18n.t('We will email you a link to choose your password.') }}</div>
          </div>
          <button class="btn btn-primary w-100" type="submit" [disabled]="busy()">{{ busy() ? i18n.t('Creating your account…') : i18n.t('Create account') }}</button>
        </form>
      }
      <p class="text-center mt-3 mb-0">{{ i18n.t('Already have an account?') }} <a routerLink="/login">{{ i18n.t('Sign in') }}</a></p>
      <p class="text-center small mt-2 mb-0"><a routerLink="/contact">{{ i18n.t('Contact us') }}</a></p>
    </div>
  `,
})
export class SignUpPage {
  protected i18n = inject(I18n);
  private auth = inject(Auth);
  protected busy = signal(false);
  protected errors = signal<string[]>([]);
  /** The server's sentence once the form went: already in the page's language. */
  protected sent = signal<string | null>(null);

  protected async submit(event: Event, clinicName: string, name: string, nickname: string, email: string): Promise<void> {
    event.preventDefault();
    this.busy.set(true);
    this.errors.set([]);
    try {
      this.sent.set(await this.auth.register({ name, clinic_name: clinicName, nickname, email }));
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.busy.set(false);
    }
  }
}
