import { Component, inject, signal } from '@angular/core';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { Api, BACKEND, apiErrors } from '../core/api';
import { leaving } from '../core/arrive';
import { safeReturn } from '../core/flash';
import { I18n } from '../core/i18n';
import { Maintenance } from '../core/maintenance';
import { PortalAuth } from '../core/portal-auth';
import { mainSite, portalHost } from '../core/portal-host';
import { LangSwitch } from '../shared/lang-switch';
import { Icon } from '../shared/icons';
import { InstallButton } from '../shared/install-button';

/** What the server sends back as ?failed=… when the form post signed nobody in. */
const FAILED: Record<string, string> = {
  1: 'These credentials do not match our records.',
  unlisted: 'Your clinic no longer has this email address on your record. Ask them to add it again.',
};

/**
 * /portal/login — the way into the owners' portal, and the only place an
 * account is ever made.
 *
 * The form is posted by the browser, not by JavaScript, to the backend's own
 * /portal-login (App\Http\Controllers\LoginController::portal), for the reason
 * the clinic's login page does the same: that is the only way a password
 * manager reliably notices a login. Without a CSRF token it falls back to the
 * API, so signing in is always possible.
 *
 * Under it is the whole of signing up: an address, and a link. There is
 * nothing to fill in because there is nothing to create — an account is worth
 * having only to whoever a clinic already lists as an owner. The answer is the
 * same whether we know the address or not, so this page can never be used to
 * find out who is a vet's client.
 */
@Component({
  selector: 'app-portal-login-page',
  imports: [Icon, InstallButton, LangSwitch, RouterLink],
  template: `
    <!-- The login screens' bar [360]: the logo on the rail's green, as the clinic's
         login draws it, and the language in it. This page and the one the message's
         link opens are the only ones an owner reads before there is a top to
         carry it (shared/lang-switch.ts), and the message that brought them
         here was written in their clinic's language, which need not be theirs.
         No theme switch on a login screen [364]: it is drawn in the rail's colours
         whatever the theme, so the switch would change nothing a reader could see. -->
    <header class="login-bar">
      <img class="brand-logo" src="logo2.png?v=6" alt="VetPal" width="1280" height="1024">
      <div class="portal-switches">
        <!-- Before signing in as well as after (shared/install-button.ts). -->
        <app-install-button />
        <app-lang-switch />
      </div>
    </header>
    <div class="login-box login-screen card card-body">
      <h1 class="h4 mb-1"><img class="logo" src="favicon.svg?v=6" alt="" width="32" height="32">VetPal</h1>
      <p class="muted mb-3">{{ i18n.t('Your animals, their appointments and what your vet has shared with you.') }}</p>

      @if (maintenance.on()) {
        <div class="alert alert-warning">{{ i18n.t('VetPal is being maintained right now. Please try again shortly.') }}</div>
      }
      @if (error()) {
        <div class="alert alert-danger">{{ i18n.t(error()!) }}</div>
      }

      <form method="post" [action]="action" (submit)="submit($event, email.value, password)">
        <!-- The session's token, and where the app is served from, for the redirect back. -->
        <input type="hidden" name="_token" [value]="token() ?? ''">
        <input type="hidden" name="base" [value]="base">
        <input type="hidden" name="locale" [value]="i18n.lang()">
        <input type="hidden" name="return" [value]="next">
        <div class="mb-3">
          <label class="form-label" for="portal-email">Email</label>
          <input #email class="form-control" id="portal-email" name="email" type="email"
                 autocomplete="username" required autofocus>
        </div>
        <div class="mb-3">
          <label class="form-label" for="portal-password">{{ i18n.t('Password') }}</label>
          <!-- Born type="password" (a plain attribute, never a binding): browsers offer
               to fill in and to save only a box that was a password box from the start. -->
          <div class="input-group">
            <input #password class="form-control" id="portal-password" name="password" type="password"
                   autocomplete="current-password" autocapitalize="off" spellcheck="false" required>
            <button type="button" class="btn btn-outline-secondary password-toggle" aria-controls="portal-password"
                    [attr.aria-pressed]="showPassword()"
                    [attr.aria-label]="showPassword() ? i18n.t('Hide password') : i18n.t('Show password')"
                    [title]="showPassword() ? i18n.t('Hide password') : i18n.t('Show password')"
                    (mousedown)="$event.preventDefault()" (click)="showAsText(!showPassword(), password)">
              <app-icon [name]="showPassword() ? 'eye-off' : 'eye'" />
            </button>
          </div>
        </div>
        <button class="btn btn-primary w-100" type="submit" [disabled]="busy()">
          {{ busy() ? i18n.t('Signing in…') : i18n.t('Sign in') }}
        </button>
      </form>

      <!-- Signing up and forgetting a password are the same thing here: prove you
           can read mail at the address your vet has, then choose a password. -->
      <hr class="my-3">
      @if (sent()) {
        <div class="alert alert-success mb-0">{{ i18n.t(sent()!) }}</div>
      } @else {
        <p class="small mb-2">
          {{ i18n.t('First time here, or forgotten your password? Give the email address your vet has for you and we will send you a link.') }}
        </p>
        <form (submit)="askForLink($event, linkEmail.value)">
          <div class="input-group">
            <input #linkEmail class="form-control" type="email" [attr.aria-label]="i18n.t('Your email address')"
                   [placeholder]="i18n.t('Your email address')" autocomplete="email" required>
            <button class="btn btn-outline-secondary" type="submit" [disabled]="sending()">
              {{ sending() ? i18n.t('Sending…') : i18n.t('Send me a link') }}
            </button>
          </div>
        </form>
        @if (linkError()) {
          <div class="alert alert-danger mt-2 mb-0">{{ i18n.t(linkError()!) }}</div>
        }
      }
      <!-- The one link the portal makes out of itself (core/portal-host.ts):
           a vet who has read their own client's message is at the wrong door,
           and the right one is a name away at the portal's own host. -->
      <p class="muted small mt-3 mb-0">
        {{ i18n.t('Are you a vet?') }}
        <!-- The way the clinics' login comes here, back [395]: under the main
             address an ordinary route, so the login fades in as any page
             does; on the portal's own name another site, so a page load —
             to the login itself, which is green from its first frame, and
             not the site's root, which is not. -->
        @if (portalHost) {
          <a [href]="mainSite() + 'login'">{{ i18n.t('Sign in to your clinic on the main page.') }}</a>
        } @else {
          <a routerLink="/login">{{ i18n.t('Sign in to your clinic on the main page.') }}</a>
        }
      </p>
    </div>
  `,
})
export class PortalLoginPage {
  protected i18n = inject(I18n);
  protected maintenance = inject(Maintenance);
  protected readonly mainSite = mainSite;
  protected readonly portalHost = portalHost;
  private auth = inject(PortalAuth);
  private api = inject(Api);
  private route = inject(ActivatedRoute);

