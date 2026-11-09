import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router } from '@angular/router';
import { apiErrors } from '../../core/api';
import { Spinner } from '../../shared/icons';
import { PLAN_NAMES } from '../../shared/plans';
import { AdminApi, Message } from './admin-api';

const STATUSES = ['unread', 'read', 'answered'] as const;
const STATUS_LABEL: Record<string, string> = { unread: 'Unread', read: 'Read', answered: 'Answered' };
const BADGE: Record<string, string> = { unread: 'text-bg-danger', read: 'text-bg-secondary', answered: 'text-bg-success' };
const CATEGORIES: Partial<Record<string, string>> = {
  suggestion: 'Suggestion', problem: 'Problem', question: 'Question', account: 'Account / payment', other: 'Other',
};
const SOURCE_LABEL: Partial<Record<string, string>> = { app: 'From the app', landing: 'From the landing page' };

/**
 * /admin/messages — what people have sent us, from inside the app and from the
 * landing page's contact form, in **one** list.
 *
 * The two used to be tabs, which meant a question from the landing page and a
 * problem from a clinic were never read in the same pass even though they are
 * answered in the same ten minutes. The source is a filter now, like the
 * status, and both ride in the URL with the search and the page.
 *
 * An answer to an app message shows to that account under Help & feedback and
 * marks the message answered. A landing-page message has no account to show it
 * to, so it is marked by hand and answered by mail or by phone.
 */
@Component({
  selector: 'app-admin-messages',
  imports: [Spinner],
  template: `
    <div class="admin-filters">
      <input type="search" class="form-control form-control-sm admin-search" [value]="q()"
             placeholder="Search a message, a sender, an answer…" aria-label="Search the messages"
             (input)="search($any($event.target).value)">
      <div class="btn-group btn-group-sm" role="group" aria-label="Source">
        <button type="button" [class]="source() === '' ? 'btn btn-primary' : 'btn btn-outline-secondary'"
                (click)="set({ source: null, offset: null })">Both</button>
        <button type="button" [class]="source() === 'app' ? 'btn btn-primary' : 'btn btn-outline-secondary'"
                (click)="set({ source: 'app', offset: null })">
          App @if (admin.unread().app) { <span class="badge text-bg-danger">{{ admin.unread().app }}</span> }
        </button>
        <button type="button" [class]="source() === 'landing' ? 'btn btn-primary' : 'btn btn-outline-secondary'"
                (click)="set({ source: 'landing', offset: null })">
          Landing @if (admin.unread().landing) { <span class="badge text-bg-danger">{{ admin.unread().landing }}</span> }
        </button>
      </div>
      <div class="btn-group btn-group-sm" role="group" aria-label="Status">
        <button type="button" [class]="status() === '' ? 'btn btn-primary' : 'btn btn-outline-secondary'"
                (click)="set({ status: null, offset: null })">All ({{ total() }})</button>
        @for (s of statuses; track s) {
          <button type="button" [class]="status() === s ? 'btn btn-primary' : 'btn btn-outline-secondary'"
                  (click)="set({ status: s, offset: null })">{{ statusLabel[s] }} ({{ counts()[s] ?? 0 }})</button>
        }
      </div>
      @if (busy() && rows() !== null) {
        <span role="status" aria-label="Loading"><app-spinner /></span>
      }
    </div>

    @for (e of errors(); track $index) { <div class="alert alert-danger">{{ e }}</div> }

    @for (m of rows() ?? []; track m.id) {
      <div class="card card-body mb-2 admin-message" [class.unread]="m.status === 'unread'">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
          <span class="badge" [class]="badge[m.status]">{{ statusLabel[m.status] }}</span>
          <span class="badge text-bg-light border">{{ sourceLabel[m.source] ?? m.source }}</span>
          @if (m.category) { <span class="badge text-bg-light border">{{ categories[m.category] ?? m.category }}</span> }
          @if (m.source === 'app') {
            <strong>{{ m.account_name ?? 'Deleted account' }}</strong>
            @if (m.account_email) { <span class="muted small">{{ m.account_email }} · {{ planName(m.account_plan ?? '') }}</span> }
          }
          <span class="ms-auto muted small text-nowrap">{{ m.created_at.slice(0, 16) }}</span>
        </div>
        <!-- The sender, always: name and phone (– when not given), email for the landing page. -->
        <div class="admin-sender small mb-1">
          <span><span class="muted">Name:</span> {{ m.name || '–' }}</span>
          <span><span class="muted">Phone:</span>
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
          <div class="admin-reply mt-2"><strong>Answer</strong>
            <span class="muted small">{{ m.replied_at?.slice(0, 16) }}</span><div>{{ m.reply }}</div></div>
        }
        <div class="d-flex flex-wrap gap-2 mt-2">
          @if (m.status === 'unread') {
            <button type="button" class="btn btn-sm btn-outline-secondary" [disabled]="saving() === m.id"
                    (click)="answer(m, { status: 'read' })">Mark as read</button>
          } @else {
            <button type="button" class="btn btn-sm btn-outline-secondary" [disabled]="saving() === m.id"
                    (click)="answer(m, { status: 'unread' })">Mark as unread</button>
          }
          @if (m.status !== 'answered') {
            <button type="button" class="btn btn-sm btn-outline-success" [disabled]="saving() === m.id"
                    (click)="answer(m, { status: 'answered' })">Mark as answered</button>
          }
          @if (m.source === 'app') {
            <button type="button" class="btn btn-sm btn-outline-primary"
                    (click)="replying.set(replying() === m.id ? null : m.id)">Answer…</button>
          }
        </div>
        @if (replying() === m.id) {
          <form class="mt-2" (submit)="$event.preventDefault(); answer(m, { reply: reply.value }); reply.value = ''">
            <textarea #reply class="form-control mb-2" rows="3" maxlength="5000" required aria-label="Answer"
                      placeholder="The account sees it under Help &amp; feedback.">{{ m.reply ?? '' }}</textarea>
            <button class="btn btn-sm btn-primary" type="submit" [disabled]="saving() === m.id">Send answer</button>
          </form>
        }
      </div>
    } @empty {
      <p class="muted">
        @if (rows() === null) { Loading… } @else if (q() || status() || source()) { Nothing matches. } @else { No messages. }
      </p>
    }

    @if (pages() > 1) {
      <nav class="admin-pager" aria-label="Pages">
        <button type="button" class="btn btn-sm btn-outline-secondary" [disabled]="offset() <= 0"
                (click)="step(-1)">‹ Previous</button>
        <span class="muted small">Page {{ page() }} of {{ pages() }}</span>
        <button type="button" class="btn btn-sm btn-outline-secondary" [disabled]="page() >= pages()"
                (click)="step(1)">Next ›</button>
      </nav>
    }
  `,
})
export class AdminMessages {
  protected admin = inject(AdminApi);
  private router = inject(Router);
  private route = inject(ActivatedRoute);

