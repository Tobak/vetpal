import { Injectable, computed, inject, signal } from '@angular/core';
import { Api, Params } from '../../core/api';

/**
 * The administration section's own API, and the types its pages share.
 *
 * Everything here is **in English** and calls i18n.t() nowhere: the panel is
 * read by whoever runs VetPal and by no clinic, so there is nothing in it to
 * translate (the dictionary test skips pages/admin/ for exactly that reason —
 * see Tests\Unit\Http\Middleware\SetLocaleTest). Anything a clinic also reads
 * lives in shared/ and is translated like the rest of the app.
 *
 * The constants come down once (`GET /admin/bootstrap`, loaded by the shell)
 * and are held here, so a page of accounts carries rows and nothing else and
 * every page of the panel reads the same figures.
 */

/** One account: a clinic, never a colleague's login. The row the list draws and the account's own page. */
export interface Account {
  id: number; name: string; email: string; plan: string; active: boolean; is_admin: boolean; created_at: string;
  /** The day a cancelled subscription ends, and whether that day has passed. */
  ends_at: string | null; ended: boolean;
  /** The last day of the charging period running now; null for ours and for one that has ended. */
  period_until: string | null;
  owners: number; patients: number; appointments: number; storage_bytes: number; unread_messages: number;
  last_active: string | null;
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
   * records, plan or space of their own, so they get no row in the list and
   * are named on the clinic's instead.
   */
  people: { id: number; name: string; email: string; joined_at: string }[];
}

/** One login, for the Users page: a holder, a colleague they invited, or an administrator. */
export interface AdminUser {
  id: number; name: string; email: string;
  role: 'holder' | 'colleague' | 'admin';
  /** The account they work in (their own id for a holder) and what that practice is called. */
  clinic_id: number; clinic: string;
  /** Whether this login may sign in, and whether the practice it works in may. */
  active: boolean; clinic_active: boolean;
  created_at: string; last_active: string | null;
}

export interface Message {
  id: number; source: 'app' | 'landing'; category: string | null; name: string | null; email: string | null; phone: string | null;
  message: string; page: string | null; user_agent: string | null; app_version: string | null;
  status: 'unread' | 'read' | 'answered'; reply: string | null; replied_at: string | null; created_at: string;
  account_name: string | null; account_email: string | null; account_plan: string | null;
}

/** One line of an account's log: what changed, and what it came to a month afterwards. */
export interface AccountEvent {
  id: number; kind: string; from: string | null; to: string | null;
  monthly_rate_eur: number; by: string | null; by_self: boolean; at: string;
}

/** One of the packages of SMS we sell (plans.txt). */
export interface SmsPackage { sms: number; price_eur: number }

/** One channel's switches [354]: whether it sends, and to real recipients or the test one .env names. */
export interface ChannelDelivery {
  on: boolean;
  to: 'real' | 'test';
  /** Whether an administrator chose `to`, or it is still .env's say (test exactly while a destination is set). */
  chosen: boolean;
  test_destination: string | null;
  /** Nothing leaves: off, or «test» with no test destination. */
  blocked: boolean;
}

export interface Delivery {
  email: ChannelDelivery;
  sms: ChannelDelivery;
}

/** What is left of VetPal's own account with the SMS provider — no clinic's figure. */
export interface SmsCredits { configured: boolean; credits: number | null }

/** What the whole panel is built from, read once by its shell. */
export interface Bootstrap {
  plans: string[];
  plan_storage_gb: Partial<Record<string, number>>;
  plan_price_eur: Partial<Record<string, number>>;
  max_storage_gb: number;
  max_notes: number;
  block_gb: number;
  self_serve_blocks: number;
  block_price_eur: number;
  max_paid_blocks: number;
  sms_packages: SmsPackage[];
  max_sms: number;
  sorts: string[];
  page_size: number;
  message_categories: string[];
  message_sources: string[];
  grace_days: number;
  maintenance: boolean;
  single_session: boolean;
  registration: boolean;
  delivery: Delivery;
  unread: { app: number; landing: number };
}

