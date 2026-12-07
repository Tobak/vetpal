import { Component, computed, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api, apiErrors, apiStatus } from '../core/api';
import { I18n } from '../core/i18n';
import { Icon } from '../shared/icons';

/**
 * /reset-password/:token — the page the «forgot your password» message opens
 * (App\Services\PasswordResetService). Public, and the token is the whole of
 * the request.
 *
 * It asks before it spends anything: mail scanners follow links by
 * themselves, so the link is only read on arrival and a person fills the
 * form in. Nobody is signed in by it — every session of the account ends —
 * and the page sends them to the login form instead, where their password
 * manager sees the new password used.
 *
 * `?welcome=1` is the same link sent to a clinic that has just signed itself
 * up: its first password, not a forgotten one, and only the words differ.
 */
@Component({
  selector: 'app-reset-password-page',
  imports: [Icon, RouterLink],
  template: `
    <div class="login-box login-screen card card-body">
      <h1 class="h4 mb-3"><img class="logo" src="favicon.svg?v=6" alt="" width="32" height="32">VetPal</h1>
      @if (loading()) {
        <p class="muted mb-0">{{ i18n.t('Loading…') }}</p>
      } @else if (email(); as address) {
        <p class="muted mb-3">{{ welcome ? i18n.t('Choose a password for your new VetPal account.') : i18n.t('Choose a new password for your VetPal account.') }}</p>
        @if (errors().length) {
          <div class="alert alert-danger"><ul class="mb-0">
            @for (e of errors(); track $index) { <li>{{ i18n.t(e) }}</li> }
          </ul></div>
        }
        <form method="post" (submit)="submit($event, password, confirm)">
          <div class="mb-3">
            <label class="form-label" for="reset-email">Email</label>
            <!-- The link's own address, shown and not asked for: also what a password
                 manager files the new password under. -->
            <input class="form-control" id="reset-email" name="email" type="email"
                   autocomplete="username" [value]="address" readonly>
          </div>
          <div class="mb-3">
            <label class="form-label" for="reset-password">{{ welcome ? i18n.t('Password') : i18n.t('New password') }}</label>
            <!-- Born type="password" (a plain attribute, never a binding): browsers offer
                 to save only what was a password box from the start. -->
            <div class="input-group">
              <input #password class="form-control" id="reset-password" name="password" type="password"
                     autocomplete="new-password" autocapitalize="off" spellcheck="false" minlength="10" maxlength="72" required autofocus>
              <button type="button" class="btn btn-outline-secondary password-toggle" aria-controls="reset-password"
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
            <label class="form-label" for="reset-confirm">{{ i18n.t('Password again') }}</label>
            <input #confirm class="form-control" id="reset-confirm" type="password"
                   autocomplete="new-password" autocapitalize="off" spellcheck="false" minlength="10" maxlength="72" required>
          </div>
          <button class="btn btn-primary w-100" type="submit" [disabled]="busy()">
            {{ busy() ? i18n.t('Saving…') : welcome ? i18n.t('Save password') : i18n.t('Change password') }}
          </button>
        </form>
      } @else {
        @for (e of errors(); track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
        <p class="mb-0"><a routerLink="/forgot-password">{{ i18n.t('Ask for a new link') }}</a></p>
      }
      <p class="text-center small mt-3 mb-0"><a routerLink="/login">{{ i18n.t('Back to sign in') }}</a></p>
    </div>
  `,
})
export class ResetPasswordPage {
  protected i18n = inject(I18n);
  private api = inject(Api);
  private router = inject(Router);
  private route = inject(ActivatedRoute);

  private params = toSignal(this.route.paramMap, { requireSync: true });
  private token = computed(() => this.params().get('token') ?? '');
  /** A new account's first password (the sign-up's message), not a forgotten one. */
  protected readonly welcome = this.route.snapshot.queryParamMap.has('welcome');
  private path = computed(() => `password-reset/${encodeURIComponent(this.token())}`);

  protected email = signal<string | null>(null);
  protected loading = signal(true);
  protected busy = signal(false);
  protected errors = signal<string[]>([]);
  protected showPassword = signal(false);

  constructor() {
    this.look();
  }

  /** Which address the link is for — a read, which spends nothing. */
  private async look(): Promise<void> {
    try {
      this.email.set((await this.api.get<{ email: string }>(this.path())).email);
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.loading.set(false);
    }
  }

  /** The eye button, and the submit putting it back: the boxes' own type, so they start out masked. */
  protected showAsText(show: boolean, ...inputs: HTMLInputElement[]): void {
    this.showPassword.set(show);
    for (const input of inputs) input.type = show ? 'text' : 'password';
  }

  protected async submit(event: Event, passwordBox: HTMLInputElement, confirmBox: HTMLInputElement): Promise<void> {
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
      await this.api.csrfCookie();
      await this.api.post(this.path(), { password, password_confirmation: confirm });
      this.router.navigate(['/login'], { queryParams: { reset: 1 } });
    } catch (e) {
      this.errors.set(apiErrors(e));
      // Spent or too old: what is left to say is the error, and where to get another.
      if ([404, 410].includes(apiStatus(e) ?? 0)) {
        this.email.set(null);
      }
    } finally {
      this.busy.set(false);
    }
  }
}
