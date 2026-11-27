import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api, apiErrors } from '../../core/api';
import { Auth } from '../../core/auth';
import { Dialog } from '../../core/dialog';
import { Bill, BillTable } from '../../shared/bill-table';
import { PLAN_NAMES } from '../../shared/plans';
import { Section } from '../../shared/section';
import { fileSize, gigabytes } from '../../shared/sizes';
import { Account, AccountEvent, AdminApi } from './admin-api';

/** What a line of the log is about, in the words the panel uses for it. */
const KINDS: Partial<Record<string, string>> = {
  plan: 'Plan', space: 'Charged space', allowance: 'Allowance', sms: 'SMS', end: 'Subscription',
};

/**
 * /admin/accounts/:id — one clinic, and everything we hold about it.
 *
 * This is where the eight controls that used to be crammed into a row of the
 * accounts table live: the space it is allowed, the blocks it is charged for,
 * the SMS we give it and the note we keep. Each of them is a decision about
 * somebody's money, and each now has the room to be read before it is moved.
 *
 * The parts fold, as a record's card does (shared/section.ts) — open here,
 * because an account is opened to work on it and there are only a handful.
 * Written in English, like every page under pages/admin/.
 */
@Component({
  selector: 'app-admin-account',
  imports: [RouterLink, BillTable, Section],
  template: `
    <p class="mb-2"><a routerLink="/admin/accounts">‹ All accounts</a></p>

    @for (e of errors(); track $index) { <div class="alert alert-danger">{{ e }}</div> }

    @if (account(); as a) {
      <div class="admin-account-head">
        <h2 class="h4 mb-1">
          {{ a.name }}
          @if (a.is_admin) { <span class="badge text-bg-dark">Administrator</span> }
          @if (!a.active) { <span class="badge text-bg-secondary">Deactivated</span> }
          @if (a.ended) { <span class="badge text-bg-danger">Ended</span> }
          @else if (a.ends_at) { <span class="badge text-bg-warning">Ending {{ a.ends_at }}</span> }
        </h2>
        <p class="muted mb-0">
          {{ a.email }} · {{ planName(a.plan) }} · €{{ a.monthly_rate_eur }} a month ·
          since {{ a.created_at.slice(0, 10) }} · last here {{ a.last_active ?? 'never' }}
        </p>
      </div>

      <!-- What the account is: its plan, whether it may sign in, and an ending
           we can take back for a clinic that asks us to. -->
      <app-section heading="Plan and access" [open]="true">
        <div class="admin-grid">
          <label class="admin-field">
            <span>Plan</span>
            <select class="form-select form-select-sm" [value]="a.plan" [disabled]="busy() || a.is_admin"
                    [title]="a.is_admin ? 'An administrator stays on the trial plan.' : ''"
                    (change)="change({ plan: $any($event.target).value })">
              @for (p of plansFor(a); track p) { <option [value]="p" [selected]="p === a.plan">{{ planName(p) }}</option> }
            </select>
            @if (a.is_admin) { <small class="muted">We run VetPal rather than subscribe to it.</small> }
            @else if (!a.can_trial && a.plan !== 'trial') { <small class="muted">The trial is spent: it is only for the start of a subscription.</small> }
          </label>

          <div class="admin-field">
            <span>May sign in</span>
            <div class="form-check form-switch">
              <input class="form-check-input" type="checkbox" role="switch" id="account-active"
                     [checked]="a.active" [disabled]="busy() || a.id === auth.user()?.id"
                     (change)="change({ active: $any($event.target).checked })">
              <label class="form-check-label small muted" for="account-active">Active</label>
            </div>
            <small class="muted">A deactivated account is signed out at once, everyone in it. Its records are kept.</small>
          </div>

          <div class="admin-field">
            <span>Subscription</span>
            @if (a.ends_at) {
              <p class="mb-1 small">{{ a.ended ? 'Ended on' : 'Ends on' }} <strong>{{ a.ends_at }}</strong></p>
              <button type="button" class="btn btn-sm btn-outline-secondary" [disabled]="busy()"
                      (click)="keepSubscription(a)">Take the ending back</button>
              <small class="muted">Only ever taken back: an end is the clinic’s own, worked out from the period it has paid for.</small>
            } @else {
              <p class="mb-0 small muted">Running; nothing to end.</p>
            }
            @if (a.period_until && !a.ends_at) {
              <p class="mb-0 small">This period ends on <strong>{{ a.period_until }}</strong></p>
            }
          </div>
        </div>
      </app-section>

      <!-- The space it may use, charged for nothing. -->
      <app-section heading="Space" [open]="true">
        <p class="mb-1">
          <strong>{{ size(a.storage_bytes) }}</strong> of {{ gb(a.storage_limit) }} GB used
          @if (a.storage_limit_own) { <span class="muted">· its own allowance</span> }
          @else { <span class="muted">· what {{ planName(a.plan) }} comes with</span> }
        </p>
        <div class="progress mb-2" role="progressbar" [attr.aria-valuenow]="percent(a)" aria-valuemin="0" aria-valuemax="100"
             aria-label="Space used">
          <div class="progress-bar" [class.bg-warning]="percent(a) >= 80 && percent(a) < 100"
               [class.bg-danger]="percent(a) >= 100" [style.width.%]="percent(a)"></div>
        </div>
        <!-- The same slider the clinic has, but free to go down: a clinic never
             reduces space it bought, an administrator does it here. -->
        <input class="form-range" type="range" min="0" [max]="sliderMax(a)" [step]="admin.bootstrap().block_gb"
               [value]="gb(a.storage_limit)" [disabled]="busy()" aria-label="Space in GB"
               (change)="setSpace($any($event.target).value)">
        <div class="input-group input-group-sm admin-narrow">
          <input type="number" class="form-control" min="0" step="0.01" [max]="admin.bootstrap().max_storage_gb"
                 [value]="gb(a.storage_limit)" [class.fw-bold]="a.storage_limit_own" [disabled]="busy()"
                 aria-label="Space in GB" (change)="setSpace($any($event.target).value)">
          <span class="input-group-text">GB</span>
          <button type="button" class="btn btn-outline-secondary" [disabled]="busy() || !a.storage_limit_own"
                  (click)="setSpace('')">Back to the plan’s</button>
        </div>
        <small class="muted">Given for nothing, and it stays with the account through a change of plan.
          0 leaves no room for new files; everything it already has stays readable.</small>
      </app-section>

      <!-- What it pays: the plan, plus whole blocks of space above it. -->
      <app-section heading="Monthly rate" [open]="true">
        <p class="admin-rate mb-1">€{{ a.monthly_rate_eur }}
          <span class="admin-meta muted">plan €{{ a.plan_price_eur }} + space €{{ a.space_price_eur }}, without VAT</span>
        </p>
        <p class="muted small mb-2">
          It buys {{ a.plan_gb + a.bought_gb }} GB ({{ a.plan_gb }} with the plan + {{ a.bought_gb }} bought),
          at €{{ admin.bootstrap().block_price_eur }} a block of {{ admin.bootstrap().block_gb }} GB.
        </p>
        <input class="form-range" type="range" min="0" [max]="blocksMax(a)" step="1"
               [value]="a.paid_blocks" [disabled]="busy()" aria-label="Blocks charged for"
               (change)="setBlocks($any($event.target).value)">
        <div class="input-group input-group-sm admin-narrow">
          <input type="number" class="form-control" min="0" step="1" [max]="admin.bootstrap().max_paid_blocks"
                 [value]="a.paid_blocks" [class.fw-bold]="a.paid_blocks > 0" [disabled]="busy()"
                 aria-label="Blocks charged for" (change)="setBlocks($any($event.target).value)">
          <span class="input-group-text">× {{ admin.bootstrap().block_gb }} GB</span>
        </div>
        <small class="muted">Charging for more gives it the room it pays for. Charging for less only stops the
          charge — room is taken back with the allowance above.</small>
      </app-section>

      <!-- SMS: a package is paid for once and never expires (plans.txt). -->
      <app-section heading="SMS" [open]="true">
        <p class="mb-1"><strong>{{ a.sms_left }}</strong> left to send
          <span class="admin-meta muted">· {{ a.sms_used }} sent · {{ a.sms_credits }} given</span></p>
        <div class="btn-group btn-group-sm mb-2" role="group" aria-label="Give SMS">
          @for (p of admin.bootstrap().sms_packages; track p.sms) {
            <button type="button" class="btn btn-outline-secondary" [disabled]="busy()"
                    [title]="'Give it ' + p.sms + ' SMS (€' + p.price_eur + ')'"
                    (click)="addSms(p.sms)">+{{ p.sms }}</button>
          }
        </div>
        <div class="input-group input-group-sm admin-narrow">
          <input #smsBox type="number" class="form-control" step="1" [min]="-admin.bootstrap().max_sms"
                 [max]="admin.bootstrap().max_sms" [disabled]="busy()" placeholder="± SMS" aria-label="SMS to give or take back">
          <button type="button" class="btn btn-outline-secondary" [disabled]="busy()"
                  (click)="addSms(smsBox.value); smsBox.value = ''">Add</button>
        </div>
        <small class="muted">What we give is a gift and is never invoiced; what the clinic buys itself is.
          What it has sent is only ever counted forward and is never set here.</small>
      </app-section>

      <!-- The colleagues invited into this clinic: logins of it, holding nothing of their own. -->
      <app-section heading="People" [count]="a.people.length + 1">
        <ul class="admin-people-list">
          <li><strong>{{ a.name }}</strong> <span class="muted">{{ a.email }} · the account holder</span></li>
          @for (p of a.people; track p.id) {
            <li>{{ p.name }} <span class="muted">{{ p.email }} · joined {{ p.joined_at.slice(0, 10) }}</span></li>
          }
        </ul>
        <small class="muted">They sign in to this clinic and work in its records, but reach none of its money.</small>
      </app-section>

      <app-section heading="Our note">
        <textarea class="form-control admin-notes" rows="4" [value]="a.notes ?? ''" [disabled]="busy()"
                  [attr.maxlength]="admin.bootstrap().max_notes" placeholder="Only we see this" aria-label="Our note"
                  (change)="change({ notes: $any($event.target).value })"></textarea>
        <small class="muted">The clinic never sees it.</small>
      </app-section>

      @if (!a.is_admin) {
        <app-section heading="Charging periods" [count]="bills()?.length ?? null">
          @if (bills(); as rows) {
            <app-bill-table [months]="rows" [next]="next()" />
          } @else {
            <p class="muted mb-0">Loading…</p>
          }
        </app-section>
      }

      <app-section heading="Plan, space and SMS log" [count]="log()?.length ?? null">
        @if (log(); as rows) {
          <div class="data-table table-responsive">
            <table class="table table-sm align-middle mb-0">
              <thead>
                <tr>
                  <th>When</th><th>What</th><th>Change</th><th class="text-end">Monthly rate</th><th>By</th>
                </tr>
              </thead>
              <tbody>
                @for (e of rows; track e.id) {
                  <tr>
                    <td class="text-nowrap">{{ e.at }}</td>
                    <td>{{ kinds[e.kind] ?? e.kind }}</td>
                    <td class="text-nowrap">{{ changeText(e) }}</td>
                    <td class="text-end text-nowrap">€{{ e.monthly_rate_eur }}</td>
                    <td>{{ e.by_self ? 'The clinic itself' : (e.by || '—') }}</td>
                  </tr>
                } @empty {
                  <tr><td colspan="5" class="muted">Nothing has changed yet.</td></tr>
                }
              </tbody>
            </table>
          </div>
          <small class="muted">Append-only: it is what happened, and the bills are reconstructed from it.</small>
        } @else {
          <p class="muted mb-0">Loading…</p>
        }
      </app-section>

      @if (!a.is_admin && a.id !== auth.user()?.id) {
        <app-section heading="Support" [open]="true">
          <button type="button" class="btn btn-sm btn-outline-primary" [disabled]="busy() || !a.active"
                  (click)="impersonate(a)">Log in as this account</button>
          @if (!a.active) { <small class="muted">Activate it first.</small> }
          @else { <small class="muted">You will see and change its records, as the account does, until you return here.</small> }
        </app-section>
      }
    } @else {
      <p class="muted">Loading…</p>
    }
  `,
})
export class AdminAccount {
  protected admin = inject(AdminApi);
  protected auth = inject(Auth);
  private api = inject(Api);
  private dialog = inject(Dialog);
  private router = inject(Router);
  private route = inject(ActivatedRoute);

