import { Component, inject, input, signal } from '@angular/core';
import { Router } from '@angular/router';
import { Api, BACKEND, apiErrors } from '../core/api';
import { Auth } from '../core/auth';
import { Dialog } from '../core/dialog';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { ClinicStorage, PLAN_NAMES, PlanOffer, planFeatures, planLosses } from './plans';
import { fileSize } from './sizes';

/**
 * The plans a clinic may move to, and leaving under them: one card each with
 * what it costs, the room it comes with, what it carries that the others don't
 * and what moving there would come to for this clinic's own files.
 *
 * One piece, both readers (SKILLS §3): the clinic's settings draw it under
 * «Plan», and the page a clinic whose subscription has run out is held at
 * draws the very same thing as the way back — it sees no settings page it
 * could wander to, so the two must not be able to drift apart.
 *
 * Picking a plan makes an order and goes to the page that order is paid at
 * (pages/pay-page.ts); only the payment writes it. Leaving is the one move
 * that is not bought, because nothing is paid for it (POST /user/cancel).
 */
@Component({
  selector: 'app-plan-cards',
  template: `
    @for (e of errors(); track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }

    <!-- The month's trial, above the plans and drawn only where the server
         offers one: a clinic may take it once, at the start of a subscription
         (App\Services\SubscriptionService::mayTrial). -->
    @if (trial(); as t) {
      <div class="plan-trial">
        <h3 class="h6">{{ i18n.t('Try VetPal free for a month') }}</h3>
        <p class="muted small mb-2">
          {{ i18n.t('Everything the Clinic plan carries, for nothing: %d GB for your files, and it ends by itself a month from the day you start it. One trial per clinic.', t.gb) }}
        </p>
        <ul class="plan-features">
          @for (f of features(t.plan); track f) { <li>{{ featureText(f) }}</li> }
        </ul>
        @if (t.blocks > storage().blocks) {
          <p class="muted small mb-1">
            {{ i18n.t('Your files need %d GB of extra space on it: €%d a month on top.',
                      (t.blocks - storage().blocks) * storage().block_gb,
                      (t.blocks - storage().blocks) * storage().block_price_eur) }}
          </p>
        } @else if (t.monthly_eur > 0) {
          <!-- The plan is free; space the clinic had already taken on is not,
               and goes on being charged through the trial. -->
          <p class="muted small mb-1">
            {{ i18n.t('The %d GB of extra space you have taken on goes on at €%d a month — the trial itself costs nothing.',
                      t.extra_gb, t.monthly_eur) }}
          </p>
        }
        <button type="button" class="btn btn-primary" [disabled]="busy()" (click)="startTrial(t)">
          {{ i18n.t('Start the trial') }}
        </button>
      </div>
    }

    @if (plans(); as list) {
      <div class="plan-cards mb-2">
        @for (p of list; track p.plan) {
          <div class="plan-card" [class.plan-current]="p.current">
            <div class="plan-head">
              <strong>{{ planName(p.plan) }}</strong>
              <span class="plan-price">€{{ p.price_eur }} <small class="muted">{{ i18n.t('a month') }}</small></span>
            </div>
            <p class="muted small mb-1">{{ i18n.t('%d GB for your files', p.gb) }}</p>
            <!-- Only what tells the plans apart (shared/plans.ts): everything
                 else VetPal does is in every one of them. -->
            <ul class="plan-features">
              @for (f of features(p.plan); track f) { <li>{{ featureText(f) }}</li> }
            </ul>
            @if (p.current) {
              <span class="tag">{{ i18n.t('Your plan') }}</span>
            } @else if (p.too_small) {
              <p class="muted small mb-0">{{ i18n.t('Your files need more room than this plan can be given here. Write to us.') }}</p>
            } @else {
              @if (p.blocks > storage().blocks) {
                <p class="muted small mb-1">
                  {{ i18n.t('Your files need %d GB of extra space on it: €%d a month on top.',
                            (p.blocks - storage().blocks) * storage().block_gb,
                            (p.blocks - storage().blocks) * storage().block_price_eur) }}
                </p>
              }
              <button type="button" class="btn btn-outline-primary" [disabled]="busy()" (click)="choosePlan(p)">
                {{ i18n.t('Move to %s', planName(p.plan)) }}
              </button>
            }
          </div>
        }
      </div>
    } @else {
      <p class="muted mb-0">{{ i18n.t('Loading…') }}</p>
    }

    <p class="muted small mb-0">
      {{ i18n.t('Prices without VAT.') }}
      {{ i18n.t('Choosing a plan opens the payment page: a new charging period starts today and you pay the whole of it there. The plan you are leaving is charged only for the days you used it.') }}
    </p>

    <!-- Leaving. While an ending is pending this is all there is to say: the
         day it comes, what is kept until when, and the way to keep the
         subscription instead. -->
    @if (onTrial()) {
      <div class="plan-leaving">
        <h3 class="h6">{{ i18n.t('Your trial ends on %s.', auth.user()!.ends_at!) }}</h3>
        <p class="muted small mb-0">{{ i18n.t('Choose a plan before then to go on without a break — everything you have entered stays.') }}</p>
      </div>
    } @else if (leaving()) {
      <div class="plan-leaving">
        <h3 class="h6">{{ i18n.t('Your subscription ends on %s.', auth.user()!.ends_at!) }}</h3>
        <p class="muted small mb-1">{{ i18n.t('You keep working until then and nothing more will be charged.') }}</p>
        <p class="muted small mb-2">
          {{ i18n.t('Your records and files are kept until %s and deleted after that, unless you come back on a plan.', auth.user()!.keeps_until!) }}
          <a [href]="exportUrl()" target="_blank" rel="noopener">{{ i18n.t('Download everything') }}</a>
        </p>
        <button type="button" class="btn btn-outline-primary" [disabled]="busy()" (click)="keep()">
          {{ i18n.t('Keep my subscription') }}
        </button>
      </div>
    } @else if (!auth.user()?.ended && !onTrial()) {
      <!-- Not for a clinic whose subscription has already run out: there is
           nothing left to end, and the cards above are the way back. -->
      <div class="plan-leaving">
        <h3 class="h6">{{ i18n.t('Leaving?') }}</h3>
        <p class="muted small mb-2">
          {{ i18n.t('Cancel the subscription and it ends on the last day of the charging period you have paid for — you keep working until then and nothing more is charged. Your records are kept for %d days after that and then deleted, so download everything before you go.', graceDays) }}
        </p>
        <button type="button" class="btn btn-outline-danger" [disabled]="busy()" (click)="cancel()">
          {{ i18n.t('Cancel the subscription') }}
        </button>
      </div>
    }
  `,
})
export class PlanCards {
  /** How full the clinic is: the blocks it is charged for are what a move is read against. */
  readonly storage = input.required<ClinicStorage>();

