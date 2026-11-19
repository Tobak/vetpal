import { Component, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { leaving } from '../core/arrive';
import { Auth } from '../core/auth';
import { I18n } from '../core/i18n';
import { PlanCards } from '../shared/plan-cards';
import { ClinicStorage } from '../shared/plans';

/**
 * /stopped — where a clinic whose subscription has run out is held: it
 * cancelled, the period it had paid for has ended (core/stopped.ts, and the
 * server's own App\Http\Middleware\EnsureClinicOpen), nothing at all is
 * charged any more, and its records are kept until a day it is told here and
 * deleted after it.
 *
 * Drawn bare, without the app's navbar (the route's `data.bare`): a menu whose
 * every entry came back to this page would be a door painted on a wall. What a
 * stopped clinic may still open is offered here instead, in words.
 *
 * The way back is the ordinary plan cards (shared/plan-cards.ts), the very
 * ones the settings page draws — picking one makes an order and the payment
 * is what brings the clinic back. A colleague invited into the clinic sees no
 * cards: the money is the account holder's alone, here as everywhere.
 */
@Component({
  selector: 'app-stopped-page',
  imports: [RouterLink, PlanCards],
  template: `
    <div class="stopped-screen">
      <div class="card card-body">
        <h1 class="h4 mb-3"><img class="logo" src="favicon.svg?v=6" alt="" width="32" height="32">VetPal</h1>

        @if (auth.user()?.plan === 'trial') {
          <h2 class="h5">{{ i18n.t('Your trial ended on %s.', auth.user()?.ends_at ?? '') }}</h2>
          <p class="mb-1">{{ i18n.t('Nothing was charged for it, and nothing is being charged now.') }}</p>
        } @else {
          <h2 class="h5">{{ i18n.t('Your subscription ended on %s.', auth.user()?.ends_at ?? '') }}</h2>
          <p class="mb-1">{{ i18n.t('Nothing is being charged.') }}</p>
        }
        <p class="mb-3">
          {{ i18n.t('Your records and files are kept until %s and deleted after that.', auth.user()?.keeps_until ?? '') }}
          <strong>{{ i18n.t('Choose a plan to open them again.') }}</strong>
        </p>

        @if (storage(); as s) {
          @if (owner()) {
            <app-plan-cards [storage]="s" />
          } @else {
            <p class="muted mb-0">{{ i18n.t('Only the account holder can bring the clinic back on a plan.') }}</p>
          }
        } @else {
          @for (e of failed(); track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
          @if (!failed().length) { <p class="muted mb-0">{{ i18n.t('Loading…') }}</p> }
        }

        <!-- The three doors that are still open, since there is no menu here. -->
        <p class="stopped-links mt-3 mb-0">
          <a routerLink="/profile">{{ i18n.t('Profile') }}</a>
          <a routerLink="/support">{{ i18n.t('Help & feedback') }}</a>
          <a href="#" (click)="$event.preventDefault(); signOut()">{{ i18n.t('Log out') }}</a>
        </p>
      </div>
    </div>
  `,
})
export class StoppedPage {
  protected i18n = inject(I18n);
  protected auth = inject(Auth);
  protected storage = signal<ClinicStorage | null>(null);
  protected failed = signal<string[]>([]);

  private api = inject(Api);

  constructor() {
    void this.load();
  }

  /** Whether this is the account the clinic belongs to: the money is the owner's. */
  protected owner(): boolean {
    return this.auth.user()?.is_owner !== false;
  }

  protected async signOut(): Promise<void> {
    leaving(true); // the login fades in over this page [371][379]
    await this.auth.logout(() => location.assign(new URL('login', document.baseURI).href));
  }

  /** How full the clinic is — open to everyone in it, stopped or not. */
  private async load(): Promise<void> {
    try {
      this.storage.set((await this.api.get<{ storage: ClinicStorage }>('user/storage')).storage);
    } catch (e) {
      this.failed.set(apiErrors(e));
    }
  }
}
