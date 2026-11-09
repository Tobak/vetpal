import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { apiErrors } from '../../core/api';
import { Auth } from '../../core/auth';
import { Dialog } from '../../core/dialog';
import { Spinner } from '../../shared/icons';
import { PLAN_NAMES } from '../../shared/plans';
import { fileSize, gigabytes } from '../../shared/sizes';
import { Account, AdminApi } from './admin-api';

/** The statuses the list may be narrowed to, and what each is called. */
const STATUSES: { key: string; label: string }[] = [
  { key: 'active', label: 'Active' },
  { key: 'inactive', label: 'Deactivated' },
  { key: 'ending', label: 'Ending' },
  { key: 'ended', label: 'Ended' },
];

/**
 * The columns, and the one each is sorted by. A column with no `key` is not
 * sortable: there is no single figure behind what it draws (the SMS column
 * says three things, and the server sorts by columns it has).
 */
const COLUMNS: { key?: string; label: string; classes: string; numeric?: boolean }[] = [
  { key: 'name', label: 'Account', classes: 'c-account' },
  { key: 'plan', label: 'Plan', classes: 'c-plan' },
  { key: 'patients', label: 'Records', classes: 'c-counts', numeric: true },
  { key: 'storage_bytes', label: 'Space', classes: 'c-space d-none d-lg-table-cell' },
  { key: 'paid_blocks', label: 'Rate', classes: 'c-rate d-none d-lg-table-cell', numeric: true },
  { label: 'SMS', classes: 'c-sms d-none d-xl-table-cell', numeric: true },
  { key: 'last_active', label: 'Last active', classes: 'c-when d-none d-md-table-cell' },
];

/**
 * /admin/accounts — every clinic, a page at a time.
 *
 * The URL is the whole of the state (the search, the two filters, the sort and
 * the offset), as it is for the calendar and for a clinic's own lists: a page
 * of accounts can be shared, bookmarked and gone back to.
 *
 * What a row still **does** is the plan and whether the account may sign in —
 * the two answers that are worth giving without opening anything. Its space,
 * the blocks it is charged for, its SMS and the note we keep about it moved to
 * the account's own page: eight controls in one row left none of them room,
 * and every one of them is a decision rather than a glance.
 *
 * The loading screen is deliberately not used (SKILLS: it is for a page never
 * drawn, not for rows already on screen): the first read says «Loading…» and
 * every search, sort and page after it turns a small mark by the headings.
 */