  protected readonly kinds = KINDS;

  private params = toSignal(this.route.paramMap, { requireSync: true });
  protected id = computed(() => Number(this.params().get('id') ?? 0));

  protected account = signal<Account | null>(null);
  protected log = signal<AccountEvent[] | null>(null);
  protected bills = signal<Bill[] | null>(null);
  protected next = signal<Bill | null>(null);
  protected busy = signal(false);
  protected errors = signal<string[]>([]);

  constructor() {
    effect(() => {
      const id = this.id();
      untracked(() => this.load(id));
    });
  }

  private async load(id: number): Promise<void> {
    this.account.set(null);
    this.log.set(null);
    this.bills.set(null);
    this.errors.set([]);
    try {
      const account = await this.admin.account(id);
      this.account.set(account);
      // The log and the periods are the account's history and are read beside
      // it rather than with it: each is a reconstruction of its own.
      void this.admin.log(id).then(rows => this.log.set(rows)).catch(() => this.log.set([]));
      if (!account.is_admin) {
        void this.api.get<{ data: Bill[]; next: Bill | null }>(`admin/accounts/${id}/bills`)
          .then(r => { this.bills.set(r.data); this.next.set(r.next); })
          .catch(() => this.bills.set([]));
      }
    } catch (e) {
      this.errors.set(apiErrors(e));
    }
  }

