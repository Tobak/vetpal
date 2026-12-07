import { Component, computed, inject, signal } from '@angular/core';
import { RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';
import { SLOW_POLL_MS, pollWhileVisible } from '../../core/poll';
import { AdminApi, SmsCredits } from './admin-api';

/**
 * Below this many credits the counter turns amber: a guess at the cushion worth
 * having while a top-up with the provider is arranged, to be moved at will —
 * not a rule of the provider's.
 */
const LOW_CREDITS = 100;

/**
 * The administration section's own top: the heading, the links across it, and
 * the outlet its pages are drawn in.
 *
 * It is a section and not a page because of what it holds — the accounts, one
 * page per account, the messages, the orders and the site itself — and a tab
 * strip over one component had become the way all of that was reached. Each
 * link is an address of its own, so an account is bookmarkable and the browser's
 * Back does what it looks like it does.
 *
 * The constants every page of it needs (the plans, the sizes, the prices, the
 * SMS packages, the unread counts) are read **here**, once, and handed down
 * through AdminApi rather than ridden along with each list.
 *
 * Beside the heading, what is left of **our** account with the SMS provider:
 * the one figure here that moves by itself (every clinic's every SMS takes from
 * it), so it is asked again every SLOW_POLL_MS while the panel is being read,
 * and at once on coming back to it — never in a hidden tab. A failed ask keeps
 * the last figure standing rather than blinking it away.
 *
 * No world-colour bar down the heading (styles.css's .page-group): the three
 * hues mean which of the clinic's worlds a page is in — the records, the
 * materials, the books — and the panel is in none of them. A fourth would spend
 * a signal that is already carrying the badges and the money.
 *
 * Written in English throughout, like every page under pages/admin/.
 */
@Component({
  selector: 'app-admin-shell',
  imports: [RouterLink, RouterLinkActive, RouterOutlet],
  template: `
    <div class="admin-head">
      <h1 class="h3 mb-0">Administration</h1>
      @if (maintenance()) {
        <span class="badge text-bg-warning">In maintenance</span>
      }
      @if (sms(); as s) {
        <span class="admin-credits" [class.low]="low()" role="status"
              title="What is left of VetPal's own account with the SMS provider, asked every minute">
          @if (!s.configured) {
            No SMS provider configured
          } @else if (s.credits === null) {
            SMS credits: <strong>unavailable</strong>
          } @else {
            SMS credits: <strong>{{ creditsText() }}</strong>
          }
        </span>
      }
    </div>

    <nav class="admin-nav" aria-label="Administration">
      <a routerLink="/admin/accounts" routerLinkActive="active">Accounts</a>
      <a routerLink="/admin/users" routerLinkActive="active">Users</a>
      <a routerLink="/admin/messages" routerLinkActive="active">
        Messages
        @if (unreadTotal()) { <span class="badge text-bg-danger">{{ unreadTotal() }}</span> }
      </a>
      <a routerLink="/admin/system" routerLinkActive="active">System</a>
    </nav>

    <router-outlet />
  `,
})
export class AdminShell {
  private admin = inject(AdminApi);

  protected maintenance = computed(() => this.admin.bootstrap().maintenance);
  protected unreadTotal = computed(() => {
    const unread = this.admin.unread();

    return unread.app + unread.landing;
  });

  /** The provider's last answer; undefined until the first one, and kept through a failed ask. */
  protected sms = signal<SmsCredits | undefined>(undefined);
  protected low = computed(() => {
    const credits = this.sms()?.credits;

    return credits != null && credits < LOW_CREDITS;
  });
  protected creditsText = computed(() =>
    (this.sms()?.credits ?? 0).toLocaleString('en', { maximumFractionDigits: 2 }));

  constructor() {
    // The section's own one read. It is not a resolver: a page of the panel is
    // worth drawing while the figures are on their way, and every one of them
    // asks for its own rows anyway.
    void this.admin.load().catch(() => undefined);
    void this.askCredits();
    pollWhileVisible(() => this.askCredits(), SLOW_POLL_MS);
  }

  private async askCredits(): Promise<void> {
    try {
      this.sms.set(await this.admin.smsCredits());
    } catch {
      // The last figure stays; a counter is not worth an error message.
    }
  }
}