  protected i18n = inject(I18n);
  protected auth = inject(Auth);
  /** The three plans on offer (null while they are on their way). */
  protected plans = signal<PlanOffer[] | null>(null);
  /** The month's trial, where the clinic may still take one; null otherwise. */
  protected trial = signal<PlanOffer | null>(null);
  protected errors = signal<string[]>([]);
  protected busy = signal(false);
  /**
   * How long an ended clinic's records are kept (App\Services\SubscriptionService::GRACE_DAYS).
   * Said in two places here, and in neither of them as a number the browser
   * worked out: the server hands the day itself (`keeps_until`) wherever one is
   * shown, and this is only the length, for the sentence that has no day yet.
   */
  protected readonly graceDays = 60;

  private api = inject(Api);
  private dialog = inject(Dialog);
  private flash = inject(Flash);
  private router = inject(Router);
  private size = fileSize;

  constructor() {
    void this.load();
  }

  /** A plan by the name we sell it under — never translated (shared/plans.ts). */
  protected planName(plan: string): string {
    return PLAN_NAMES[plan] ?? plan;
  }

  /** What the plan says it includes, as far as it differs from the others. */
  protected features(plan: string): string[] {
    return planFeatures(plan);
  }

  /**
   * One of those lines in words. The strings live here, where they are drawn,
   * and not beside the codes in shared/plans.ts: written out in full inside a
   * call to i18n.t they are read by the test that holds the app's own strings to
   * the three dictionaries, and a line translated through a variable would
   * quietly stay English in Greek.
   */
  protected featureText(feature: string): string {
    if (feature === 'dicom') {
      return this.i18n.t('DICOM images (X-ray, ultrasound, CT, MRI) with the viewer in VetPal');
    }
    if (feature === 'stock') {
      return this.i18n.t('Materials and stock, batches with expiry dates, and the controlled-drugs register');
    }

    return this.i18n.t('Priority support and help moving your data over');
  }

  /**
   * Move to another plan. Nothing is changed here: it makes an order and goes
   * to the page that order is paid at, as picking a package of SMS and
   * dragging the space slider do.
   *
   * A move that gives something up asks first — the features the smaller plan
   * drops, the room it comes with, and the extra space the clinic's files
   * would have to be carried in — because unlike SMS and space this is the one
   * purchase that can take something away. A move that only adds goes straight
   * to the payment page, which is where the figures and the second thoughts
   * are.
   */
  protected async choosePlan(p: PlanOffer): Promise<void> {
    const s = this.storage();
    const now = this.auth.user()?.plan ?? '';
    const extra = Math.max(0, p.blocks - s.blocks);
    const details = planLosses(now, p.plan).map(f => this.featureText(f));
    if (p.gb < s.plan_gb) {
      details.push(this.i18n.t('The room the plan comes with: %d GB instead of %d GB.', p.gb, s.plan_gb));
    }
    if (details.length || extra) {
      const ok = await this.dialog.confirm({
        title: this.i18n.t('Move to %s?', this.planName(p.plan)),
        message: extra
          ? this.i18n.t('Your files take %s, and %s comes with %d GB. The move takes on %d GB of extra space to hold them, €%d a month on top of the plan. Nothing of yours is deleted.',
            this.size(s.used), this.planName(p.plan), p.gb, extra * s.block_gb, extra * s.block_price_eur)
          : this.i18n.t('A new charging period starts today. The plan you are leaving is charged only for the days you used it, and nothing of yours is deleted.'),
        details,
        detailsTitle: this.i18n.t('You give up:'),
        confirm: this.i18n.t('Continue'),
        danger: true,
      });
      if (!ok) {
        return;
      }
    }
    await this.order(p.plan);
  }

