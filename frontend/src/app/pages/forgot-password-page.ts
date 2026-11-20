import { Component, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { I18n } from '../core/i18n';

/**
 * /forgot-password — «send me a link», from the login page
 * (App\Services\PasswordResetService). Public: whoever is here cannot sign in.
 *
 * The answer is the server's one sentence, the same for an address that is
 * an account and one that is not, so nothing here tells the asker which
 * addresses sign in to VetPal. The form goes once it is answered: there is
 * nothing more to do on this page but read the mail.
 */
@Component({
  selector: 'app-forgot-password-page',
  imports: [RouterLink],
  template: `
    <div class="login-box login-screen card card-body">
      <h1 class="h4 mb-3"><img class="logo" src="favicon.svg?v=6" alt="" width="32" height="32">VetPal</h1>
      <h2 class="h6 mb-2">{{ i18n.t('Forgot your password?') }}</h2>
      @if (sent()) {
        <div class="alert alert-success mb-0">{{ i18n.t(sent()!) }}</div>
      } @else {
        <p class="muted small">{{ i18n.t('Give the email address you sign in with and we will send you a link to choose a new password.') }}</p>
        @if (error()) {
          <div class="alert alert-danger">{{ i18n.t(error()!) }}</div>
        }
        <form (submit)="send($event, email.value)">
          <div class="mb-3">
            <label class="form-label" for="forgot-email">Email</label>
            <input #email class="form-control" id="forgot-email" name="email" type="email"
                   autocomplete="username" maxlength="255" required autofocus>
          </div>
          <button class="btn btn-primary w-100" type="submit" [disabled]="busy()">
            {{ busy() ? i18n.t('Sending…') : i18n.t('Send me a link') }}
          </button>
        </form>
      }
      <p class="text-center small mt-3 mb-0"><a routerLink="/login">{{ i18n.t('Back to sign in') }}</a></p>
    </div>
  `,
})
export class ForgotPasswordPage {
  protected i18n = inject(I18n);
  private api = inject(Api);
  protected busy = signal(false);
  protected error = signal<string | null>(null);
  protected sent = signal<string | null>(null);

  protected async send(event: Event, email: string): Promise<void> {
    event.preventDefault();
    this.busy.set(true);
    this.error.set(null);
    try {
      // The cookie the server checks on anything that changes something.
      await this.api.csrfCookie();
      this.sent.set((await this.api.post<{ message: string }>('password-link', { email })).message);
    } catch (e) {
      this.error.set(apiErrors(e)[0]);
    } finally {
      this.busy.set(false);
    }
  }
}
