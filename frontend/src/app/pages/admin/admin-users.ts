import { Component, DestroyRef, ElementRef, computed, effect, inject, signal, untracked, viewChild } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { apiErrors } from '../../core/api';
import { Auth } from '../../core/auth';
import { Dialog } from '../../core/dialog';
import { samePage } from '../../core/same-page';
import { AdminApi, AdminUser } from './admin-api';

/** How many logins one read brings; the next comes as the list is scrolled to its end. */
const PAGE = 50;

/** What each role is called on its badge. */
const ROLES: Record<AdminUser['role'], string> = { holder: 'Account holder', colleague: 'Colleague', admin: 'Administrator' };

/**
 * /admin/users — every login, one row each: the account holders, the
 * colleagues they invited and the administrators. The accounts list is one
 * row per clinic; this is one per person, to find whoever wrote in and open
 * the app as they see it («Log in as», the same handshake the accounts list
 * uses — ImpersonationService takes any login).
 *
 * The search is in the address (`?q=`), written in place as it is typed, as
 * the accounts list's is. The rows are **loaded as they are scrolled to**: a
 * page of them, then the next whenever the mark under the table comes within
 * 300px of the screen, until the total is reached.
 */
@Component({
  selector: 'app-admin-users',
  imports: [RouterLink],
  template: `
    <div class="admin-filters">
      <input type="search" class="form-control form-control-sm admin-search" [value]="q()"
             placeholder="Search a name, an address, a practice…" aria-label="Search the users"
             (input)="search($any($event.target).value)">
      <span class="muted small ms-auto">
        @if (total() !== null) { {{ rows().length }} of {{ total() }} }
      </span>
    </div>

    @for (e of errors(); track $index) { <div class="alert alert-danger">{{ e }}</div> }

    <div class="table-live">
    <div class="data-table table-responsive">
      <table class="table table-sm table-hover admin-users">
        <thead>
          <tr>
            <th>User</th>
            <th class="d-none d-md-table-cell">Practice</th>
            <th class="d-none d-lg-table-cell">Last active</th>
            <th class="text-end"><span class="visually-hidden">Actions</span></th>
          </tr>
        </thead>
        <tbody>
          @for (u of rows(); track u.id) {
            <tr [class.text-muted]="!u.active || !u.clinic_active">
              <td>
                <span class="admin-account-name">{{ u.name }}</span>
                <span [class]="u.role === 'admin' ? 'badge ms-1 text-bg-dark' : 'badge ms-1 text-bg-light'">{{ roleName(u.role) }}</span>
                @if (!u.active) { <span class="badge text-bg-danger ms-1">Deactivated</span> }
                @else if (!u.clinic_active) { <span class="badge text-bg-warning ms-1" title="The practice is deactivated">Practice off</span> }
                <div class="small muted text-break">{{ u.email }}</div>
                <!-- Below md the practice has no column of its own, so it rides under the address. -->
                <div class="small muted d-md-none">{{ u.clinic }}</div>
              </td>
              <td class="d-none d-md-table-cell">
                @if (u.role !== 'admin') {
                  <a [routerLink]="['/admin/accounts', u.clinic_id]">{{ u.clinic }}</a>
                } @else { <span class="muted">—</span> }
              </td>
              <td class="d-none d-lg-table-cell">
                <div class="small">{{ u.last_active ?? '—' }}</div>
                <div class="admin-meta muted">since {{ u.created_at }}</div>
              </td>
              <td class="text-end">
                @if (u.role !== 'admin' && u.id !== auth.user()?.id) {
                  <button type="button" class="btn btn-sm btn-outline-primary text-nowrap"
                          [disabled]="opening() !== null || !u.active"
                          [title]="u.active ? '' : 'Activate it first to log in as it'"
                          (click)="impersonate(u)">Log in as</button>
                }
              </td>
            </tr>
          } @empty {
            <tr><td colspan="4" class="muted">
              @if (total() === null) { Loading… } @else if (q()) { Nothing matches. } @else { No users. }
            </td></tr>
          }
        </tbody>
      </table>
    </div>
    </div>

    <!-- The mark the next page is read at; there only while there is one. -->
    @if (more()) {
      <div #more class="admin-more muted small">
        @if (busy()) { Loading… } @else {
          <button type="button" class="btn btn-sm btn-outline-secondary" (click)="next()">Load more</button>
        }
      </div>
    }
  `,
})
export class AdminUsers {
  private admin = inject(AdminApi);
  protected auth = inject(Auth);
  private dialog = inject(Dialog);
  private router = inject(Router);
  private route = inject(ActivatedRoute);

