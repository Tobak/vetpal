import { Component, HostListener, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { Auth } from '../core/auth';
import { Dialog } from '../core/dialog';
import { I18n } from '../core/i18n';
import { Maintenance } from '../core/maintenance';
import { Bill, BillTable } from '../shared/bill-table';
import { PLAN_NAMES } from '../shared/plans';
import { fileSize, gigabytes } from '../shared/sizes';

interface Account {
  id: number; name: string; email: string; plan: string; active: boolean; is_admin: boolean; created_at: string;
  owners: number; patients: number; appointments: number; storage_bytes: number; unread_messages: number; last_active: string | null;
  /** Bytes it may use, and whether that is its own allowance rather than its plan's. */
  storage_limit: number; storage_limit_own: boolean;
  /** What it comes to a month without VAT: its plan, its extra space, and the two together. */
  plan_price_eur: number; space_price_eur: number; monthly_rate_eur: number;
  /** The space that rate buys, in GB: the plan's own plus the blocks the clinic bought. */
  plan_gb: number; bought_gb: number; paid_blocks: number;
  /** SMS, outside the plan: given to it, sent by it, and what that leaves it. The clinic only sees the last. */
  sms_credits: number; sms_used: number; sms_left: number;
  /** Whether it may still be put on a trial: only at the start of a subscription. */
  can_trial: boolean;
  /** What we want to remember about this account; the clinic never sees it. */
  notes: string | null;
  /**
   * The colleagues invited into this clinic. They are logins of it, with no
   * records, plan or space of their own, so they get no row of their own in
   * this table and are named on the clinic's instead.
   */
  people: { id: number; name: string; email: string; joined_at: string }[];
}
interface Message {
  id: number; source: 'app' | 'landing'; category: string | null; name: string | null; email: string | null; phone: string | null;
  message: string; page: string | null; user_agent: string | null; app_version: string | null;
  status: 'unread' | 'read' | 'answered'; reply: string | null; replied_at: string | null; created_at: string;
  account_name: string | null; account_email: string | null; account_plan: string | null;
}
/** One of the packages of SMS we sell (plans.txt). */
interface SmsPackage { sms: number; price_eur: number }

/** One line of an account's log: what changed, and what it came to a month afterwards. */
interface AccountEvent {
  id: number; kind: string; from: string | null; to: string | null;
  monthly_rate_eur: number; by: string | null; by_self: boolean; at: string;
}
type Tab = 'accounts' | 'app' | 'landing';
const STATUSES = ['unread', 'read', 'answered'] as const;
const CATEGORIES: Partial<Record<string, string>> = { suggestion: 'Suggestion', problem: 'Problem', question: 'Question', account: 'Account / payment', other: 'Other' };

/**
 * /admin — for administrators: every account with its plan (changed here)
 * and whether it may sign in, and the messages people sent — from the app
 * and from the landing page's contact form — unread, read or answered.
 * An answer to an app message shows to that account under Help & feedback.
 */
@Component({
  selector: 'app-admin-page',
  imports: [BillTable],
  template: `
    <h1 class="h3">{{ i18n.t('Administration') }}</h1>

    <!-- Closes the site to everyone but administrators; they keep working, so this can be undone. -->
    <div class="card card-body py-2 mb-3">
      <div class="form-check form-switch mb-0">
        <input class="form-check-input" type="checkbox" role="switch" id="maintenance-switch"
               [checked]="maintenance.on() === true" [disabled]="switching()"
               (change)="setMaintenance($any($event.target).checked)">
        <label class="form-check-label" for="maintenance-switch">
          <strong>{{ i18n.t('Maintenance') }}</strong>
          <span class="muted ms-2">{{ maintenance.on() === true ? i18n.t('The site is closed to everyone but administrators.') : i18n.t('The site is open.') }}</span>
        </label>
      </div>
    </div>
    <ul class="nav nav-tabs mb-3">
      <li class="nav-item"><a class="nav-link" href="#" [class.active]="tab() === 'accounts'" (click)="$event.preventDefault(); go('accounts')">{{ i18n.t('Accounts') }}</a></li>
      <li class="nav-item">
        <a class="nav-link" href="#" [class.active]="tab() === 'app'" (click)="$event.preventDefault(); go('app')">
          {{ i18n.t('App messages') }} @if (unread().app) { <span class="badge text-bg-danger">{{ unread().app }}</span> }
        </a>
      </li>
      <li class="nav-item">
        <a class="nav-link" href="#" [class.active]="tab() === 'landing'" (click)="$event.preventDefault(); go('landing')">
          {{ i18n.t('Landing page messages') }} @if (unread().landing) { <span class="badge text-bg-danger">{{ unread().landing }}</span> }
        </a>
      </li>
    </ul>

    @for (e of errors(); track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }

    @if (tab() === 'accounts') {
      <!-- One row per account, in as few columns as the work needs: what it is
           (name, plan), how big it is (three counts in one narrow column), and the
           three things we set for it (space, rate, SMS), which get the room. -->
      <div class="data-table table-responsive">
        <table class="table table-sm table-hover admin-accounts">
          <thead>
            <tr>
              <th class="c-account">{{ i18n.t('Account') }}</th>
              <th class="c-plan">{{ i18n.t('Plan') }}</th>
              <th class="c-counts text-end">{{ i18n.t('Records') }}</th>
              <th class="c-space d-none d-lg-table-cell">{{ i18n.t('Space') }}</th>
              <th class="c-rate d-none d-lg-table-cell">{{ i18n.t('Monthly rate') }}</th>
              <th class="c-sms d-none d-lg-table-cell">SMS</th>
              <th class="c-notes d-none d-xl-table-cell">{{ i18n.t('Notes') }}</th>
              <th class="c-when d-none d-md-table-cell">{{ i18n.t('Last active') }}</th>
            </tr>
          </thead>
          <tbody>
            @for (a of accounts(); track a.id) {
              <tr [class.text-muted]="!a.active">
                <td class="c-account">
                  <strong>{{ a.name }}</strong>
                  @if (a.is_admin) { <span class="badge text-bg-dark ms-1">{{ i18n.t('Administrator') }}</span> }
                  @if (a.unread_messages) { <span class="badge text-bg-danger ms-1" [title]="i18n.t('Unread messages')">✉ {{ a.unread_messages }}</span> }
                  <div class="small muted">{{ a.email }}</div>
                  <!-- Who else works in this clinic: logins of it, not accounts of their own. -->
                  @if (a.people.length) {
                    <div class="small muted admin-people" [title]="i18n.t('They can sign in to this clinic too')">
                      {{ i18n.t('With %d more:', a.people.length) }}
                      @for (p of a.people; track p.id) {
                        <span class="tag">{{ p.name }}<span class="muted"> · {{ p.email }}</span></span>
                      }
                    </div>
                  }
                  <div class="d-flex flex-wrap gap-1 mt-1">
                    <!-- Open the account to support it ("log in as"); not an administrator or oneself, and only while active. -->
                    @if (!a.is_admin && a.id !== auth.user()?.id) {
                      <button type="button" class="btn btn-sm btn-outline-primary" [disabled]="busy() === a.id || !a.active"
                              (click)="impersonate(a)">{{ i18n.t('Log in as') }}</button>
                    }
                    <!-- What was done to its plan and its space, over the page. -->
                    <button type="button" class="btn btn-sm btn-outline-secondary" (click)="openLog(a)">{{ i18n.t('Log') }}</button>
                    <!-- What its periods come to, over the page: the clinic's own figures.
                         An account of ours is not charged, so it has none. -->
                    @if (!a.is_admin) {
                      <button type="button" class="btn btn-sm btn-outline-secondary" (click)="openBills(a)">{{ i18n.t('Bills') }}</button>
                    }
                  </div>
                </td>
                <!-- What the account is: its plan, and whether it may sign in at all. An
                     administrator stays on the trial; a clinic is only offered one while it
                     is at the start of its subscription (App\Services\AccountService). -->
                <td class="c-plan">
                  <select class="form-select form-select-sm" [value]="a.plan" [disabled]="busy() === a.id || a.is_admin"
                          [title]="a.is_admin ? i18n.t('An administrator stays on the trial plan.') : ''"
                          [attr.aria-label]="i18n.t('Plan') + ' ' + a.email"
                          (change)="updateAccount(a, { plan: $any($event.target).value })">
                    @for (p of plansFor(a); track p) { <option [value]="p" [selected]="p === a.plan">{{ planName(p) }}</option> }
                  </select>
                  <div class="form-check form-switch mt-2 mb-0">
                    <input class="form-check-input" type="checkbox" role="switch" [id]="'active-' + a.id"
                           [checked]="a.active" [disabled]="busy() === a.id || a.id === auth.user()?.id"
                           [attr.aria-label]="i18n.t('Active') + ' ' + a.email" (change)="updateAccount(a, { active: $any($event.target).checked })">
                    <label class="form-check-label small muted" [attr.for]="'active-' + a.id">{{ i18n.t('Active') }}</label>
                  </div>
                </td>
                <!-- How big the clinic is: three numbers that need no room of their own. -->
                <td class="c-counts">
                  <dl class="admin-counts">
                    <dt>{{ a.owners }}</dt><dd>{{ i18n.t('Owners') }}</dd>
                    <dt>{{ a.patients }}</dt><dd>{{ i18n.t('Patients') }}</dd>
                    <dt>{{ a.appointments }}</dt><dd>{{ i18n.t('Appointments') }}</dd>
                  </dl>
                </td>
                <td class="c-space d-none d-lg-table-cell">
                  <div class="small">{{ size(a.storage_bytes) }} / {{ gb(a.storage_limit) }} GB</div>
                  <div class="progress mb-1" style="height: .35rem" role="progressbar" [attr.aria-valuenow]="percent(a)"
                       aria-valuemin="0" aria-valuemax="100" [attr.aria-label]="i18n.t('Space') + ' ' + a.email">
                    <div class="progress-bar" [class.bg-warning]="percent(a) >= 80 && percent(a) < 100"
                         [class.bg-danger]="percent(a) >= 100" [style.width.%]="percent(a)"></div>
                  </div>
                  <!-- The same slider the clinic has, but free to go down: a clinic
                       never reduces space it bought, an administrator does it here. -->
                  <input class="form-range" type="range" min="0" [max]="sliderMax(a)" [step]="blockGb()"
                         [value]="gb(a.storage_limit)" [disabled]="busy() === a.id"
                         [attr.aria-label]="i18n.t('Space') + ' ' + a.email"
                         (change)="setSpace(a, $any($event.target).value)">
                  <!-- Its own allowance in GB; 0 leaves no room for new files, emptied it goes back to the plan's. -->
                  <div class="input-group input-group-sm">
                    <input type="number" class="form-control" min="0" step="0.01" [max]="maxStorageGb()" [value]="gb(a.storage_limit)"
                           [class.fw-bold]="a.storage_limit_own" [disabled]="busy() === a.id"
                           [title]="i18n.t('Space in GB. Empty: the space the plan comes with (%d GB).', planStorageGb()[a.plan] ?? 0)"
                           [attr.aria-label]="i18n.t('Space') + ' (GB) ' + a.email"
                           (change)="setSpace(a, $any($event.target).value)">
                    <span class="input-group-text">GB</span>
                  </div>
                </td>
                <!-- Plan plus the space above it, from plans.txt; without VAT. -->
                <td class="c-rate d-none d-lg-table-cell">
                  <div class="admin-rate">€{{ a.monthly_rate_eur }}</div>
                  <div class="admin-meta muted">{{ i18n.t('plan €%d + space €%d', a.plan_price_eur, a.space_price_eur) }}</div>
                  <!-- The space bought, which the allowance beside it does not change. -->
                  <div class="admin-meta muted">{{ i18n.t('for %d GB (%d + %d bought)', a.plan_gb + a.bought_gb, a.plan_gb, a.bought_gb) }}</div>
                  <!-- The space the account is charged for, in blocks: this is the rate.
                       Charging for more gives it the room it pays for; charging for less
                       only stops the charge — room is taken back with the allowance. -->
                  <input class="form-range" type="range" min="0" [max]="blocksMax(a)" step="1"
                         [value]="a.paid_blocks" [disabled]="busy() === a.id"
                         [attr.aria-label]="i18n.t('Charged space') + ' ' + a.email"
                         (change)="setPaidBlocks(a, $any($event.target).value)">
                  <!-- The blocks themselves, to set exactly — and further than the slider goes. -->
                  <div class="input-group input-group-sm">
                    <input type="number" class="form-control" min="0" step="1" [max]="maxPaidBlocks()" [value]="a.paid_blocks"
                           [class.fw-bold]="a.paid_blocks > 0" [disabled]="busy() === a.id"
                           [title]="i18n.t('Blocks of %d GB charged for, on top of the plan’s own space.', blockGb())"
                           [attr.aria-label]="i18n.t('Charged space') + ' (' + i18n.t('blocks') + ') ' + a.email"
                           (change)="setPaidBlocks(a, $any($event.target).value)">
                    <span class="input-group-text">× {{ blockGb() }} GB</span>
                  </div>
                  <!-- What a block costs, and room given on top of what is charged for. -->
                  <div class="admin-meta muted">{{ i18n.t('€%d a block', blockPriceEur()) }}@if (a.storage_limit_own) { · {{ i18n.t('allowed %d GB', gb(a.storage_limit)) }} }</div>
                </td>
                <!-- SMS are not part of the plan and not a monthly charge: a package is
                     paid for once and never expires (plans.txt). What the account has
                     sent is only ever counted forward, so it is read here, never set. -->
                <td class="c-sms d-none d-lg-table-cell">
                  <div><strong>{{ a.sms_left }}</strong> <span class="admin-meta muted">{{ i18n.t('left to send') }}</span></div>
                  <div class="admin-meta muted">{{ i18n.t('%d sent · %d given', a.sms_used, a.sms_credits) }}</div>
                  <!-- The packages we sell, given with one click. -->
                  <div class="btn-group btn-group-sm mt-1" role="group" [attr.aria-label]="'SMS ' + a.email">
                    @for (p of smsPackages(); track p.sms) {
                      <button type="button" class="btn btn-outline-secondary" [disabled]="busy() === a.id"
                              [title]="i18n.t('Give it %d SMS (€%d)', p.sms, p.price_eur)"
                              (click)="addSms(a, p.sms)">+{{ p.sms }}</button>
                    }
                  </div>
                  <!-- Any other number, and a negative one to take some back: never
                       below what the account has already sent. -->
                  <div class="input-group input-group-sm mt-1">
                    <input #smsBox type="number" class="form-control" step="1" [min]="-maxSms()" [max]="maxSms()"
                           [disabled]="busy() === a.id" [attr.placeholder]="i18n.t('± SMS')"
                           [attr.aria-label]="'SMS ' + a.email">
                    <button type="button" class="btn btn-outline-secondary" [disabled]="busy() === a.id"
                            (click)="addSms(a, smsBox.value); smsBox.value = ''">{{ i18n.t('Add') }}</button>
                  </div>
                </td>
                <td class="c-notes d-none d-xl-table-cell">
                  <textarea class="form-control form-control-sm admin-notes" rows="2" [value]="a.notes ?? ''"
                            [disabled]="busy() === a.id" [attr.aria-label]="i18n.t('Notes') + ' ' + a.email"
                            [attr.maxlength]="maxNotes()" [attr.placeholder]="i18n.t('Only we see this')"
                            (change)="updateAccount(a, { notes: $any($event.target).value })"></textarea>
                </td>
                <!-- When it was last here, and since when it has been with us. -->
                <td class="c-when d-none d-md-table-cell">
                  <div class="small">{{ a.last_active ?? '—' }}</div>
                  <div class="admin-meta muted">{{ i18n.t('Signed up') }} {{ a.created_at.slice(0, 10) }}</div>
                </td>
              </tr>
            } @empty {
              <tr><td colspan="8" class="muted">{{ i18n.t('Loading…') }}</td></tr>
            }
          </tbody>
        </table>
      </div>
      <p class="muted small mb-1">{{ i18n.t('A deactivated account is signed out at once and can’t sign in until it is activated again. Its records are kept.') }}</p>
      <!-- Every account's SMS together: what was sent in all, and what is still theirs to send. -->
      <p class="muted small">{{ i18n.t('%d SMS sent in all · %d left with the accounts.', smsTotals().used, smsTotals().left) }}</p>

      <!-- What one account's months come to, over the page: the same table the
           clinic reads in its own settings. Esc or a click outside closes. -->
      @if (billsFor(); as a) {
        <div class="dialog-backdrop" (click)="closeBills()">
          <div class="bill-panel" role="dialog" aria-modal="true" aria-labelledby="admin-bills-title" (click)="$event.stopPropagation()">
            <div class="bill-head">
              <h2 class="h5 mb-0" id="admin-bills-title">{{ i18n.t('Bills') }}
                <span class="muted">· {{ a.name }}</span>
              </h2>
              <button type="button" class="btn-close" [attr.aria-label]="i18n.t('Close')" (click)="closeBills()"></button>
            </div>
            @if (billRows(); as rows) {
              <app-bill-table [months]="rows" [next]="billNext()" />
            } @else {
              <p class="muted mb-0">{{ i18n.t('Loading…') }}</p>
            }
          </div>
        </div>
      }

      <!-- One account's log, over the page: every change of its plan and its space,
           newest first, with the rate each one left behind. Esc or a click outside closes. -->
      @if (logFor(); as a) {
        <div class="dialog-backdrop" (click)="closeLog()">
          <div class="admin-log" role="dialog" aria-modal="true" aria-labelledby="admin-log-title" (click)="$event.stopPropagation()">
            <div class="admin-log-head">
              <h2 class="h5" id="admin-log-title">{{ i18n.t('Plan, space and SMS log') }}
                <span class="muted">· {{ a.name }}</span>
              </h2>
              <button type="button" class="btn-close" [attr.aria-label]="i18n.t('Close')" (click)="closeLog()"></button>
            </div>
            @if (logRows(); as rows) {
              <div class="data-table table-responsive">
                <table class="table table-sm align-middle mb-0">
                  <thead>
                    <tr>
                      <th>{{ i18n.t('When') }}</th>
                      <th>{{ i18n.t('What') }}</th>
                      <th>{{ i18n.t('Change') }}</th>
                      <th class="text-end">{{ i18n.t('Monthly rate') }}</th>
                      <th>{{ i18n.t('By') }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    @for (e of rows; track e.id) {
                      <tr>
                        <td class="text-nowrap">{{ e.at }}</td>
                        <td>{{ i18n.t(kindLabel[e.kind] ?? e.kind) }}</td>
                        <td class="text-nowrap">{{ change(e) }}</td>
                        <td class="text-end text-nowrap">€{{ e.monthly_rate_eur }}</td>
                        <td>{{ e.by_self ? i18n.t('The clinic itself') : (e.by || '—') }}</td>
                      </tr>
                    } @empty {
                      <tr><td colspan="5" class="muted">{{ i18n.t('Nothing has changed yet.') }}</td></tr>
                    }
                  </tbody>
                </table>
              </div>
            } @else {
              <p class="muted mb-0">{{ i18n.t('Loading…') }}</p>
            }
          </div>
        </div>
      }
    } @else {
      <div class="d-flex flex-wrap gap-2 mb-3" role="group" [attr.aria-label]="i18n.t('Status')">
        <button type="button" class="btn btn-sm" [class]="status() === null ? 'btn-primary' : 'btn-outline-secondary'" (click)="setStatus(null)">
          {{ i18n.t('All') }} ({{ total() }})
        </button>
        @for (s of statuses; track s) {
          <button type="button" class="btn btn-sm" [class]="status() === s ? 'btn-primary' : 'btn-outline-secondary'" (click)="setStatus(s)">
            {{ i18n.t(statusLabel[s]) }} ({{ counts()[s] ?? 0 }})
          </button>
        }
      </div>
      @for (m of messages(); track m.id) {
        <div class="card card-body mb-2 admin-message" [class.unread]="m.status === 'unread'">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <span class="badge" [class]="badge[m.status]">{{ i18n.t(statusLabel[m.status]) }}</span>
            @if (m.category) { <span class="badge text-bg-light border">{{ i18n.t(categories[m.category] ?? m.category) }}</span> }
            @if (m.source === 'app') {
              <strong>{{ m.account_name ?? i18n.t('Deleted account') }}</strong>
              @if (m.account_email) { <span class="muted small">{{ m.account_email }} · {{ planName(m.account_plan ?? '') }}</span> }
            }
            <span class="ms-auto muted small text-nowrap">{{ m.created_at.slice(0, 16) }}</span>
          </div>
          <!-- The sender, always: name and phone (– when not given), email for the landing page. -->
          <div class="admin-sender small mb-1">
            <span><span class="muted">{{ i18n.t('Name') }}:</span> {{ m.name || '–' }}</span>
            <span><span class="muted">{{ i18n.t('Phone') }}:</span>
              @if (m.phone) { <a [href]="'tel:' + m.phone">{{ m.phone }}</a> } @else { – }
            </span>
            @if (m.source === 'landing') {
              <span><span class="muted">Email:</span> @if (m.email) { <a [href]="'mailto:' + m.email">{{ m.email }}</a> } @else { – }</span>
            }
          </div>
          <div class="admin-message-text">{{ m.message }}</div>
          @if (m.source === 'app' && (m.page || m.app_version || m.user_agent)) {
            <div class="muted small mt-1">{{ context(m) }}</div>
          }
          @if (m.reply) {
            <div class="admin-reply mt-2"><strong>{{ i18n.t('Answer') }}</strong> <span class="muted small">{{ m.replied_at?.slice(0, 16) }}</span><div>{{ m.reply }}</div></div>
          }
          <div class="d-flex flex-wrap gap-2 mt-2">
            @if (m.status === 'unread') {
              <button type="button" class="btn btn-sm btn-outline-secondary" [disabled]="busy() === m.id" (click)="updateMessage(m, { status: 'read' })">{{ i18n.t('Mark as read') }}</button>
            } @else {
              <button type="button" class="btn btn-sm btn-outline-secondary" [disabled]="busy() === m.id" (click)="updateMessage(m, { status: 'unread' })">{{ i18n.t('Mark as unread') }}</button>
            }
            @if (m.status !== 'answered') {
              <button type="button" class="btn btn-sm btn-outline-success" [disabled]="busy() === m.id" (click)="updateMessage(m, { status: 'answered' })">{{ i18n.t('Mark as answered') }}</button>
            }
            @if (m.source === 'app') {
              <button type="button" class="btn btn-sm btn-outline-primary" (click)="replying.set(replying() === m.id ? null : m.id)">{{ i18n.t('Answer') }}…</button>
            }
          </div>
          <!-- An answer to an app message shows to that account under Help & feedback; it marks the message answered. -->
          @if (replying() === m.id) {
            <form class="mt-2" (submit)="$event.preventDefault(); updateMessage(m, { reply: reply.value }); reply.value = ''">
              <textarea #reply class="form-control mb-2" rows="3" maxlength="5000" required [attr.aria-label]="i18n.t('Answer')"
                        [placeholder]="i18n.t('The account sees it under Help & feedback.')">{{ m.reply ?? '' }}</textarea>
              <button class="btn btn-sm btn-primary" type="submit" [disabled]="busy() === m.id">{{ i18n.t('Send answer') }}</button>
            </form>
          }
        </div>
      } @empty {
        <p class="muted">{{ loading() ? i18n.t('Loading…') : i18n.t('No messages.') }}</p>
      }
    }
  `,
})
export class AdminPage {
  protected i18n = inject(I18n);
  protected auth = inject(Auth);
  private api = inject(Api);
  private dialog = inject(Dialog);
  private router = inject(Router);
  private route = inject(ActivatedRoute);

  protected readonly plans = PLAN_NAMES;
  protected readonly planCodes = Object.keys(PLAN_NAMES);
  protected readonly categories = CATEGORIES;
  protected readonly statuses = STATUSES;
  protected readonly statusLabel: Record<string, string> = { unread: 'Unread', read: 'Read', answered: 'Answered' };
  protected readonly badge: Record<string, string> = { unread: 'text-bg-danger', read: 'text-bg-secondary', answered: 'text-bg-success' };

  private query = toSignal(this.route.queryParamMap, { initialValue: this.route.snapshot.queryParamMap });
  protected tab = computed<Tab>(() => (['accounts', 'app', 'landing'] as Tab[]).find(t => t === this.query().get('tab')) ?? 'accounts');
  protected status = signal<string | null>('unread');

  protected accounts = signal<Account[]>([]);
  /** What each plan comes with, and the most one account can be given (from the server). */
  protected planStorageGb = signal<Partial<Record<string, number>>>({});
  protected maxStorageGb = signal(10000);
  protected maxNotes = signal(2000);
  /** The clinic's own slider steps in blocks of this many GB, up to this many blocks. */
  protected blockGb = signal(50);
  protected selfServeBlocks = signal(20);
  /** What a block costs a month, and the most one account may be charged for (from the server). */
  protected blockPriceEur = signal(4);
  protected maxPaidBlocks = signal(197);
  /** The account whose log is open, and its lines (null while they are on their way). */
  protected logFor = signal<Account | null>(null);
  protected logRows = signal<AccountEvent[] | null>(null);
  /** The account whose months are open, and them (null while they are on their way). */
  protected billsFor = signal<Account | null>(null);
  protected billRows = signal<Bill[] | null>(null);
  protected billNext = signal<Bill | null>(null);
  protected readonly kindLabel: Partial<Record<string, string>> = { plan: 'Plan', space: 'Charged space', allowance: 'Allowance', sms: 'SMS' };
  /** The packages of SMS we sell, and the most one account can hold (from the server). */
  protected smsPackages = signal<SmsPackage[]>([]);
  protected maxSms = signal(1000000);
  /** All the accounts' SMS together: sent in all, and left with them. */
  protected smsTotals = computed(() => this.accounts().reduce(
    (t, a) => ({ used: t.used + a.sms_used, left: t.left + a.sms_left }), { used: 0, left: 0 }));
  protected messages = signal<Message[]>([]);
  protected counts = signal<Partial<Record<string, number>>>({});
  protected unread = signal<{ app: number; landing: number }>({ app: 0, landing: 0 });
  protected total = computed(() => Object.values(this.counts()).reduce((a: number, b) => a + (b ?? 0), 0));
  protected maintenance = inject(Maintenance);
  protected switching = signal(false);
  protected loading = signal(false);
  protected busy = signal<number | null>(null);
  protected replying = signal<number | null>(null);
  protected errors = signal<string[]>([]);

  constructor() {
    effect(() => {
      const tab = this.tab();
      const status = this.status();
      untracked(() => this.load(tab, status));
    });
  }

  /** Close the site to everyone but administrators, or open it again. */
  protected async setMaintenance(on: boolean): Promise<void> {
    this.switching.set(true);
    try {
      const r = await this.api.patch<{ maintenance: boolean; message: string }>('admin/maintenance', { on });
      this.maintenance.set(r.maintenance);
      this.errors.set([]);
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.switching.set(false);
    }
  }

  protected go(tab: Tab): void {
    this.status.set(tab === 'accounts' ? null : 'unread');
    this.router.navigate([], { relativeTo: this.route, queryParams: { tab } });
  }

  protected setStatus(status: string | null): void {
    this.status.set(status);
  }

  private async load(tab: Tab, status: string | null): Promise<void> {
    this.errors.set([]);
    this.loading.set(true);
    try {
      if (tab === 'accounts') {
        const accounts = await this.api.get<{ data: Account[]; plan_storage_gb: Partial<Record<string, number>>;
          max_storage_gb: number; max_notes: number; block_gb: number; self_serve_blocks: number;
          block_price_eur: number; max_paid_blocks: number; sms_packages: SmsPackage[]; max_sms: number }>('admin/accounts');
        this.accounts.set(accounts.data);
        this.planStorageGb.set(accounts.plan_storage_gb);
        this.maxStorageGb.set(accounts.max_storage_gb);
        this.maxNotes.set(accounts.max_notes);
        this.blockGb.set(accounts.block_gb);
        this.selfServeBlocks.set(accounts.self_serve_blocks);
        this.blockPriceEur.set(accounts.block_price_eur);
        this.maxPaidBlocks.set(accounts.max_paid_blocks);
        this.smsPackages.set(accounts.sms_packages);
        this.maxSms.set(accounts.max_sms);
        this.unread.set((await this.api.get<{ unread: { app: number; landing: number } }>('admin/messages', { source: 'app' }, true)).unread);
      } else {
        const r = await this.api.get<{ data: Message[]; counts: Record<string, number>; unread: { app: number; landing: number } }>(
          'admin/messages', { source: tab, status: status ?? '' });
        this.messages.set(r.data);
        this.counts.set(r.counts);
        this.unread.set(r.unread);
      }
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.loading.set(false);
    }
  }

  protected async updateAccount(a: Account,
    values: { plan?: string; active?: boolean; storage_limit?: number | null; paid_blocks?: number; notes?: string; add_sms?: number }): Promise<void> {
    this.busy.set(a.id);
    this.errors.set([]);
    try {
      const updated = (await this.api.patch<{ data: Account }>(`admin/accounts/${a.id}`, values)).data;
      this.accounts.update(list => list.map(x => (x.id === a.id ? updated : x)));
    } catch (e) {
      this.errors.set(apiErrors(e));
      this.accounts.update(list => [...list]); // put the control back as it was
    } finally {
      this.busy.set(null);
    }
  }

  /** The account's log, over the page. */
  protected async openLog(a: Account): Promise<void> {
    this.logFor.set(a);
    this.logRows.set(null);
    try {
      this.logRows.set((await this.api.get<{ data: AccountEvent[] }>(`admin/accounts/${a.id}/log`)).data);
    } catch (e) {
      this.closeLog();
      this.errors.set(apiErrors(e));
    }
  }

  protected closeLog(): void {
    this.logFor.set(null);
    this.logRows.set(null);
  }

  /** What the account's months come to, over the page. */
  protected async openBills(a: Account): Promise<void> {
    this.billsFor.set(a);
    this.billRows.set(null);
    try {
      const bills = await this.api.get<{ data: Bill[]; next: Bill | null }>(`admin/accounts/${a.id}/bills`);
      this.billRows.set(bills.data);
      this.billNext.set(bills.next);
    } catch (e) {
      this.closeBills();
      this.errors.set(apiErrors(e));
    }
  }

  protected closeBills(): void {
    this.billsFor.set(null);
    this.billRows.set(null);
    this.billNext.set(null);
  }

  @HostListener('document:keydown.escape')
  protected escape(): void {
    this.closeLog();
    this.closeBills();
  }

  /**
   * How a line reads: what it was, what it became. A plan by its name, space
   * by the GB the blocks come to, an allowance by its GB (empty: the plan's).
   */
  protected change(e: AccountEvent): string {
    // SMS are given in all, so the line is what the account had been given
    // before and after — with what that package costs, which is paid once and
    // is not part of the monthly rate beside it. Only the clinic's own order
    // is priced: what we gave it is a gift and is never invoiced (the server
    // bills by the same test, BillingService::smsOrders).
    if (e.kind === 'sms') {
      const [from, to] = [Number(e.from ?? 0), Number(e.to ?? 0)];
      const price = e.by_self ? this.smsPackages().find(p => p.sms === to - from)?.price_eur : undefined;
      return `${from} → ${to} SMS` + (price !== undefined ? ` · €${price}` : '');
    }
    const side = (v: string | null) => {
      if (e.kind === 'plan') {
        return this.plans[v ?? ''] ?? v ?? '—';
      }
      if (v === null) {
        return this.i18n.t('the plan’s space');
      }
      return `${e.kind === 'space' ? Number(v) * this.blockGb() : Number(v)} GB`;
    };

    return `${side(e.from)} → ${side(e.to)}`;
  }

  /** Open the account as an administrator, for support; the app becomes that account until you return. */
  protected async impersonate(a: Account): Promise<void> {
    const ok = await this.dialog.confirm({
      title: this.i18n.t('Log in as the account «%s»?', a.name),
      details: [this.i18n.t('You will see and change its records, as the account does, until you return to administration.')],
      confirm: this.i18n.t('Log in as account'),
    });
    if (!ok) return;
    this.busy.set(a.id);
    this.errors.set([]);
    try {
      await this.auth.impersonate(a.id);
      await this.router.navigate(['/']);
    } catch (e) {
      this.errors.set(apiErrors(e));
      this.busy.set(null);
    }
  }

  protected async updateMessage(m: Message, values: { status?: string; reply?: string }): Promise<void> {
    this.busy.set(m.id);
    this.errors.set([]);
    try {
      await this.api.patch(`admin/messages/${m.id}`, values);
      this.replying.set(null);
      await this.load(this.tab(), this.status());
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.busy.set(null);
    }
  }

  /** Where an app message was sent from: the page, the app's version, the browser. */
  protected context(m: Message): string {
    return [m.page, m.app_version ? 'v' + m.app_version : null, m.user_agent].filter(x => !!x).join(' · ');
  }

  /**
   * The plans an account may be set to. An administrator stays on the trial,
   * and a clinic is offered one only at the start of its subscription — once it
   * has changed plan, the trial is over for good (the server says so too).
   */
  /** A plan by the name we sell it under — never translated (shared/plans.ts). */
  protected planName(plan: string): string {
    return PLAN_NAMES[plan] ?? plan;
  }

  protected plansFor(a: Account): string[] {
    if (a.is_admin) {
      return ['trial'];
    }

    return this.planCodes.filter(p => p !== 'trial' || a.can_trial || a.plan === 'trial');
  }

  /** The space the account may use, in GB; emptied, it gets its plan's own space back. */
  protected setSpace(a: Account, value: string): void {
    const gb = value.trim();
    void this.updateAccount(a, { storage_limit: gb === '' ? null : Number(gb) });
  }

  /**
   * How far the slider goes for an account: as far as the clinic's own does,
   * or its allowance when an administrator has already typed a bigger one.
   */
  protected sliderMax(a: Account): number {
    return Math.max(this.gb(a.storage_limit), a.plan_gb + this.blockGb() * this.selfServeBlocks());
  }

  /**
   * The space the account is charged for, in blocks above its plan. This is
   * what it pays: the rate follows at once, and room it does not have yet
   * comes with the sale. An emptied field is nothing to charge, not 0 blocks,
   * so it is left alone — only a number ever changes a rate.
   */
  protected setPaidBlocks(a: Account, value: string): void {
    const blocks = value.trim();
    if (blocks !== '') {
      void this.updateAccount(a, { paid_blocks: Number(blocks) });
    }
  }

  /**
   * How far the charged-space slider goes: as many blocks as a clinic may add
   * itself, or what it is already charged for when that is more.
   */
  protected blocksMax(a: Account): number {
    return Math.min(this.maxPaidBlocks(), Math.max(a.paid_blocks, this.selfServeBlocks()));
  }

  /**
   * Give the account that many more SMS to send, or take some back with a
   * negative number. Not a total: the server counts it onto what the account
   * has, in the row itself, so two of us doing this at once both land. Nothing
   * (an emptied box, a 0, anything that isn't a number) is left alone.
   */
  protected addSms(a: Account, sms: string | number): void {
    const count = typeof sms === 'number' ? sms : Number(sms.trim());
    if (Number.isInteger(count) && count !== 0) {
      void this.updateAccount(a, { add_sms: count });
    }
  }

  /** How full the account is, 0–100. */
  protected percent(a: Account): number {
    return a.storage_limit > 0 ? Math.min(100, Math.round((a.storage_bytes / a.storage_limit) * 100)) : 100;
  }

  protected gb = gigabytes;
  protected size = fileSize;
}