  protected readonly statuses = STATUSES;
  protected readonly statusLabel = STATUS_LABEL;
  protected readonly badge = BADGE;
  protected readonly categories = CATEGORIES;
  protected readonly sourceLabel = SOURCE_LABEL;
  /** How many a page holds. Messages are long, so fewer of them than accounts. */
  private readonly perPage = 20;

  private query = toSignal(this.route.queryParamMap, { requireSync: true });
  protected q = computed(() => this.query().get('q') ?? '');
  protected source = computed(() => this.query().get('source') ?? '');
  protected status = computed(() => this.query().get('status') ?? '');
  protected offset = computed(() => Math.max(0, Number(this.query().get('offset') ?? 0) || 0));

  protected rows = signal<Message[] | null>(null);
  protected counts = signal<Partial<Record<string, number>>>({});
  protected total = signal(0);
  protected busy = signal(false);
  protected saving = signal<number | null>(null);
  protected replying = signal<number | null>(null);
  protected errors = signal<string[]>([]);

  protected pages = computed(() => Math.max(1, Math.ceil(this.total() / this.perPage)));
  protected page = computed(() => Math.floor(this.offset() / this.perPage) + 1);

  constructor() {
    effect(() => {
      const params = { source: this.source(), status: this.status(), q: this.q(),
        offset: this.offset(), limit: this.perPage };
      untracked(() => this.load(params));
    });
  }

  private async load(params: Record<string, string | number>): Promise<void> {
    this.busy.set(true);
    try {
      const page = await this.admin.messages(params);
      this.rows.set(page.data);
      this.counts.set(page.counts);
      this.total.set(page.total);
      // The links' badge follows without a second request.
      this.admin.setUnread(page.unread);
      this.errors.set([]);
    } catch (e) {
      this.errors.set(apiErrors(e));
      this.rows.set(this.rows() ?? []);
    } finally {
      this.busy.set(false);
    }
  }

  /** Typed into, so it replaces the address rather than filling the history with letters. */
  protected search(value: string): void {
    this.router.navigate([], { relativeTo: this.route, queryParamsHandling: 'merge', replaceUrl: true,
      queryParams: { q: value || null, offset: null } });
  }

  protected set(params: Record<string, string | number | null>): void {
    this.router.navigate([], { relativeTo: this.route, queryParams: params, queryParamsHandling: 'merge' });
  }

  protected step(by: number): void {
    this.set({ offset: Math.max(0, this.offset() + by * this.perPage) });
  }

  protected async answer(m: Message, values: { status?: string; reply?: string }): Promise<void> {
    this.saving.set(m.id);
    this.errors.set([]);
    try {
      await this.admin.answer(m.id, values);
      this.replying.set(null);
      // The counts and the badges move with it, so the page is read again.
      await this.load({ source: this.source(), status: this.status(), q: this.q(),
        offset: this.offset(), limit: this.perPage });
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.saving.set(null);
    }
  }

  /** Where an app message was sent from: the page, the app's version, the browser. */
  protected context(m: Message): string {
    return [m.page, m.app_version ? 'v' + m.app_version : null, m.user_agent].filter(x => !!x).join(' · ');
  }

  protected planName(plan: string): string {
    return PLAN_NAMES[plan] ?? plan;
  }
}