  protected async change(values: Record<string, unknown>): Promise<void> {
    const id = this.account()?.id;
    if (id === undefined) return;
    this.busy.set(true);
    this.errors.set([]);
    try {
      this.account.set(await this.admin.change(id, values));
      // Every one of these writes a line in the account's log, and most of them
      // move its rate, so both are read again.
      void this.admin.log(id).then(rows => this.log.set(rows)).catch(() => undefined);
    } catch (e) {
      this.errors.set(apiErrors(e));
      this.account.update(a => (a ? { ...a } : a)); // put the control back as it was
    } finally {
      this.busy.set(false);
    }
  }

  /** The space the account may use, in GB; emptied, it gets its plan's own space back. */
  protected setSpace(value: string): void {
    const gb = value.trim();
    void this.change({ storage_limit: gb === '' ? null : Number(gb) });
  }

  /**
   * The space it is charged for, in blocks above its plan. An emptied field is
   * nothing to charge rather than 0 blocks, so it is left alone — only a number
   * ever moves a rate.
   */
  protected setBlocks(value: string): void {
    const blocks = value.trim();
    if (blocks !== '') {
      void this.change({ paid_blocks: Number(blocks) });
    }
  }

  /**
   * That many more SMS to send, or a negative number to take some back. Not a
   * total: the server counts it onto what the account has, in the row itself.
   */
  protected addSms(sms: string | number): void {
    const count = typeof sms === 'number' ? sms : Number(sms.trim());
    if (Number.isInteger(count) && count !== 0) {
      void this.change({ add_sms: count });
    }
  }

