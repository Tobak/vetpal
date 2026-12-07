import { Injectable, effect, inject, signal } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { Api } from './api';
import { beginEarly, dashboardKey, earlyParam } from './early';
import { I18n, Lang } from './i18n';
import { SIGNED_IN_KEY } from './login-address';
import { Meta } from './meta';

export interface User {
  id: number;
  name: string;
  /**
   * What to call whoever is reading: their own, where `name` is the practice's
   * as often as a person's. Null until they have said so on their profile —
   * which is the normal state — and the dashboard's greeting then falls back
   * to `name`.
   */
  nickname: string | null;
  email: string;
  /** The language chosen for the account (the app opens in it anywhere); null: not chosen yet. */
  locale: Lang | null;
  /** The clinic's plan — a colleague invited into one has none of their own. */
  plan: 'trial' | 'basic' | 'clinic' | 'pro';
  /**
   * The clinic's subscription, if it has ended it (core/stopped.ts): the last
   * day it works, whether that day has passed, and the day its records are
   * kept until. All three null for a clinic that is not leaving.
   */
  ends_at: string | null;
  ended: boolean;
  keeps_until: string | null;
  /** Manages the accounts and reads the messages (/admin); has no clinic of its own. */
  is_admin: boolean;
  /**
   * Whether this is the account the clinic belongs to, rather than a colleague
   * invited into it. The money (plan, space, SMS, bills) and the clinic's people
   * are the owner's alone; the server refuses them to anyone else, and the
   * profile page draws them only for an owner.
   */
  is_owner: boolean;
  /**
   * **What the practice being worked in is called** [330]: the name it has
   * given itself, or the name on the account that holds it where it has not.
   * The one key the app reads for the clinic — the rail under whoever is
   * signed in, the head of the conversation — and it is read the same way by
   * the account holder and by a colleague invited in.
   */
  clinic: string;
  /**
   * Whether the dashboard draws the quick start (`shared/quick-start.ts`): the
   * account holder's, until they hide it. False for a colleague.
   */
  quick_start?: boolean;
  /**
   * The practice's letterhead: what it is called, where it is, how it is
   * reached and its ΑΦΜ. The clinic's, like its name — so everyone working in
   * it prints the same details — and what a printed prescription has to carry.
   * Each is null until the owner has filled it in on their settings page.
   *
   * `clinic_name` is what is **stored**, which is what the box on that page
   * shows: `clinic` above is what is shown everywhere else, and falls back to
   * the account's name. Only the account holder may write any of them.
   */
  practice: {
    clinic_name: string | null;
    address: string | null;
    town: string | null;
    postal_code: string | null;
    phone: string | null;
    vat_number: string | null;
  };
  /** Where the owners' portal is (the server's PORTAL_URL): what the clinic's poster code opens. */
  portal_url: string;
  /** Set while an administrator is viewing this account ("log in as"): who they are, so a banner can offer the way back. */
  impersonator?: { id: number; name: string };
}

/**
 * Session login (Sanctum SPA cookies). Each user has a clinic of their own,
 * so whenever the user changes, what the app cached of the previous one goes.
 */
@Injectable({ providedIn: 'root' })
export class Auth {
  private api = inject(Api);
  private meta = inject(Meta);
  private i18n = inject(I18n);
  /** undefined: not checked yet; null: signed out. */
  readonly user = signal<User | null | undefined>(undefined);

  /**
   * Why the server last said there was nobody signed in, where it said why
   * [285]: «elsewhere» — this account was signed in on another device and the
   * site allows one login each. Kept here because `check()` is the one call
   * the interceptor stays quiet about, so the guard behind it is what has to
   * carry the word to the login page.
   */
  readonly signedOut = signal<string | null>(null);

  constructor() {
    // What the next page load guesses before anybody is asked (core/login-address.ts).
    effect(() => {
      const user = this.user();
      if (user === undefined) return;
      try {
        if (user) localStorage.setItem(SIGNED_IN_KEY, '1');
        else localStorage.removeItem(SIGNED_IN_KEY);
      } catch {
        // Storage shut: every load guesses «signed out», and is put right.
      }
    });
  }