  protected busy = signal(false);
  protected sending = signal(false);
  protected error = signal<string | null>(null);
  protected linkError = signal<string | null>(null);
  protected sent = signal<string | null>(null);
  protected showPassword = signal(false);

  /** Where the form posts: the backend's own portal login, same origin as this page. */
  protected readonly action = `${BACKEND}/portal-login`;
  /** Where the app is served from ("/vetpal/", or "/" under `ng serve`). */
  protected readonly base = new URL(document.baseURI).pathname;
  protected readonly next = safeReturn(this.route.snapshot.queryParamMap.get('return'), '/portal');
  /** The session's CSRF token for the hidden field; null until it arrives. */
  protected token = signal<string | null>(null);

  constructor() {
    const failed = this.route.snapshot.queryParamMap.get('failed');
    if (failed) {
      this.error.set(FAILED[failed] ?? FAILED[1]);
    }
    this.newToken();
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

  protected async submit(event: Event, email: string, password: HTMLInputElement): Promise<void> {
    this.showAsText(false, password); // never leave the password readable on screen
    this.busy.set(true);
    leaving(); // whichever page answers fades in over this one [371]
    this.error.set(null);
    // With a token the browser posts the form itself: it signs in, lands on the
    // portal, and the password manager has seen a login happen.
    if (this.token()) {
      return;
    }
    event.preventDefault();
    try {
      await this.auth.login(email, password.value);
      location.assign(new URL(this.next.replace(/^\//, ''), document.baseURI).href);
    } catch (e) {
      this.error.set(apiErrors(e)[0]);
      await this.newToken(); // perhaps it can be had now
    } finally {
      this.busy.set(false);
    }
  }

  /**
   * «Send me a link». The answer says the same thing for an address we have
   * and one we have not, so nothing here tells the asker whose client somebody
   * is.
   */
  protected async askForLink(event: Event, email: string): Promise<void> {
    event.preventDefault();
    this.sending.set(true);
    this.linkError.set(null);
    try {
      this.sent.set(await this.auth.requestLink(email));
    } catch (e) {
      this.linkError.set(apiErrors(e)[0]);
    } finally {
      this.sending.set(false);
    }
  }
}