  /** Take back an ending for a clinic that has asked us to; never set one. */
  protected async keepSubscription(a: Account): Promise<void> {
    const ok = await this.dialog.confirm({
      title: `Take back the ending of «${a.name}»?`,
      message: `Its subscription is set to end on ${a.ends_at}.`,
      details: ['It goes on working, and the months it would have been gone are billed to nobody.'],
      confirm: 'Take the ending back',
    });
    if (ok) {
      void this.change({ ends_at: null });
    }
  }

  protected async impersonate(a: Account): Promise<void> {
    const ok = await this.dialog.confirm({
      title: `Log in as the account «${a.name}»?`,
      details: ['You will see and change its records, as the account does, until you return to administration.'],
      confirm: 'Log in as account',
    });
    if (!ok) return;
    this.busy.set(true);
    this.errors.set([]);
    try {
      await this.auth.impersonate(a.id);
      await this.router.navigate(['/']);
    } catch (e) {
      this.errors.set(apiErrors(e));
      this.busy.set(false);
    }
  }

  /**
   * How a line of the log reads: what it was, what it became. A plan by its
   * name, charged space by the GB its blocks come to, an allowance by its GB
   * (empty: the plan's), SMS by the running total — with what the package cost
   * only where the clinic bought it itself, since what we gave is a gift and is
   * never invoiced (the server bills by the same test).
   */
  protected changeText(e: AccountEvent): string {
    if (e.kind === 'sms') {
      const [from, to] = [Number(e.from ?? 0), Number(e.to ?? 0)];
      const price = e.by_self ? this.admin.bootstrap().sms_packages.find(p => p.sms === to - from)?.price_eur : undefined;
      return `${from} → ${to} SMS` + (price !== undefined ? ` · €${price}` : '');
    }
    if (e.kind === 'end') {
      return e.to === null ? `ending ${e.from} taken back` : `ending ${e.to}`;
    }
    const side = (v: string | null) => {
      if (e.kind === 'plan') {
        return PLAN_NAMES[v ?? ''] ?? v ?? '—';
      }
      if (v === null) {
        return 'the plan’s space';
      }
      return `${e.kind === 'space' ? Number(v) * this.admin.bootstrap().block_gb : Number(v)} GB`;
    };

    return `${side(e.from)} → ${side(e.to)}`;
  }

  protected plansFor(a: Account): string[] {
    return a.is_admin ? ['trial'] : this.admin.bootstrap().plans.filter(p => p !== 'trial' || a.can_trial || a.plan === 'trial');
  }

  protected planName(plan: string): string {
    return PLAN_NAMES[plan] ?? plan;
  }

  /**
   * How far the allowance slider goes: as far as the clinic's own does, or its
   * allowance when an administrator has already typed a bigger one.
   */
  protected sliderMax(a: Account): number {
    const b = this.admin.bootstrap();

    return Math.max(this.gb(a.storage_limit), a.plan_gb + b.block_gb * b.self_serve_blocks);
  }

  /** How far the charged-space slider goes: as many blocks as a clinic may add itself, or what it already pays for. */
  protected blocksMax(a: Account): number {
    const b = this.admin.bootstrap();

    return Math.min(b.max_paid_blocks, Math.max(a.paid_blocks, b.self_serve_blocks));
  }

  protected percent(a: Account): number {
    return a.storage_limit > 0 ? Math.min(100, Math.round((a.storage_bytes / a.storage_limit) * 100)) : 100;
  }

  protected gb = gigabytes;
  protected size = fileSize;
}