  async check(): Promise<boolean> {
    if (this.user() === undefined) {
      try {
        this.useLocaleOf((await this.api.get<{ user: User }>('user')).user);
      } catch (e) {
        this.signedOut.set(signedOutReason(e));
        this.user.set(null);
      }
    }
    return !!this.user();
  }

  /**
   * Read the signed-in user again, for a change the app itself has just made
   * to the account rather than to the person: the plan is on this payload
   * (it is the clinic's, not the row's — see AuthService::publicUser), so a
   * plan bought on the payment page would otherwise be the old one everywhere
   * it is shown until the next full load.
   *
   * check() won't do it: it reads only while nobody has been read yet.
   */
  async reread(): Promise<void> {
    try {
      this.useLocaleOf((await this.api.get<{ user: User }>('user')).user);
    } catch {
      // Left as it was: whether the session is still good is settled on every
      // navigation by the guards, not here.
    }
  }

  async login(email: string, password: string, remember: boolean): Promise<void> {
    await this.api.csrfCookie();
    this.signedIn((await this.api.post<{ user: User }>('login', { email, password, remember })).user);
  }

  /**
   * A new account with an empty clinic of its own. Nobody is signed in: the
   * address is sent a link to choose the password. The answer is the server's
   * sentence, the same for any address.
   */
  async register(account: { name: string; clinic_name: string; nickname: string; email: string }): Promise<string> {
    await this.api.csrfCookie();
    return (await this.api.post<{ message: string }>('register', account)).message;
  }

  /**
   * Open another account as an administrator ("log in as"), for support. Mints
   * a one-time token in the admin panel and spends it at once; from then on the
   * app is that account, with a banner (App shell) offering the way back.
   */
  async impersonate(accountId: number): Promise<void> {
    const { token } = await this.api.post<{ token: string }>(`admin/accounts/${accountId}/impersonate`, {});
    this.signedIn((await this.api.post<{ user: User }>('impersonate/start', { token })).user);
  }

  /**
   * Someone who has just accepted an invitation and been signed in by the
   * server (pages/join-page): take them up as the signed-in user, clearing
   * whatever the app had cached of anyone before them.
   */
  joinedClinic(user: User): void {
    this.signedIn(user);
  }

  /** Return from an impersonated account to the administrator's own. */
  async stopImpersonating(): Promise<void> {
    this.signedIn((await this.api.post<{ user: User }>('impersonate/stop', {})).user);
  }

  /**
   * Signs out. Handed `then` — the page load that takes the tab away — it
   * leaves what is on screen as it is and goes, rather than redrawing the
   * page signed out for the moment before it leaves, which was a flash [371].
   */
  async logout(then?: () => void): Promise<void> {
    try {
      // Leaving, it shows no arrows: the page goes as it is [373].
      await this.api.post('logout', {}, undefined, !!then);
    } finally {
      // Signing out by a page load never sets `user` to null, so the key the
      // next page guesses from (core/login-address.ts) is dropped here.
      try {
        localStorage.removeItem(SIGNED_IN_KEY);
      } catch {
        // Storage shut: nothing was kept.
      }
      if (then) {
        then();
      } else {
        this.meta.forgetAll();
        this.user.set(null);
      }
    }
  }

  /**
   * The account's name — the practice's or a person's, and what it prints —
   * and what to call the reader, which only ever greets them and may be left
   * empty. The email is not here: it is what the account signs in with.
   */
  async updateDetails(name: string, nickname: string): Promise<string> {
    const r = await this.api.put<{ user: User; message: string }>('user/details', { name, nickname });
    this.user.set(r.user);
    return r.message;
  }

