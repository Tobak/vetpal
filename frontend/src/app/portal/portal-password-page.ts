import { Component, computed, inject, signal } from '@angular/core';
import { ActivatedRoute, Router } from '@angular/router';
import { toSignal } from '@angular/core/rxjs-interop';
import { apiErrors, apiStatus } from '../core/api';
import { offerToSavePassword } from '../core/credentials';
import { I18n } from '../core/i18n';
import { PortalAuth } from '../core/portal-auth';
import { InstallButton } from '../shared/install-button';
import { LangSwitch } from '../shared/lang-switch';
import { Icon } from '../shared/icons';

/** What the link is for, as the server reads it off the token. */
interface Link {
  email: string;
  /** Whether there is already an account for the address (a new password, not a first one). */
  exists: boolean;
  name: string;
}

/**
 * /portal/password/:token — the page an animal's owner opens out of the
 * message we sent them, to choose a password. It is **public**: a first-time
 * reader has no account here, and the token is the whole of the request.
 *
 * It asks before it makes anything. Mail readers, scanners and link checkers
 * follow a link by themselves, so creating the account on arrival would have
 * them answering for the person: the page says which address the link is for,
 * and a person fills the form in.
 *
 * Nothing of any clinic's records is shown — there is nothing to show it to
 * until the form is sent — and the address can't be edited: it is the one the
 * link was sent to, which is the whole of what it proves.
 */
@Component({
  selector: 'app-portal-password-page',
  imports: [Icon, InstallButton, LangSwitch],
  template: `
    <!-- A login screen in look and behaviour [444], as the portal's login is: its
         bar with the logo and the language, and the login-screen card; its address
         is a login address in core/login-address.ts and public/boot.js. This page
         and the login are the only ones an owner reads before there is a top to
         carry the language (shared/lang-switch.ts), and the message that brought
         them here was written in their clinic's language, which need not be theirs.
         No theme switch on a login screen [364]. (No backticks in this comment.) -->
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

      @if (loading()) {
        <p class="muted mb-0">{{ i18n.t('Loading…') }}</p>
      } @else if (signingIn()) {
        <!-- The account is made and the reader is being signed in [445]: the form has
             done its work, so it goes at once, rather than standing filled in under the
             browser's offer to save the password and through the page load after it. -->
        <p class="muted mb-0">{{ i18n.t('Signing in…') }}</p>
      } @else if (link(); as l) {
        <p class="muted mb-3">
          {{ l.exists ? i18n.t('Choose a new password for your VetPal account.')
                      : i18n.t('Choose a password and you can read the records of your animals whenever you like.') }}
        </p>
        @if (errors().length) {
          <div class="alert alert-danger"><ul class="mb-0">
            @for (e of errors(); track $index) { <li>{{ i18n.t(e) }}</li> }
          </ul></div>
        }
        <form method="post" (submit)="submit($event, name.value, password, confirm)">
          <div class="mb-3">
            <label class="form-label" for="portal-set-email">Email</label>
            <!-- The address the link was sent to: what the account signs in with, and
                 what the link proves, so it is shown and not asked for. -->
            <input class="form-control" id="portal-set-email" name="email" type="email"
                   autocomplete="username" [value]="l.email" readonly>
          </div>
          <div class="mb-3">
            <label class="form-label" for="portal-set-name">{{ i18n.t('Your name') }}</label>
            <input #name class="form-control" id="portal-set-name" autocomplete="name" maxlength="100"
                   [value]="l.name" required autofocus>
          </div>
          <div class="mb-3">
            <label class="form-label" for="portal-set-password">{{ i18n.t('Password') }}</label>
            <!-- Both boxes are born type="password" (a plain attribute, never a binding):
                 browsers offer to fill in and to save only what was a password box from
                 the start. The eye button switches them to text, and back. -->
            <div class="input-group">
              <input #password class="form-control" id="portal-set-password" name="password" type="password"
                     autocomplete="new-password" autocapitalize="off" spellcheck="false" minlength="10" maxlength="72" required>
              <button type="button" class="btn btn-outline-secondary password-toggle" aria-controls="portal-set-password"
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
            <label class="form-label" for="portal-set-confirm">{{ i18n.t('Password again') }}</label>
            <input #confirm class="form-control" id="portal-set-confirm" type="password"
                   autocomplete="new-password" autocapitalize="off" spellcheck="false" minlength="10" maxlength="72" required>
          </div>
          <button class="btn btn-primary w-100" type="submit" [disabled]="busy()">
            {{ busy() ? i18n.t('Saving…') : (l.exists ? i18n.t('Save the password') : i18n.t('Open my portal')) }}
          </button>
        </form>
        <p class="muted small mt-3 mb-0">
          {{ i18n.t('Were you not expecting this? Then simply close this page: nothing changes until you fill this in.') }}
        </p>
      } @else {
        @for (e of errors(); track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
        <p class="muted mb-0">{{ i18n.t('Ask for a new link on the sign-in page.') }}</p>
        <p class="text-center mt-3 mb-0"><a [href]="loginUrl">{{ i18n.t('Sign in') }}</a></p>
      }
    </div>
  `,
})
export class PortalPasswordPage {
  protected i18n = inject(I18n);
  private auth = inject(PortalAuth);
  private router = inject(Router);
  private route = inject(ActivatedRoute);

  private params = toSignal(this.route.paramMap, { requireSync: true });
  protected token = computed(() => this.params().get('token') ?? '');

  protected link = signal<Link | null>(null);
  protected loading = signal(true);
  protected busy = signal(false);
  protected errors = signal<string[]>([]);
  /** The account is made [445]: from here until the next page, no form, only «Signing in…». */
  protected signingIn = signal(false);
  protected showPassword = signal(false);
  /** A plain link, not a route: the login page wants a page load of its own. */
  protected readonly loginUrl = new URL('portal/login', document.baseURI).href;

  constructor() {
    this.look();
  }

  /** What the link is for — a read, which spends nothing. */
  private async look(): Promise<void> {
    try {
      this.link.set(await this.auth.look(this.token()));
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.loading.set(false);
    }
  }

  protected showAsText(show: boolean, ...inputs: HTMLInputElement[]): void {
    this.showPassword.set(show);
    for (const input of inputs) input.type = show ? 'text' : 'password';
  }

  protected async submit(event: Event, name: string, passwordBox: HTMLInputElement, confirmBox: HTMLInputElement): Promise<void> {
    event.preventDefault();
    this.showAsText(false, passwordBox, confirmBox); // never leave a password readable on screen
    const [password, confirm] = [passwordBox.value, confirmBox.value];
    if (password !== confirm) {
      this.errors.set(['The two passwords are not the same.']);
      return;
    }
    this.busy.set(true);
    this.errors.set([]);
    const email = this.link()?.email ?? '';
    try {
      await this.auth.setPassword(this.token(), name, password, confirm);
      this.signingIn.set(true);
      // As on the clinic's own join page: told outright, this page stays (the bar
      // asking whether to save lives in it); left to its guesswork, the browser
      // wants the page load.
      if (await offerToSavePassword(email, password, name)) {
        this.router.navigateByUrl('/portal');
      } else {
        location.assign(new URL('portal', document.baseURI).href);
      }
    } catch (e) {
      this.errors.set(apiErrors(e));
      // A spent or stale link: what is left to say is the error, not the form.
      if ([404, 409, 410].includes(apiStatus(e) ?? 0)) {
        this.link.set(null);
      }
    } finally {
      this.busy.set(false);
    }
  }
}