/** What the panel falls back on until the shell's own read lands. */
const WAITING: Bootstrap = {
  plans: [], plan_storage_gb: {}, plan_price_eur: {}, max_storage_gb: 10000, max_notes: 2000,
  block_gb: 50, self_serve_blocks: 20, block_price_eur: 4, max_paid_blocks: 197,
  sms_packages: [], max_sms: 1000000, sorts: [], page_size: 25,
  message_categories: [], message_sources: ['app', 'landing'], grace_days: 60,
  maintenance: false, single_session: false, registration: false, unread: { app: 0, landing: 0 },
  delivery: {
    email: { on: true, to: 'real', chosen: false, test_destination: null, blocked: false },
    sms: { on: true, to: 'real', chosen: false, test_destination: null, blocked: false },
  },
};

@Injectable({ providedIn: 'root' })
export class AdminApi {
  private api = inject(Api);

  /** The constants, and whether they have arrived. */
  readonly bootstrap = signal<Bootstrap>(WAITING);
  readonly ready = signal(false);
  /** How many messages are unread, for the Messages link's badge; kept in step by every list that reads them. */
  readonly unread = computed(() => this.bootstrap().unread);

  /** Read once by the shell. Asked again only when something changes what it says. */
  async load(): Promise<void> {
    this.bootstrap.set(await this.api.get<Bootstrap>('admin/bootstrap'));
    this.ready.set(true);
  }

  /** The unread counts a messages list has just recounted, so the badge follows without another request. */
  setUnread(unread: { app: number; landing: number }): void {
    this.bootstrap.update(b => ({ ...b, unread }));
  }

  setMaintenance(on: boolean): void {
    this.bootstrap.update(b => ({ ...b, maintenance: on }));
  }

  setSingleSession(on: boolean): void {
    this.bootstrap.update(b => ({ ...b, single_session: on }));
  }

  setRegistration(on: boolean): void {
    this.bootstrap.update(b => ({ ...b, registration: on }));
  }

  setDelivery(delivery: Delivery): void {
    this.bootstrap.update(b => ({ ...b, delivery }));
  }

  accounts(params: Params): Promise<{ data: Account[]; total: number }> {
    return this.api.get('admin/accounts', params, true);
  }

  /** A page of logins, by name; `q` searches the name, the address and the practice. */
  users(params: Params): Promise<{ data: AdminUser[]; total: number }> {
    return this.api.get('admin/users', params, true);
  }

  account(id: number): Promise<Account> {
    return this.api.get<{ data: Account }>(`admin/accounts/${id}`).then(r => r.data);
  }

  /** Any of plan, ends_at, storage_limit, paid_blocks, notes, active, add_sms. The answer is the account as it now reads. */
  change(id: number, values: Record<string, unknown>): Promise<Account> {
    return this.api.patch<{ data: Account }>(`admin/accounts/${id}`, values).then(r => r.data);
  }

  log(id: number): Promise<AccountEvent[]> {
    return this.api.get<{ data: AccountEvent[] }>(`admin/accounts/${id}/log`).then(r => r.data);
  }

  messages(params: Params): Promise<{ data: Message[]; counts: Partial<Record<string, number>>;
    total: number; unread: { app: number; landing: number } }> {
    return this.api.get('admin/messages', params, true);
  }

  answer(id: number, values: { status?: string; reply?: string }): Promise<unknown> {
    return this.api.patch(`admin/messages/${id}`, values);
  }

  maintenance(on: boolean): Promise<{ maintenance: boolean; message: string }> {
    return this.api.patch('admin/maintenance', { on });
  }

  /** One login per account [285]: signing in anywhere ends the session before it. */
  singleSession(on: boolean): Promise<{ single_session: boolean; message: string }> {
    return this.api.patch('admin/single-session', { on });
  }

  /** Whether a new clinic may sign itself up at /sign-up. */
  registration(on: boolean): Promise<{ registration: boolean; message: string }> {
    return this.api.patch('admin/registration', { on });
  }

  /**
   * Our own balance with the SMS provider, asked of it live. `credits` is null
   * with no provider (`configured` false) and when the provider did not answer.
   * Background: the shell polls it, and a poll raises no loading screen.
   */
  smsCredits(): Promise<SmsCredits> {
    return this.api.get('admin/sms-credits', {}, true);
  }

  /** One channel's switches [354]; the answer is both channels as they now stand. */
  delivery(channel: 'email' | 'sms', values: { on?: boolean; to?: 'real' | 'test' }): Promise<{ delivery: Delivery }> {
    return this.api.patch('admin/delivery', { channel, ...values });
  }
}
