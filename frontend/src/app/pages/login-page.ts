import { Component, inject, signal } from '@angular/core';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { Api, BACKEND, apiErrors } from '../core/api';
import { leaving } from '../core/arrive';
import { Auth } from '../core/auth';
import { safeReturn } from '../core/flash';
import { I18n } from '../core/i18n';
import { Maintenance } from '../core/maintenance';
import { Icon } from '../shared/icons';

/** What the server sends back as ?failed=… when the form post signed nobody in. */
const FAILED: Record<string, string> = {
  1: 'These credentials do not match our records.',
  inactive: 'This account is deactivated. Contact us to activate it.',
  stale: 'Your session has ended. Please sign in again.',
};

/**
 * /login — then back to the page that asked for it (?return=…).
 *
 * The form is posted by the browser, not by JavaScript: it goes to the
 * backend's own /login (LoginController), which signs the user in and
 * redirects to the app. That is the only way password managers reliably
 * notice a login — Chrome ignores both the Credential Management API and a
 * form that a route change takes out of the page. It needs the session's CSRF
 * token in a hidden field, fetched as the page opens; if that cannot be had,
 * the form signs in over the API instead, so a login is always possible.
 */
@Component({
  selector: 'app-login-page',
  imports: [Icon, RouterLink],
  template: `
    <div class="login-box login-screen card card-body">
      <h1 class="h4 mb-3"><img class="logo" src="favicon.svg?v=6" alt="" width="32" height="32">VetPal</h1>
      @if (maintenance.on()) {
        <div class="alert alert-warning">{{ i18n.t('VetPal is being maintained right now. Only administrators can sign in.') }}</div>
      }
      <!-- Why they are back here, where the server said why [285]: an account
           signed in somewhere else while the site allows one login each. Every
           other ending is «your session has ended», which is all there is to
           say about a session that simply ran out. -->
      @if (expired()) {
        <div class="alert alert-warning">
          {{ expired() === 'elsewhere'
            ? i18n.t('Your account was signed in on another device, so this session was ended.')
            : i18n.t('Your session has ended. Please sign in again.') }}
        </div>
      }
      @if (reset) {
        <div class="alert alert-success">{{ i18n.t('Your password was changed. Sign in with the new one.') }}</div>
      }
      @if (error()) {
        <div class="alert alert-danger">{{ i18n.t(error()!) }}</div>
      }
      <form method="post" [action]="action" (submit)="submit($event, email.value, password, remember.checked)">
        <!-- The session's token, and where the app is served from, for the redirect back. -->
        <input type="hidden" name="_token" [value]="token() ?? ''">
        <input type="hidden" name="base" [value]="base">
        <!-- The page's language, which the account then opens in (no X-Locale rides on a form post). -->
        <input type="hidden" name="locale" [value]="i18n.lang()">
        <input type="hidden" name="return" [value]="next">
        <div class="mb-3">
          <label class="form-label" for="login-email">Email</label>
          <input #email class="form-control" id="login-email" name="email" type="email" autocomplete="username" required autofocus>
        </div>
        <div class="mb-3">
          <label class="form-label" for="login-password">{{ i18n.t('Password') }}</label>
          <!-- The eye button shows the password as text while pressed on; mousedown is
               prevented so the cursor stays in the password box. The box is born
               type="password" (a plain attribute, never a binding): browsers offer to
               fill in and to save only a box that was a password box from the start. -->
          <div class="input-group">
            <input #password class="form-control" id="login-password" name="password" type="password"
                   autocomplete="current-password" autocapitalize="off" spellcheck="false" required>
            <button type="button" class="btn btn-outline-secondary password-toggle" aria-controls="login-password"
                    [attr.aria-pressed]="showPassword()"
                    [attr.aria-label]="showPassword() ? i18n.t('Hide password') : i18n.t('Show password')"
                    [title]="showPassword() ? i18n.t('Hide password') : i18n.t('Show password')"
                    (mousedown)="$event.preventDefault()" (click)="showAsText(!showPassword(), password)">
              <app-icon [name]="showPassword() ? 'eye-off' : 'eye'" />
            </button>
          </div>
          <div class="text-end small mt-1"><a routerLink="/forgot-password">{{ i18n.t('Forgot your password?') }}</a></div>
        </div>
        <div class="form-check mb-3">
          <input #remember class="form-check-input" id="login-remember" name="remember" type="checkbox" value="1">
          <label class="form-check-label" for="login-remember">{{ i18n.t('Remember me') }}</label>
        </div>
        <button class="btn btn-primary w-100" type="submit" [disabled]="busy()">{{ busy() ? i18n.t('Signing in…') : i18n.t('Sign in') }}</button>
      </form>
      @if (maintenance.registration()) {
        <p class="text-center mt-3 mb-0"><a routerLink="/sign-up">{{ i18n.t('Create an account') }}</a></p>
      }
      <p class="text-center small mt-2 mb-0"><a routerLink="/contact">{{ i18n.t('Contact us') }}</a></p>
      <!-- The other door [393], as the portal's login points here: an owner
           who has come to the clinics' login is a link away from their own.
           The portal is served under this address as well as its own name,
           so the route is right wherever this page is read. -->
      <p class="muted small text-center mt-3 mb-0">
        {{ i18n.t('Are you a pet owner?') }}
        <a routerLink="/portal/login">{{ i18n.t('Sign in to the owners’ portal.') }}</a>
      </p>
    </div>
  `,
})
export class LoginPage {
  protected i18n = inject(I18n);
  private auth = inject(Auth);
  protected maintenance = inject(Maintenance);
  private api = inject(Api);
  private route = inject(ActivatedRoute);
  protected busy = signal(false);
  protected error = signal<string | null>(null);
  /** '1' for a session that ran out, 'elsewhere' for one another device ended [285], null for neither. */
  protected expired = signal(this.route.snapshot.queryParamMap.get('expired'));
  protected showPassword = signal(false);
  /** Back from /reset-password/:token with a new password, which every session of the account had to give way to. */
  protected readonly reset = this.route.snapshot.queryParamMap.has('reset');
  /** Where the form posts: the backend's own login, same origin as this page. */
  protected readonly action = `${BACKEND}/login`;
  /** Where the app is served from ("/vetpal/", or "/" under `ng serve`). */
  protected readonly base = new URL(document.baseURI).pathname;
  protected readonly next = safeReturn(this.route.snapshot.queryParamMap.get('return'), '/');
  /** The session's CSRF token for the hidden field; null until it arrives. */
  protected token = signal<string | null>(null);

