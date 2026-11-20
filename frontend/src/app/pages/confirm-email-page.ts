import { Component, computed, inject, signal } from '@angular/core';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { toSignal } from '@angular/core/rxjs-interop';
import { Api, apiErrors } from '../core/api';
import { I18n } from '../core/i18n';
import { Icon } from '../shared/icons';

/** What the link is for, as the server reads it off the token. */
interface Link {
  owner: string;
  clinic: string;
  email: string;
  confirmed: boolean;
}

/**
 * /confirm-email/:token — the page an animal's owner opens out of the message
 * their vet sent them. It is **public**: they have no account here and never
 * will, and the token is the whole of the request (record codes repeat
 * between clinics, so nothing else could find the row).
 *
 * It asks before it does anything. Mail readers, scanners and link checkers
 * follow a link in a message by themselves, so confirming on arrival would
 * have them answering for the owner: the page says whose address it is and
 * which clinic is asking, and a person presses the button.
 *
 * Nothing of the clinic's records is shown but the owner's own name and
 * address — whoever holds the link was sent it at that address.
 */
@Component({
  selector: 'app-confirm-email-page',
  imports: [RouterLink, Icon],
  template: `
    <!-- A login screen in look and behaviour [444], as the contact form is [394]:
         the login-screen class, and its address in core/login-address.ts and
         public/boot.js. (No backticks in this comment.) -->
    <div class="login-box login-screen card card-body">
      <h1 class="h4 mb-3"><img class="logo" src="favicon.svg?v=6" alt="" width="32" height="32">VetPal</h1>

      @if (loading()) {
        <p class="muted mb-0">{{ i18n.t('Loading…') }}</p>
      } @else if (done()) {
        <div class="alert alert-success">
          <app-icon name="check" />
          {{ i18n.t('Thank you! Your email address is confirmed.') }}
        </div>
        <p class="mb-0">{{ i18n.t('%s can now write to you at %s.', link()!.clinic, link()!.email) }}</p>
      } @else if (link(); as l) {
        <p class="mb-1">{{ i18n.t('%s would like to write to you about your animals.', l.clinic) }}</p>
        <p class="mb-3">{{ i18n.t('Is %s your email address?', l.email) }}</p>
        @for (e of errors(); track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
        <button class="btn btn-primary w-100" type="button" [disabled]="busy()" (click)="confirm()">
          {{ busy() ? i18n.t('Sending…') : i18n.t('Yes, this is my address') }}
        </button>
        <p class="muted small mt-3 mb-0">
          {{ i18n.t('Were you not expecting this? Then simply close this page: nothing is sent to an address nobody has confirmed.') }}
        </p>
      } @else {
        @for (e of errors(); track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
        <p class="muted mb-0">{{ i18n.t('Ask the clinic to send you a new link.') }}</p>
      }
      <p class="text-center mt-3 mb-0"><a routerLink="/login">VetPal</a></p>
    </div>
  `,
})
export class ConfirmEmailPage {
  protected i18n = inject(I18n);
  private api = inject(Api);
  private route = inject(ActivatedRoute);

  private params = toSignal(this.route.paramMap, { requireSync: true });
  protected token = computed(() => this.params().get('token') ?? '');

  protected link = signal<Link | null>(null);
  protected loading = signal(true);
  protected busy = signal(false);
  protected errors = signal<string[]>([]);
  /** Confirmed just now, or already by the time this page was opened. */
  protected done = computed(() => !!this.link()?.confirmed);

  constructor() {
    this.look();
  }

  /** What the link is for — a read, so opening the page confirms nothing. */
  private async look(): Promise<void> {
    try {
      this.link.set(await this.api.get<Link>(`owner-email/${encodeURIComponent(this.token())}`));
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.loading.set(false);
    }
  }

  protected async confirm(): Promise<void> {
    if (this.busy()) return;
    this.busy.set(true);
    this.errors.set([]);
    try {
      // The cookie the server checks on anything that changes something.
      await this.api.csrfCookie();
      this.link.set(await this.api.post<Link>(`owner-email/${encodeURIComponent(this.token())}/confirm`));
    } catch (e) {
      this.errors.set(apiErrors(e));
      this.link.set(null); // a spent or changed link: what is left to say is the error
    } finally {
      this.busy.set(false);
    }
  }
}