  private query = toSignal(this.route.queryParamMap, { requireSync: true });
  protected q = computed(() => this.query().get('q') ?? '');

  protected rows = signal<AdminUser[]>([]);
  /** null until the first read of this search lands, which is what «Loading…» is drawn from. */
  protected total = signal<number | null>(null);
  protected busy = signal(false);
  protected opening = signal<number | null>(null);
  protected errors = signal<string[]>([]);
  protected more = computed(() => this.total() !== null && this.rows().length < this.total()!);

  private moreMark = viewChild<ElementRef<HTMLElement>>('more');
  /** Which search the rows on screen belong to, so a late answer to an older one is dropped. */
  private asked = 0;

  constructor() {
    // A new search starts the list again from its top.
    effect(() => {
      const q = this.q();
      untracked(() => {
        this.rows.set([]);
        this.total.set(null);
        void this.load(q, 0);
      });
    });

    // The next page whenever the mark under the table comes near the screen.
    const observer = new IntersectionObserver(entries => {
      if (entries.some(e => e.isIntersecting)) this.next();
    }, { rootMargin: '300px' });
    effect(() => {
      const mark = this.moreMark();
      observer.disconnect();
      if (mark) observer.observe(mark.nativeElement);
    });
    inject(DestroyRef).onDestroy(() => observer.disconnect());
  }

  protected next(): void {
    if (!this.busy() && this.more()) void this.load(this.q(), this.rows().length);
  }

  private async load(q: string, offset: number): Promise<void> {
    const ask = ++this.asked;
    this.busy.set(true);
    try {
      const page = await this.admin.users({ q, offset, limit: PAGE });
      if (ask !== this.asked) return;
      // Keyed by id, so a login that moved between two reads is never drawn twice.
      const seen = new Set(offset ? this.rows().map(r => r.id) : []);
      this.rows.set([...(offset ? this.rows() : []), ...page.data.filter(r => !seen.has(r.id))]);
      this.total.set(page.total);
      this.errors.set([]);
    } catch (e) {
      if (ask !== this.asked) return;
      this.errors.set(apiErrors(e));
      if (this.total() === null) this.total.set(this.rows().length);
    } finally {
      if (ask === this.asked) this.busy.set(false);
    }
  }

  /** Typed into, so it replaces the address rather than filling the history with letters. */
  protected search(value: string): void {
    samePage(this.router, this.route, { q: value || null });
  }

  protected roleName(role: AdminUser['role']): string {
    return ROLES[role];
  }

  /** Open the app as this login, for support; it is that login until you return to administration. */
  protected async impersonate(u: AdminUser): Promise<void> {
    const ok = await this.dialog.confirm({
      title: `Log in as «${u.name}»?`,
      details: [`You will see and change the records of ${u.clinic}, as ${u.email} does, until you return to administration.`],
      confirm: 'Log in as user',
    });
    if (!ok) return;
    this.opening.set(u.id);
    this.errors.set([]);
    try {
      await this.auth.impersonate(u.id);
      await this.router.navigate(['/']);
    } catch (e) {
      this.errors.set(apiErrors(e));
      this.opening.set(null);
    }
  }
}