@Component({
  selector: 'app-admin-accounts',
  imports: [RouterLink, Spinner],
  template: `
    <div class="admin-filters">
      <input type="search" class="form-control form-control-sm admin-search" [value]="q()"
             placeholder="Search a name, an address, a colleague's address…" aria-label="Search the accounts"
             (input)="search($any($event.target).value)">
      <select class="form-select form-select-sm" aria-label="Plan" [value]="plan()"
              (change)="set({ plan: $any($event.target).value, offset: null })">
        <option value="">Every plan</option>
        @for (p of admin.bootstrap().plans; track p) {
          <option [value]="p" [selected]="p === plan()">{{ planName(p) }}</option>
        }
      </select>
      <div class="btn-group btn-group-sm" role="group" aria-label="Status">
        <button type="button" [class]="status() === '' ? 'btn btn-primary' : 'btn btn-outline-secondary'"
                (click)="set({ status: null, offset: null })">All</button>
        @for (s of statuses; track s.key) {
          <button type="button" [class]="status() === s.key ? 'btn btn-primary' : 'btn btn-outline-secondary'"
                  (click)="set({ status: s.key, offset: null })">{{ s.label }}</button>
        }
      </div>
      <span class="muted small ms-auto">
        @if (total() !== null) { {{ shown() }} of {{ total() }} }
      </span>
    </div>

    @for (e of errors(); track $index) { <div class="alert alert-danger">{{ e }}</div> }

    <!-- The same shape shared/record-table.html uses: a list already on screen
         being asked again says so here, not under a page-wide screen that would
         cover the rows being read and the click about to be made on one. -->
    <div class="table-live">
    @if (busy() && rows() !== null) {
      <div class="table-busy" role="status" aria-label="Loading"><app-spinner /></div>
    }
    <div class="data-table table-responsive">
      <table class="table table-sm table-hover admin-accounts">
        <thead>
          <tr>
            @for (c of columns; track c.label) {
              <th [class]="c.classes" [class.text-end]="c.numeric">
                @if (c.key) {
                  <a href="#" (click)="$event.preventDefault(); sortBy(c.key!)">{{ c.label }}{{ arrow(c.key!) }}</a>
                } @else {
                  {{ c.label }}
                }
              </th>
            }
          </tr>
        </thead>
        <tbody>
          @for (a of rows() ?? []; track a.id) {
            <tr [class.text-muted]="!a.active">
              <td class="c-account">
                <a class="admin-account-name" [routerLink]="['/admin/accounts', a.id]">{{ a.name }}</a>
                @if (a.is_admin) { <span class="badge text-bg-dark ms-1">Administrator</span> }
                @if (a.ended) { <span class="badge text-bg-danger ms-1" title="The subscription has ended">Ended</span> }
                @else if (a.ends_at) { <span class="badge text-bg-warning ms-1" [title]="'Ends ' + a.ends_at">Ending</span> }
                @if (a.unread_messages) { <span class="badge text-bg-danger ms-1" title="Unread messages">✉ {{ a.unread_messages }}</span> }
                <div class="small muted">{{ a.email }}</div>
                @if (a.people.length) {
                  <div class="small muted">With {{ a.people.length }} more who can sign in</div>
                }
                @if (!a.is_admin && a.id !== auth.user()?.id) {
                  <button type="button" class="btn btn-sm btn-outline-primary mt-1" [disabled]="saving() === a.id || !a.active"
                          (click)="impersonate(a)">Log in as</button>
                }
              </td>
              <!-- The two answers worth giving without opening the account. -->
              <td class="c-plan">
                <select class="form-select form-select-sm" [value]="a.plan" [disabled]="saving() === a.id || a.is_admin"
                        [title]="a.is_admin ? 'An administrator stays on the trial plan.' : ''"
                        [attr.aria-label]="'Plan of ' + a.email"
                        (change)="change(a, { plan: $any($event.target).value })">
                  @for (p of plansFor(a); track p) { <option [value]="p" [selected]="p === a.plan">{{ planName(p) }}</option> }
                </select>
                <div class="form-check form-switch mt-2 mb-0">
                  <input class="form-check-input" type="checkbox" role="switch" [id]="'active-' + a.id"
                         [checked]="a.active" [disabled]="saving() === a.id || a.id === auth.user()?.id"
                         [attr.aria-label]="'Active: ' + a.email"
                         (change)="change(a, { active: $any($event.target).checked })">
                  <label class="form-check-label small muted" [attr.for]="'active-' + a.id">Active</label>
                </div>
              </td>
              <td class="c-counts">
                <dl class="admin-counts">
                  <dt>{{ a.owners }}</dt><dd>Owners</dd>
                  <dt>{{ a.patients }}</dt><dd>Patients</dd>
                  <dt>{{ a.appointments }}</dt><dd>Appointments</dd>
                </dl>
              </td>
              <td class="c-space d-none d-lg-table-cell">
                <div class="small">{{ size(a.storage_bytes) }} / {{ gb(a.storage_limit) }} GB</div>
                <div class="progress" role="progressbar" [attr.aria-valuenow]="percent(a)"
                     aria-valuemin="0" aria-valuemax="100" [attr.aria-label]="'Space of ' + a.email">
                  <div class="progress-bar" [class.bg-warning]="percent(a) >= 80 && percent(a) < 100"
                       [class.bg-danger]="percent(a) >= 100" [style.width.%]="percent(a)"></div>
                </div>
                @if (a.storage_limit_own) { <div class="admin-meta muted">its own allowance</div> }
              </td>
              <td class="c-rate d-none d-lg-table-cell text-end">
                <div class="admin-rate">€{{ a.monthly_rate_eur }}</div>
                <div class="admin-meta muted">plan €{{ a.plan_price_eur }} + space €{{ a.space_price_eur }}</div>
                @if (a.paid_blocks) { <div class="admin-meta muted">{{ a.paid_blocks }} × {{ admin.bootstrap().block_gb }} GB</div> }
              </td>
              <td class="c-sms d-none d-xl-table-cell text-end">
                <div><strong>{{ a.sms_left }}</strong></div>
                <div class="admin-meta muted">{{ a.sms_used }} sent · {{ a.sms_credits }} given</div>
              </td>
              <td class="c-when d-none d-md-table-cell">
                <div class="small">{{ a.last_active ?? '—' }}</div>
                <div class="admin-meta muted">since {{ a.created_at.slice(0, 10) }}</div>
              </td>
            </tr>
          } @empty {
            <tr><td [attr.colspan]="columns.length" class="muted">
              @if (rows() === null) { Loading… } @else if (q() || plan() || status()) { Nothing matches. } @else { No accounts. }
            </td></tr>
          }
        </tbody>
      </table>
    </div>
    </div>

    @if (pages() > 1) {
      <nav class="admin-pager" aria-label="Pages">
        <button type="button" class="btn btn-sm btn-outline-secondary" [disabled]="offset() <= 0"
                (click)="step(-1)">‹ Previous</button>
        <span class="muted small">Page {{ page() }} of {{ pages() }}</span>
        <button type="button" class="btn btn-sm btn-outline-secondary" [disabled]="page() >= pages()"
                (click)="step(1)">Next ›</button>
      </nav>
    }

    <p class="muted small mt-2">
      A deactivated account is signed out at once and can’t sign in until it is activated again. Its records are kept.
      Its space, the blocks it is charged for, its SMS and our note about it are on the account’s own page.
    </p>
  `,
})
export class AdminAccounts {
  protected admin = inject(AdminApi);
  protected auth = inject(Auth);
  private dialog = inject(Dialog);
  private router = inject(Router);
  private route = inject(ActivatedRoute);

