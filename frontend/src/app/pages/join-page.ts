import { Component, computed, inject, signal } from '@angular/core';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { toSignal } from '@angular/core/rxjs-interop';
import { Api, apiErrors, apiStatus } from '../core/api';
import { Auth, User } from '../core/auth';
import { offerToSavePassword } from '../core/credentials';
import { I18n } from '../core/i18n';
import { Icon } from '../shared/icons';

/** What the link is for, as the server reads it off the token. */
interface Invitation {
  clinic: string;
  email: string;
  /** The vet whose card the invitation came from [441], to start the name box with; '' otherwise. */
  name?: string;
}

/**
 * /join/:token — the page someone opens out of the message a clinic sent
 * asking them to work in it. It is **public**: they have no account here
 * yet, and the token is the whole of the request (there is no clinic and no
 * code to go by until it is read).
 *
 * It asks before it makes anything. Mail readers, scanners and link checkers
 * follow a link in a message by themselves, so creating the account on
 * arrival would have them answering for the person: the page says which
 * clinic is asking and at which address, and a person fills the form in.
 *
 * Nothing of the clinic's records is shown — there is no account to show
 * them to until the form is sent. The address is the invitation's own and
 * can't be edited: it is what the clinic vouched for, and what the account
 * will sign in with.
 */
@Component({
  selector: 'app-join-page',
  imports: [Icon, RouterLink],
  template: `
    <!-- A login screen in look and behaviour [444], as the contact form is [394]:
         the login-screen class, and its address in core/login-address.ts and
         public/boot.js. (No backticks in this comment.) -->
    <div class="login-box login-screen card card-body">
      <h1 class="h4 mb-1"><img class="logo" src="favicon.svg?v=6" alt="" width="32" height="32">VetPal</h1>

      @if (loading()) {
        <p class="muted mb-0">{{ i18n.t('Loading…') }}</p>
      } @else if (signingIn()) {
        <!-- The account is made and the reader is being signed in [445]: the form has
             done its work, so it goes at once, rather than standing filled in under the
             browser's offer to save the password and through the page load after it. -->
        <p class="muted mb-0">{{ i18n.t('Signing in…') }}</p>
      } @else if (invitation(); as inv) {
        <p class="muted mb-3">{{ i18n.t('%s would like you to work with them in VetPal.', inv.clinic) }}</p>
        @if (errors().length) {
          <div class="alert alert-danger"><ul class="mb-0">
            @for (e of errors(); track $index) { <li>{{ i18n.t(e) }}</li> }
          </ul></div>
        }
        <form method="post" (submit)="submit($event, name.value, password, confirm)">
          <div class="mb-3">
            <label class="form-label" for="join-email">Email</label>
            <!-- The address the invitation was sent to: what the account will sign in
                 with, and the clinic's to choose, so it is shown and not asked for. -->
            <input class="form-control" id="join-email" name="email" type="email"
                   autocomplete="username" [value]="inv.email" readonly>
          </div>
          <div class="mb-3">
            <label class="form-label" for="join-name">{{ i18n.t('Your name') }}</label>
            <input #name class="form-control" id="join-name" autocomplete="name" maxlength="100" required autofocus [value]="inv.name ?? ''">
          </div>
          <div class="mb-3">
            <label class="form-label" for="join-password">{{ i18n.t('Password') }}</label>
            <!-- Both boxes are born type="password" (a plain attribute, never a binding):
                 browsers offer to fill in and to save only what was a password box from
                 the start. The eye button switches them to text, and back. -->
            <div class="input-group">
              <input #password class="form-control" id="join-password" name="password" type="password"
                     autocomplete="new-password" autocapitalize="off" spellcheck="false" minlength="10" maxlength="72" required>
              <button type="button" class="btn btn-outline-secondary password-toggle" aria-controls="join-password"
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
            <label class="form-label" for="join-confirm">{{ i18n.t('Password again') }}</label>
            <input #confirm class="form-control" id="join-confirm" type="password"
                   autocomplete="new-password" autocapitalize="off" spellcheck="false" minlength="10" maxlength="72" required>
          </div>
          <button class="btn btn-primary w-100" type="submit" [disabled]="busy()">
            {{ busy() ? i18n.t('Creating your account…') : i18n.t('Join %s', inv.clinic) }}
          </button>
        </form>
        <p class="muted small mt-3 mb-0">
          {{ i18n.t('Were you not expecting this? Then simply close this page: nothing is created until you fill this in.') }}
        </p>
      } @else {
        @for (e of errors(); track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
        <p class="muted mb-0">{{ i18n.t('Ask the clinic to send you a new invitation.') }}</p>
      }
      @if (!signingIn()) {
        <p class="text-center mt-3 mb-0"><a routerLink="/login">{{ i18n.t('Sign in') }}</a></p>
      }
    </div>
  `,
})
export class JoinPage {
  protected i18n = inject(I18n);
  private api = inject(Api);
  private auth = inject(Auth);
  private router = inject(Router);
  private route = inject(ActivatedRoute);

  private params = toSignal(this.route.paramMap, { requireSync: true });
  protected token = computed(() => this.params().get('token') ?? '');

  protected invitation = signal<Invitation | null>(null);
  protected loading = signal(true);
  protected busy = signal(false);
  protected errors = signal<string[]>([]);
  /** The account is made [445]: from here until the next page, no form, only «Signing in…». */
  protected signingIn = signal(false);

  constructor() {
    this.look();
  }

  /** What the link is for — a read, which creates nothing. */
  private async look(): Promise<void> {
    try {
      this.invitation.set(await this.api.get<Invitation>(`invitation/${encodeURIComponent(this.token())}`));
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.loading.set(false);
    }
  }

  protected showPassword = signal(false);

  /** The eye button, and the submit putting it back: the boxes' own type, so they start out masked. */
  protected showAsText(show: boolean, ...inputs: HTMLInputElement[]): void {
    this.showPassword.set(show);
    for (const input of inputs) input.type = show ? 'text' : 'password';
  }


  protected async submit(event: Event, name: string, passwordBox: HTMLInputElement, confirmBox: HTMLInputElement): Promise<void> {
    event.preventDefault();
    this.showAsText(false, passwordBox, confirmBox); // never leave the password readable on screen
    const [password, confirm] = [passwordBox.value, confirmBox.value];
    if (password !== confirm) {
      this.errors.set(['The two passwords are not the same.']);
      return;
    }
    this.busy.set(true);
    this.errors.set([]);
    const email = this.invitation()?.email ?? '';
    try {
      // The cookie the server checks on anything that changes something.
      await this.api.csrfCookie();
      const { user } = await this.api.post<{ user: User }>(
        `invitation/${encodeURIComponent(this.token())}/accept`,
        { name, password, password_confirmation: confirm });
      this.auth.joinedClinic(user);
      this.signingIn.set(true);
      // As on the sign-up page: told outright, this page stays (the bar asking whether
      // to save lives in it); left to its guesswork, the browser wants the page load.
      if (await offerToSavePassword(email, password, name)) {
        this.router.navigateByUrl('/');
      } else {
        location.assign(document.baseURI);
      }
    } catch (e) {
      this.errors.set(apiErrors(e));
      // A spent, cancelled or expired link: what is left to say is the error.
      if ([404, 409, 410].includes(apiStatus(e) ?? 0)) {
        this.invitation.set(null);
      }
    } finally {
      this.busy.set(false);
    }
  }
}
