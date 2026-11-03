import { Component, computed, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { Auth } from '../core/auth';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { money } from '../shared/money';
import { PLAN_NAMES } from '../shared/plans';

/**
 * What the payment is for, as the server reads it off the token. One of three
 * kinds, and the fields of the others are simply not there: a package of SMS;
 * space on top of the plan — a rate, so it carries what is paid now (the rest
 * of the charging period, `until` its last day) and what it adds to every
 * month after that; or the plan itself, which starts a charging period of its
 * own, so what is paid is the whole of it (`until` its last day) and
 * `monthly_eur` is what it comes to from then on.
 */
interface Order {
  kind: 'sms' | 'space' | 'plan';
  price_eur: number;
  sms?: number;
  plan?: string;
  blocks?: number;
  gb?: number;
  extra_gb?: number;
  monthly_eur?: number;
  until?: string;
}

/**
 * The one rule of the stand-in: a card number ending in these digits is
 * refused. It is here so the refusal can be seen and tried — a payment page
 * that always says yes is only half a payment page.
 *
 * It is checked in the browser and nowhere else, because the card boxes must
 * never be posted: nothing typed into them leaves this page.
 */
const DECLINED_ENDING = '0000';

/**
 * /pay/:token — paying for what the clinic has picked: a package of SMS, more
 * room for its files, or another plan.
 *
 * It is not a real payment page, and says so on itself: VetPal has no card
 * provider yet, no card is charged, and nothing typed in the boxes ever
 * leaves the browser — the only thing posted is the token in the address.
 * What is real is the order behind it: picking wrote one, and pressing Pay is
 * what adds the SMS or the space to the account (App\Services\OrderService).
 * The day a provider is connected, this page is what it replaces.
 *
 * Space is charged for the rest of the period it is taken on in and is part
 * of the monthly rate from the next one, so the page says both figures — what
 * is paid now, and what the month comes to afterwards. A plan says the same
 * two, for a different reason: entering one starts the period, so the whole of
 * it is paid here and the same figure is what every month comes to. SMS are
 * paid once and never expire, so there is only the one figure.
 *
 * The wordmark is an invented, generic one. It never imitates a real
 * provider's name, mark or colours: the whole point of the page is being
 * honest about what it is.
 *
 * Drawn bare — no VetPal navbar, bars or flash message (the route's
 * `data.bare`, read by app.ts) — since it stands in for a page the clinic was
 * sent to. So it says what it has to say itself, as the public pages do.
 */
@Component({
  selector: 'app-pay-page',
  template: `
    <div class="pay-screen">
      <div class="pay-card">
        <div class="pay-brand">
          <span class="pay-mark">DEMO PAY</span>
          <span class="pay-kind">{{ i18n.t('Card payment') }}</span>
        </div>

        @if (loading()) {
          <p class="muted mb-0">{{ i18n.t('Loading…') }}</p>
        } @else if (order(); as o) {
          <div class="pay-rows">
            <div class="pay-row">
              <span class="muted">{{ i18n.t('Paying') }}</span>
              <span>VetPal</span>
            </div>
            <div class="pay-row">
              <span class="muted">{{ i18n.t('For') }}</span>
              @if (o.kind === 'plan') {
                <span>
                  {{ i18n.t('The %s plan', planName(o.plan!)) }}
                  <small class="muted d-block">{{ i18n.t('%d GB for your files', o.gb!) }}</small>
                  @if (o.blocks) {
                    <small class="muted d-block">{{ i18n.t('With %s GB of extra space.', o.extra_gb!) }}</small>
                  }
                </span>
              } @else if (o.kind === 'space') {
                <span>
                  {{ i18n.t('%s GB more space', o.extra_gb!) }}
                  <small class="muted d-block">{{ i18n.t('Your space becomes %s GB.', o.gb!) }}</small>
                </span>
              } @else {
                <span>{{ i18n.t('%d SMS', o.sms!) }}</span>
              }
            </div>
            @if (auth.user(); as u) {
              <div class="pay-row">
                <span class="muted">{{ i18n.t('Name on card') }}</span>
                <span>{{ u.clinic }}</span>
              </div>
            }
            <div class="pay-row pay-amount">
              <span>{{ i18n.t('Total') }}</span>
              <strong>{{ euro(o.price_eur) }}</strong>
            </div>
          </div>
          <!-- A plan is paid in advance, because entering one starts the period
               it is paid for. The period it ends is charged for its own days by
               the bill itself, which is why nothing about it is said as money. -->
          @if (o.kind === 'plan' && o.until) {
            <p class="muted small mb-1">
              {{ i18n.t('A new charging period starts today and runs to %s. €%d a month from then on.', day(o.until), o.monthly_eur!) }}
            </p>
            <p class="muted small mb-1">{{ i18n.t('The plan you are leaving is charged only for the days you used it.') }}</p>
          }
          <!-- Space is a rate, so what is being paid for is said in words: the
               rest of this period now, the whole of it every month after. -->
          @if (o.kind === 'space' && o.until) {
            <p class="muted small mb-1">
              {{ i18n.t('The rest of this charging period, to %s. Then €%d a month.', day(o.until), o.monthly_eur!) }}
            </p>
          }
          <p class="muted small mb-3">{{ i18n.t('Prices without VAT.') }}</p>

          @for (e of errors(); track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }

          <!-- Look-only. No name attributes, so there is nothing to serialise even
               in principle, and no action: the submit is handled here and the
               request that follows carries the token alone. -->
          <form (submit)="pay($event)">
            <div class="mb-2">
              <label class="form-label" for="pay-number">{{ i18n.t('Card number') }}</label>
              <input id="pay-number" class="form-control" type="text" inputmode="numeric" autocomplete="off"
                     maxlength="19" placeholder="0000 0000 0000 0000" [value]="number()"
                     (input)="number.set(asTyped($event))">
            </div>
            <div class="mb-2">
              <label class="form-label" for="pay-holder">{{ i18n.t('Name on card') }}</label>
              <input id="pay-holder" class="form-control" type="text" autocomplete="off" maxlength="60"
                     [value]="holder()" (input)="holder.set(asTyped($event))">
            </div>
            <div class="pay-pair mb-3">
              <div>
                <label class="form-label" for="pay-expiry">{{ i18n.t('Expiry (MM/YY)') }}</label>
                <input id="pay-expiry" class="form-control" type="text" inputmode="numeric" autocomplete="off"
                       maxlength="5" placeholder="MM/YY" [value]="expiry()" (input)="expiry.set(asTyped($event))">
              </div>
              <div>
                <label class="form-label" for="pay-cvc">{{ i18n.t('CVC') }}</label>
                <input id="pay-cvc" class="form-control" type="text" inputmode="numeric" autocomplete="off"
                       maxlength="4" placeholder="000" [value]="cvc()" (input)="cvc.set(asTyped($event))">
              </div>
            </div>

            <p class="pay-note">
              @if (o.kind === 'plan') {
                {{ i18n.t('This is not a real payment page. VetPal has no card provider yet: no card is charged, and nothing you type in these boxes ever leaves your browser. Press Pay and your plan changes.') }}
              } @else if (o.kind === 'space') {
                {{ i18n.t('This is not a real payment page. VetPal has no card provider yet: no card is charged, and nothing you type in these boxes ever leaves your browser. Press Pay and the space is added to your account.') }}
              } @else {
                {{ i18n.t('This is not a real payment page. VetPal has no card provider yet: no card is charged, and nothing you type in these boxes ever leaves your browser. Press Pay and the SMS are added to your account.') }}
              }
            </p>
            <p class="muted small">
              @if (o.kind === 'plan') {
                {{ i18n.t('You can move plan again whenever you like, and every move starts a charging period of its own. Nothing of yours is ever deleted.') }}
              } @else if (o.kind === 'space') {
                {{ i18n.t('Space you take on can’t be given up here. Write to us and we will take it off for you.') }}
              } @else {
                {{ i18n.t('SMS you order can’t be given back here. Write to us and we will take them off for you.') }}
              }
            </p>

            <button class="btn btn-primary w-100" type="submit" [disabled]="busy()">
              {{ busy() ? i18n.t('Paying…') : i18n.t('Pay %s', euro(o.price_eur)) }}
            </button>
          </form>
          <p class="text-center mt-3 mb-0">
            <a href="#" (click)="cancel($event)">{{ i18n.t('Cancel and go back') }}</a>
          </p>
        } @else {
          <div class="pay-refused">
            <div class="alert alert-danger">{{ i18n.t('This payment can’t be completed.') }}</div>
            @for (e of errors(); track $index) { <p class="muted">{{ i18n.t(e) }}</p> }
            <button class="btn btn-primary w-100" type="button" (click)="backToSettings()">
              {{ i18n.t('Back to your settings') }}
            </button>
          </div>
        }
      </div>
    </div>
  `,
})
export class PayPage {
  protected i18n = inject(I18n);
  protected auth = inject(Auth);
  private api = inject(Api);
  private router = inject(Router);
  private route = inject(ActivatedRoute);
  private flash = inject(Flash);
  private params = toSignal(this.route.paramMap, { requireSync: true });
  protected token = computed(() => this.params().get('token') ?? '');

  protected order = signal<Order | null>(null);
  protected loading = signal(true);
  protected busy = signal(false);
  protected errors = signal<string[]>([]);

  /**
   * What was being paid for, kept apart from the order itself: the order is
   * dropped once it is paid or refused, and this is what still says which
   * card of the settings page to go back to.
   */
  private kind = signal<'sms' | 'space' | 'plan'>('sms');

  /** What is typed into the boxes. It stays here and is never sent anywhere. */
  protected number = signal('');
  protected holder = signal('');
  protected expiry = signal('');
  protected cvc = signal('');

  constructor() {
    void this.look();
  }

  /** What the payment is for — a read, so opening the page pays nothing. */
  private async look(): Promise<void> {
    try {
      const order = (await this.api.get<{ order: Order }>(`user/orders/${encodeURIComponent(this.token())}`)).order;
      this.kind.set(order.kind);
      this.order.set(order);
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.loading.set(false);
    }
  }

  protected asTyped(event: Event): string {
    return (event.target as HTMLInputElement).value;
  }

  /** An amount as the language writes it. */
  protected euro(eur: number): string {
    return money(eur, this.i18n.lang());
  }

  /** A plan by the name we sell it under — never translated (shared/plans.ts). */
  protected planName(plan: string): string {
    return PLAN_NAMES[plan] ?? plan;
  }

  /** A day as the language writes it, for the period the space is paid to. */
  protected day(iso: string): string {
    return new Date(iso + 'T00:00:00').toLocaleDateString(this.i18n.lang(),
      { day: 'numeric', month: 'short', year: 'numeric' });
  }

  protected async pay(event: Event): Promise<void> {
    event.preventDefault();
    if (this.busy()) {
      return;
    }
    const digits = this.number().replace(/\D/g, '');
    if (!digits || !this.holder().trim() || !this.expiry().trim() || !this.cvc().trim()) {
      this.errors.set(['Fill in the card details to go on.']);

      return;
    }
    if (digits.endsWith(DECLINED_ENDING)) {
      // Decided here and never sent: the order stays as it was, so Pay can be
      // pressed again with another number.
      this.errors.set(['The card was declined. In this stand-in any number ending in 0000 is declined and any other is accepted.']);

      return;
    }
    this.busy.set(true);
    this.errors.set([]);
    try {
      // The token and nothing else — not one of the boxes above. Asked for in
      // the background, so the app's loading screen never covers the page.
      const paid = await this.api.post<{ message: string }>(
        `user/orders/${encodeURIComponent(this.token())}/pay`, {}, undefined, true);
      // The plan is on the signed-in user's payload, so it has to be read again
      // before the app draws anything of it: nothing else would, until a reload.
      if (this.kind() === 'plan') {
        await this.auth.reread();
      }
      this.flash.next(paid.message);
      this.backToSettings();
    } catch (e) {
      this.errors.set(apiErrors(e));
      this.order.set(null); // spent, expired or gone: what is left to say is the error
    } finally {
      this.busy.set(false);
    }
  }

  protected async cancel(event: Event): Promise<void> {
    event.preventDefault();
    try {
      const gone = await this.api.delete<{ message: string }>(`user/orders/${encodeURIComponent(this.token())}`);
      this.flash.next(gone.message);
    } catch {
      // An order left behind expires by itself, so a refusal here must never
      // keep the clinic on this page.
    }
    this.backToSettings();
  }

  /**
   * Back to the card this was bought from, which reads what the clinic now has
   * as it opens. The three cards' ids are the three kinds, so the kind is the
   * fragment.
   */
  protected backToSettings(): void {
    void this.router.navigate(['/profile'], { fragment: this.kind() });
  }
}