  protected readonly statuses = STATUSES;
  protected readonly columns = COLUMNS;

  private query = toSignal(this.route.queryParamMap, { requireSync: true });
  protected q = computed(() => this.query().get('q') ?? '');
  protected plan = computed(() => this.query().get('plan') ?? '');
  protected status = computed(() => this.query().get('status') ?? '');
  protected sort = computed(() => this.query().get('sort') ?? 'created_at');
  protected dir = computed(() => (this.query().get('dir') === 'asc' ? 'asc' : 'desc'));
  protected offset = computed(() => Math.max(0, Number(this.query().get('offset') ?? 0) || 0));

  /** null until the first read lands, which is what «Loading…» is drawn from. */
  protected rows = signal<Account[] | null>(null);
  protected total = signal<number | null>(null);
  protected busy = signal(false);
  protected saving = signal<number | null>(null);
  protected errors = signal<string[]>([]);

  protected pageSize = computed(() => this.admin.bootstrap().page_size);
  protected shown = computed(() => (this.rows() ?? []).length + this.offset());
  protected pages = computed(() => Math.max(1, Math.ceil((this.total() ?? 0) / this.pageSize())));
  protected page = computed(() => Math.floor(this.offset() / this.pageSize()) + 1);

  constructor() {
    effect(() => {
      // Everything the list is narrowed by; the page size waits for the shell's
      // own read, so the effect watches it as well.
      const params = { q: this.q(), plan: this.plan(), status: this.status(),
        sort: this.sort(), dir: this.dir(), offset: this.offset(), limit: this.pageSize() };
      untracked(() => this.load(params));
    });
  }

  private async load(params: Record<string, string | number>): Promise<void> {
    this.busy.set(true);
    try {
      const page = await this.admin.accounts(params);
      this.rows.set(page.data);
      this.total.set(page.total);
      this.errors.set([]);
    } catch (e) {
      this.errors.set(apiErrors(e));
      this.rows.set(this.rows() ?? []);
    } finally {
      this.busy.set(false);
    }
  }

  /** The search is typed into, so it replaces the address rather than filling the history with letters. */
  protected search(value: string): void {
    this.router.navigate([], { relativeTo: this.route, queryParamsHandling: 'merge', replaceUrl: true,
      queryParams: { q: value || null, offset: null } });
  }

  protected set(params: Record<string, string | number | null>): void {
    this.router.navigate([], { relativeTo: this.route, queryParams: params, queryParamsHandling: 'merge' });
  }

  /** A page forward or back; never before the first. */
  protected step(by: number): void {
    this.set({ offset: Math.max(0, this.offset() + by * this.pageSize()) });
  }

  /** The same column again turns the direction round; another starts at the top of it. */
  protected sortBy(key: string): void {
    const same = this.sort() === key;
    this.set({ sort: key, dir: same && this.dir() === 'desc' ? 'asc' : 'desc', offset: null });
  }

  /** ▼ is ascending and ▲ descending, as everywhere in VetPal: values grow in the arrow's direction. */
  protected arrow(key: string): string {
    return this.sort() === key ? (this.dir() === 'asc' ? ' ▼' : ' ▲') : '';
  }

  protected async change(a: Account, values: Record<string, unknown>): Promise<void> {
    this.saving.set(a.id);
    this.errors.set([]);
    try {
      const updated = await this.admin.change(a.id, values);
      this.rows.update(list => (list ?? []).map(x => (x.id === a.id ? updated : x)));
    } catch (e) {
      this.errors.set(apiErrors(e));
      this.rows.update(list => [...(list ?? [])]); // put the control back as it was
    } finally {
      this.saving.set(null);
    }
  }

  /** Open the account as an administrator, for support; the app becomes that account until you return. */
  protected async impersonate(a: Account): Promise<void> {
    const ok = await this.dialog.confirm({
      title: `Log in as the account «${a.name}»?`,
      details: ['You will see and change its records, as the account does, until you return to administration.'],
      confirm: 'Log in as account',
    });
    if (!ok) return;
    this.saving.set(a.id);
    this.errors.set([]);
    try {
      await this.auth.impersonate(a.id);
      await this.router.navigate(['/']);
    } catch (e) {
      this.errors.set(apiErrors(e));
      this.saving.set(null);
    }
  }

  /**
   * The plans an account may be set to. An administrator stays on the trial,
   * and a clinic is offered one only at the start of its subscription — once it
   * has changed plan, the trial is over for good (the server says so too).
   */
  protected plansFor(a: Account): string[] {
    return a.is_admin ? ['trial'] : this.admin.bootstrap().plans.filter(p => p !== 'trial' || a.can_trial || a.plan === 'trial');
  }

  /** A plan by the name we sell it under — never translated (shared/plans.ts). */
  protected planName(plan: string): string {
    return PLAN_NAMES[plan] ?? plan;
  }

  /** How full the account is, 0–100. */
  protected percent(a: Account): number {
    return a.storage_limit > 0 ? Math.min(100, Math.round((a.storage_bytes / a.storage_limit) * 100)) : 100;
  }

  protected gb = gigabytes;
  protected size = fileSize;
}