  /**
   * Whether an ending is pending: the clinic works on, and the day is told.
   * A trial's own end is not one — it is how long the trial is, and there is
   * nothing to take back (App\Services\SubscriptionService::keep refuses it).
   */
  protected leaving(): boolean {
    const user = this.auth.user();

    return !!user && !!user.ends_at && !user.ended && user.plan !== 'trial';
  }

  /** Whether the clinic is in its trial month, which ends on a day it is told. */
  protected onTrial(): boolean {
    const user = this.auth.user();

    return !!user && user.plan === 'trial' && !!user.ends_at && !user.ended;
  }

  /**
   * Start the trial. It always asks, because a clinic has one and only one:
   * the question says what it carries, when it ends and that it cannot be had
   * twice. Then the cards are read again — the trial is gone from them and
   * the plan it is on has changed.
   */
  protected async startTrial(t: PlanOffer): Promise<void> {
    const ok = await this.dialog.confirm({
      title: this.i18n.t('Start the trial?'),
      message: this.i18n.t('A month of everything the Clinic plan carries, for nothing. It ends by itself and nothing is charged — you choose a plan when you want to go on.'),
      details: [
        this.i18n.t('%d GB for your files.', t.gb),
        this.i18n.t('A clinic can take the trial once, so this is it.'),
        this.i18n.t('Everything you enter during it is yours and stays if you take a plan.'),
      ],
      detailsTitle: this.i18n.t('Worth knowing:'),
      confirm: this.i18n.t('Start the trial'),
    });
    if (!ok) {
      return;
    }
    await this.tell(() => this.api.post<{ message: string }>('user/trial', {}));
    await this.load();
  }

  /**
   * Everything of the clinic's, in a file it keeps: the export the import page
   * already offers (pages/import-page.ts). It is on the dialog and on the
   * banner because after the end there is no door to it — the clinic
   * downloads while it is still working.
   */
  protected exportUrl(): string {
    return `${BACKEND}/api/export?lang=${this.i18n.lang()}`;
  }

  /**
   * End the subscription. It always asks, and the question carries the three
   * things that are not obvious: the day it ends, that the days already paid
   * for are kept, and that the records go after the grace period — with the
   * download beside it, since that door closes with the subscription.
   */
  protected async cancel(): Promise<void> {
    const ok = await this.dialog.confirm({
      title: this.i18n.t('Cancel the subscription?'),
      message: this.i18n.t('It ends on the last day of the charging period you have paid for. You keep working until then, and nothing more is charged after it.'),
      details: [
        this.i18n.t('Your records and files are kept for %d days after it ends, and deleted after that.', this.graceDays),
        this.i18n.t('Download everything you want to keep before the last day — there is no way to it afterwards but coming back on a plan.'),
        this.i18n.t('The SMS you have left are not refunded.'),
        this.i18n.t('You can take this back any day until it ends.'),
      ],
      detailsTitle: this.i18n.t('Before you go:'),
      confirm: this.i18n.t('Cancel the subscription'),
      danger: true,
    });
    if (!ok) {
      return;
    }
    await this.tell(() => this.api.post<{ message: string }>('user/cancel', {}));
  }

  /** Take it back, which is one press and no questions: it keeps what it has. */
  protected async keep(): Promise<void> {
    await this.tell(() => this.api.delete<{ message: string }>('user/cancel'));
  }

  /**
   * Either half of leaving: the server answers where the subscription stands,
   * the signed-in user is read again — the day is on that payload, and the bar
   * and the guard are drawn from it — and the message is said in the flash bar.
   */
  private async tell(work: () => Promise<{ message: string }>): Promise<void> {
    this.busy.set(true);
    this.errors.set([]);
    try {
      const done = await work();
      await this.auth.reread();
      this.flash.next(done.message);
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.busy.set(false);
    }
  }

  /**
   * The order itself: the plan's name and nothing else — the blocks it may need
   * are the server's to measure, off the clinic's own files.
   */
  private async order(plan: string): Promise<void> {
    this.busy.set(true);
    this.errors.set([]);
    try {
      const picked = await this.api.post<{ order: { token: string } }>('user/plan', { plan });
      await this.router.navigate(['/pay', picked.order.token]);
    } catch (e) {
      // Read here — the plan it is already on, or more room than it may take on
      // — since there is no payment page to read it on yet.
      this.errors.set(apiErrors(e));
    } finally {
      this.busy.set(false);
    }
  }

  protected async load(): Promise<void> {
    try {
      const answer = await this.api.get<{ plans: PlanOffer[]; trial: PlanOffer | null }>('user/plans');
      this.plans.set(answer.plans);
      this.trial.set(answer.trial);
    } catch (e) {
      this.plans.set([]);
      this.errors.set(apiErrors(e));
    }
  }
}
