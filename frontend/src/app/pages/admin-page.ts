import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { Auth } from '../core/auth';
import { Dialog } from '../core/dialog';
import { I18n } from '../core/i18n';
import { Maintenance } from '../core/maintenance';

interface Account {
  id: number; name: string; email: string; plan: string; active: boolean; is_admin: boolean; created_at: string;
  owners: number; patients: number; appointments: number; storage_bytes: number; unread_messages: number; last_active: string | null;
}
interface Message {
  id: number; source: 'app' | 'landing'; category: string | null; name: string | null; email: string | null; phone: string | null;
  message: string; page: string | null; user_agent: string | null; app_version: string | null;
  status: 'unread' | 'read' | 'answered'; reply: string | null; replied_at: string | null; created_at: string;
  account_name: string | null; account_email: string | null; account_plan: string | null;
}
type Tab = 'accounts' | 'app' | 'landing';
const STATUSES = ['unread', 'read', 'answered'] as const;
const PLANS: Partial<Record<string, string>> = { trial: 'Trial', basic: 'Basic', clinic: 'Clinic', pro: 'Pro' };
const CATEGORIES: Partial<Record<string, string>> = { suggestion: 'Suggestion', problem: 'Problem', question: 'Question', account: 'Account / payment', other: 'Other' };

/**
 * /admin — for administrators: every account with its plan (changed here)
 * and whether it may sign in, and the messages people sent — from the app
 * and from the landing page's contact form — unread, read or answered.
 * An answer to an app message shows to that account under Help & feedback.
 */
@Component({
  selector: 'app-admin-page',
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
      <div class="data-table table-responsive">
        <table class="table table-sm table-hover align-middle">
          <thead>
            <tr>
              <th>{{ i18n.t('Account') }}</th>
              <th>{{ i18n.t('Plan') }}</th>
              <th>{{ i18n.t('Active') }}</th>
              <th class="text-end">{{ i18n.t('Owners') }}</th>
              <th class="text-end">{{ i18n.t('Patients') }}</th>
              <th class="text-end d-none d-md-table-cell">{{ i18n.t('Appointments') }}</th>
              <th class="text-end d-none d-lg-table-cell">{{ i18n.t('Files') }}</th>
              <th class="d-none d-lg-table-cell">{{ i18n.t('Last active') }}</th>
              <th class="d-none d-xl-table-cell">{{ i18n.t('Signed up') }}</th>
            </tr>
          </thead>
          <tbody>
            @for (a of accounts(); track a.id) {
              <tr [class.text-muted]="!a.active">
                <td>
                  <strong>{{ a.name }}</strong>
                  @if (a.is_admin) { <span class="badge text-bg-dark ms-1">{{ i18n.t('Administrator') }}</span> }
                  @if (a.unread_messages) { <span class="badge text-bg-danger ms-1" [title]="i18n.t('Unread messages')">✉ {{ a.unread_messages }}</span> }
                  <div class="small muted">{{ a.email }}</div>
                  <!-- Open the account to support it ("log in as"); not an administrator or oneself, and only while active. -->
                  @if (!a.is_admin && a.id !== auth.user()?.id) {
                    <button type="button" class="btn btn-sm btn-outline-primary mt-1" [disabled]="busy() === a.id || !a.active"
                            (click)="impersonate(a)">{{ i18n.t('Log in as') }}</button>
                  }
                </td>
                <td>
                  <select class="form-select form-select-sm" [value]="a.plan" [disabled]="busy() === a.id" [attr.aria-label]="i18n.t('Plan') + ' ' + a.email"
                          (change)="updateAccount(a, { plan: $any($event.target).value })">
                    @for (p of planCodes; track p) { <option [value]="p" [selected]="p === a.plan">{{ plans[p] }}</option> }
                  </select>
                </td>
                <td>
                  <div class="form-check form-switch mb-0">
                    <input class="form-check-input" type="checkbox" role="switch" [checked]="a.active" [disabled]="busy() === a.id || a.id === auth.user()?.id"
                           [attr.aria-label]="i18n.t('Active') + ' ' + a.email" (change)="updateAccount(a, { active: $any($event.target).checked })">
                  </div>
                </td>
                <td class="text-end">{{ a.owners }}</td>
                <td class="text-end">{{ a.patients }}</td>
                <td class="text-end d-none d-md-table-cell">{{ a.appointments }}</td>
                <td class="text-end d-none d-lg-table-cell text-nowrap">{{ size(a.storage_bytes) }}</td>
                <td class="d-none d-lg-table-cell text-nowrap">{{ a.last_active ?? '—' }}</td>
                <td class="d-none d-xl-table-cell text-nowrap">{{ a.created_at.slice(0, 10) }}</td>
              </tr>
            } @empty {
              <tr><td colspan="9" class="muted">{{ i18n.t('Loading…') }}</td></tr>
            }
          </tbody>
        </table>
      </div>
      <p class="muted small">{{ i18n.t('A deactivated account is signed out at once and can’t sign in until it is activated again. Its records are kept.') }}</p>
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
              @if (m.account_email) { <span class="muted small">{{ m.account_email }} · {{ plans[m.account_plan ?? ''] ?? '' }}</span> }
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

  protected readonly plans = PLANS;
  protected readonly planCodes = Object.keys(PLANS);
  protected readonly categories = CATEGORIES;
  protected readonly statuses = STATUSES;
  protected readonly statusLabel: Record<string, string> = { unread: 'Unread', read: 'Read', answered: 'Answered' };
  protected readonly badge: Record<string, string> = { unread: 'text-bg-danger', read: 'text-bg-secondary', answered: 'text-bg-success' };

  private query = toSignal(this.route.queryParamMap, { initialValue: this.route.snapshot.queryParamMap });
  protected tab = computed<Tab>(() => (['accounts', 'app', 'landing'] as Tab[]).find(t => t === this.query().get('tab')) ?? 'accounts');
  protected status = signal<string | null>('unread');

  protected accounts = signal<Account[]>([]);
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
        this.accounts.set((await this.api.get<{ data: Account[] }>('admin/accounts')).data);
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

  protected async updateAccount(a: Account, values: { plan?: string; active?: boolean }): Promise<void> {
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

  protected size(bytes: number): string {
    if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
    if (bytes < 1024 ** 3) return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
    return `${(bytes / 1024 ** 3).toFixed(2)} GB`;
  }
}
