import { Component, inject, signal } from '@angular/core';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { apiErrors } from '../core/api';
import { Auth } from '../core/auth';
import { offerToSavePassword } from '../core/credentials';
import { safeReturn } from '../core/flash';
import { I18n } from '../core/i18n';
import { Icon } from '../shared/icons';

/** /login — then back to the page that asked for it (?return=…). */
@Component({
  selector: 'app-login-page',
  imports: [Icon, RouterLink],
  template: `
    <div class="login-box card card-body">
      <h1 class="h4 mb-3"><img class="logo" src="favicon.svg?v=2" alt="" width="32" height="32">VetPal</h1>
      @if (expired) {
        <div class="alert alert-warning">{{ i18n.t('Your session has ended. Please sign in again.') }}</div>
      }
      @if (error()) {
        <div class="alert alert-danger">{{ i18n.t(error()!) }}</div>
      }
      <!-- method/name attributes: what browsers without the Credential Management API go by to offer saving. -->
      <form method="post" (submit)="submit($event, email.value, password.value, remember.checked)">
        <div class="mb-3">
          <label class="form-label" for="login-email">Email</label>
          <input #email class="form-control" id="login-email" name="email" type="email" autocomplete="username" required autofocus>
        </div>
        <div class="mb-3">
          <label class="form-label" for="login-password">{{ i18n.t('Password') }}</label>
          <!-- The eye button shows the password as text while pressed on; mousedown is
               prevented so the cursor stays in the password box. -->
          <div class="input-group">
            <input #password class="form-control" id="login-password" name="password" [type]="showPassword() ? 'text' : 'password'"
                   autocomplete="current-password" autocapitalize="off" spellcheck="false" required>
            <button type="button" class="btn btn-outline-secondary password-toggle" aria-controls="login-password"
                    [attr.aria-pressed]="showPassword()"
                    [attr.aria-label]="showPassword() ? i18n.t('Hide password') : i18n.t('Show password')"
                    [title]="showPassword() ? i18n.t('Hide password') : i18n.t('Show password')"
                    (mousedown)="$event.preventDefault()" (click)="showPassword.set(!showPassword())">
              <app-icon [name]="showPassword() ? 'eye-off' : 'eye'" />
            </button>
          </div>
        </div>
        <div class="form-check mb-3">
          <input #remember class="form-check-input" id="login-remember" type="checkbox">
          <label class="form-check-label" for="login-remember">{{ i18n.t('Remember me') }}</label>
        </div>
        <button class="btn btn-primary w-100" type="submit" [disabled]="busy()">{{ busy() ? i18n.t('Signing in…') : i18n.t('Sign in') }}</button>
      </form>
      <p class="text-center mt-3 mb-0">{{ i18n.t('New to VetPal?') }} <a routerLink="/sign-up">{{ i18n.t('Create an account') }}</a></p>
      <p class="text-center small mt-2 mb-0"><a routerLink="/contact">{{ i18n.t('Contact us') }}</a></p>
    </div>
  `,
})
export class LoginPage {
  protected i18n = inject(I18n);
  private auth = inject(Auth);
  private router = inject(Router);
  private route = inject(ActivatedRoute);
  protected busy = signal(false);
  protected error = signal<string | null>(null);
  protected expired = this.route.snapshot.queryParamMap.has('expired');
  protected showPassword = signal(false);

  protected async submit(event: Event, email: string, password: string, remember: boolean): Promise<void> {
    event.preventDefault();
    this.showPassword.set(false); // never leave the password readable on screen
    this.busy.set(true);
    this.error.set(null);
    try {
      await this.auth.login(email, password, remember);
      await offerToSavePassword(email, password, this.auth.user()?.name); // the browser asks whether to save it
      this.router.navigateByUrl(safeReturn(this.route.snapshot.queryParamMap.get('return'), '/'));
    } catch (e) {
      this.error.set(apiErrors(e)[0]);
    } finally {
      this.busy.set(false);
    }
  }
}