  constructor() {
    const failed = this.route.snapshot.queryParamMap.get('failed');
    if (failed) {
      this.error.set(FAILED[failed] ?? FAILED[1]);
    }
    this.newToken();
    // So an ordinary account is told before it types, not after it signs in.
    void this.maintenance.check();
  }

  /** Also starts the session the token belongs to, so the post is accepted. */
  private async newToken(): Promise<void> {
    try {
      this.token.set((await this.api.loginToken()).token);
    } catch {
      this.token.set(null); // the form signs in over the API instead; see submit()
    }
  }

  /** The eye button, and the submit putting it back: the box's own type, so it starts out masked. */
  protected showAsText(show: boolean, ...inputs: HTMLInputElement[]): void {
    this.showPassword.set(show);
    for (const input of inputs) input.type = show ? 'text' : 'password';
  }

  protected async submit(event: Event, email: string, password: HTMLInputElement, remember: boolean): Promise<void> {
    this.showAsText(false, password); // never leave the password readable on screen
    this.busy.set(true);
    leaving(); // whichever page answers fades in over this one [371]
    this.error.set(null);
    // With a token the browser posts the form itself: it signs in, lands on the app,
    // and the password manager has seen a login happen. Nothing else to do here.
    if (this.token()) {
      return;
    }
    // Without one (the token call failed): sign in over the API, then leave this page
    // with a page load, which is the next best thing for a password manager.
    event.preventDefault();
    try {
      await this.auth.login(email, password.value, remember);
      // Same rule as the form post (LoginController): in maintenance only an
      // administrator goes on to the app.
      const to = this.maintenance.on() && !this.auth.user()?.is_admin ? '/maintenance' : this.next;
      location.assign(new URL(to.replace(/^\//, ''), document.baseURI).href);
    } catch (e) {
      this.error.set(apiErrors(e)[0]);
      await this.newToken(); // perhaps it can be had now
    } finally {
      this.busy.set(false);
    }
  }
}