  /**
   * The practice's letterhead — its own name [330] and what heads every
   * prescription the clinic prints. The clinic's own details, so the server
   * takes them only from the account the clinic belongs to, and the answer
   * carries `clinic` worked out afresh: the rail and the chat's head read the
   * new name as soon as this returns.
   */
  async updatePractice(practice: User['practice']): Promise<string> {
    const r = await this.api.put<{ user: User; message: string }>('user/practice', practice);
    this.user.set(r.user);
    return r.message;
  }

  /** A new password; the server signs out every other device. */
  async changePassword(currentPassword: string, password: string, confirmation: string): Promise<string> {
    return (await this.api.put<{ message: string }>('user/password',
      { current_password: currentPassword, password, password_confirmation: confirmation })).message;
  }

  /** Keep the language with the account (chosen with the flag or on the profile page). */
  async saveLocale(locale: Lang): Promise<void> {
    if (this.user() && this.user()!.locale !== locale) {
      this.user.set((await this.api.put<{ user: User }>('user/locale', { locale })).user);
    }
  }

  private signedIn(user: User): void {
    this.meta.forgetAll();
    this.useLocaleOf(user);
  }

  /** The account's language, if it has one, wins over this browser's. */
  private useLocaleOf(user: User): void {
    if (user.locale) {
      this.i18n.lang.set(user.locale);
    }
    this.user.set(user);
  }
}

/**
 * The administration pages: administrators only (the server checks too).
 *
 * Both of these take the Router **before** the await, and have to: `inject()`
 * answers only while a guard is running synchronously, so one called after an
 * await is an NG0203 — and a thrown guard is a navigation that fails silently
 * rather than the redirect it was written to be. It went unseen because the
 * two guards only reach that branch in the cases nobody tries: a clinic asking
 * for /admin, and an administrator landing on the clinic's own start page.
 */
export const adminGuard: CanActivateFn = async () => {
  const auth = inject(Auth);
  const router = inject(Router);

  return (await auth.check()) && auth.user()!.is_admin ? true : router.createUrlTree(['/']);
};

/** The clinic's start page: an administrator, who has no clinic, goes to the administration pages instead. */
export const clinicGuard: CanActivateFn = async () => {
  const auth = inject(Auth);
  const router = inject(Router);

  return (await auth.check()) && auth.user()!.is_admin ? router.createUrlTree(['/admin']) : true;
};

/**
 * To the login page with a real page load, never a route change: a browser's
 * password manager fills in — and offers to save — only a login form that was
 * in the page it parsed, not one a route change put there afterwards.
 */
/**
 * What a 401 says it was about, where it says anything [285]: the server puts
 * a `reason` on the body of the ones it can explain, and the login page turns
 * it into a sentence. Null for every other error, and for the plain «your
 * session ran out», which has nothing to add.
 */
export function signedOutReason(e: unknown): string | null {
  const reason = (e as { error?: { reason?: unknown } } | null)?.error?.reason;

  return typeof reason === 'string' && reason !== '' ? reason : null;
}

export function goToLogin(params: Record<string, string> = {}): void {
  const query = new URLSearchParams(params).toString();
  location.assign(new URL(`login${query ? '?' + query : ''}`, document.baseURI).href);
}

/** Pages behind login: otherwise go to the login page, then come back. */
export const authGuard: CanActivateFn = async (_route, state) => {
  const auth = inject(Auth);
  // While who is signed in is asked, what comes after it is asked too
  // (core/early.ts): the table definitions the root route resolves, and the
  // start page's own data, which is where a login lands.
  inject(Meta).load().catch(() => undefined);
  const api = inject(Api);
  const [date, vet] = [earlyParam(state.url, 'date'), earlyParam(state.url, 'vet')];
  beginEarly(state.url, '', dashboardKey(date, vet), () => api.get('dashboard', { date, vet }));
  if (await auth.check()) {
    return true;
  }
  const reason = auth.signedOut();
  goToLogin({ return: state.url, ...(reason ? { expired: reason } : {}) });

  return false;
};
