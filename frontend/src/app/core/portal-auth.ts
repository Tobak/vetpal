import { Injectable, inject, signal } from '@angular/core';
import { CanActivateFn } from '@angular/router';
import { Api } from './api';
import { PORTAL_HOME_KEY, beginEarly } from './early';
import { I18n, Lang } from './i18n';
import { portalPage, portalRoute } from './portal-host';

/** Whoever is signed in to the owners' portal — an animal's owner, in no clinic at all. */
export interface PortalUser {
  id: number;
  name: string;
  email: string;
  /** The language they read the portal in; null: not chosen yet, so this browser's. */
  locale: Lang | null;
  /**
   * The public half of the key a browser needs before it may subscribe to
   * push notifications (core/push.ts), or null where the server has none
   * configured — in which case the settings page draws no card at all rather
   * than a switch that could do nothing. It is public by its nature: every
   * subscriber is handed the same one.
   */
  push_key: string | null;
}

/**
 * The owners' portal's own session, beside the clinic's (core/auth.ts) and
 * never the same one: the server keeps them on two guards, so a clinic's
 * login reaches nothing here and an owner's nothing there. The same person
 * may be signed in as both — a vet is a client of another practice.
 *
 * Everything the portal reads goes through /portal/*, and all of it is
 * read-only: there is no method here, and no route on the server, that writes
 * into a clinic's records.
 */
@Injectable({ providedIn: 'root' })
export class PortalAuth {
  private api = inject(Api);
  private i18n = inject(I18n);

  /** undefined: not asked yet; null: signed out. */
  readonly user = signal<PortalUser | null | undefined>(undefined);

  async check(): Promise<boolean> {
    if (this.user() === undefined) {
      try {
        this.signedIn((await this.api.get<{ user: PortalUser }>('portal/me')).user);
      } catch {
        this.user.set(null);
      }
    }
    return !!this.user();
  }

  /** «Send me a link»: the whole of signing up, and of a forgotten password. */
  async requestLink(email: string): Promise<string> {
    await this.api.csrfCookie();
    return (await this.api.post<{ message: string }>('portal/password-link', { email })).message;
  }

  /** What a link is for (a read: it spends nothing). */
  look(token: string): Promise<{ email: string; exists: boolean; name: string }> {
    return this.api.get<{ email: string; exists: boolean; name: string }>(`portal/password/${encodeURIComponent(token)}`);
  }

  /** Choose a password: the account is made (or given a new one) and signed in. */
  async setPassword(token: string, name: string, password: string, confirmation: string): Promise<void> {
    await this.api.csrfCookie();
    this.signedIn((await this.api.post<{ user: PortalUser }>(`portal/password/${encodeURIComponent(token)}`,
      { name, password, password_confirmation: confirmation })).user);
  }

  async login(email: string, password: string): Promise<void> {
    await this.api.csrfCookie();
    this.signedIn((await this.api.post<{ user: PortalUser }>('portal/login', { email, password })).user);
  }

  /** Taken up as signed in after the server did it (the password page, the form post). */
  signedInAs(user: PortalUser): void {
    this.signedIn(user);
  }

  /**
   * Signs out. Handed `then` — the page load that takes the tab away — it
   * leaves what is on screen as it is and goes, rather than redrawing the
   * page signed out for the moment before it leaves, which was a flash [371].
   */
  async logout(then?: () => void): Promise<void> {
    try {
      // Leaving, it shows no arrows: the page goes as it is [373].
      await this.api.post('portal/logout', {}, undefined, !!then);
    } finally {
      if (then) {
        then();
      } else {
        this.user.set(null);
      }
    }
  }

  async updateName(name: string): Promise<string> {
    const r = await this.api.put<{ user: PortalUser; message: string }>('portal/me', { name });
    this.user.set(r.user);
    return r.message;
  }

  /** Keep the language with the account, as a clinic's own settings do. */
  async saveLocale(locale: Lang): Promise<void> {
    if (this.user() && this.user()!.locale !== locale) {
      this.user.set((await this.api.put<{ user: PortalUser }>('portal/me/locale', { locale })).user);
    }
  }

  async changePassword(currentPassword: string, password: string, confirmation: string): Promise<string> {
    return (await this.api.put<{ message: string }>('portal/me/password',
      { current_password: currentPassword, password, password_confirmation: confirmation })).message;
  }

  /** Close the way in. Nothing of a clinic's records is touched by it. */
  async closeAccount(): Promise<string> {
    const message = (await this.api.delete<{ message: string }>('portal/me')).message;
    this.user.set(null);
    return message;
  }

  /** The account's language, if it has one, wins over this browser's. */
  private signedIn(user: PortalUser): void {
    if (user.locale) {
      this.i18n.lang.set(user.locale);
    }
    this.user.set(user);
  }
}

/**
 * To the portal's login page with a real page load, never a route change: a
 * password manager fills in — and offers to save — only a login form that was
 * in the page it parsed (the same reason core/auth.ts's goToLogin exists).
 */
export function goToPortalLogin(params: Record<string, string> = {}): void {
  const query = new URLSearchParams(params).toString();
  location.assign(new URL(`${portalPage('login')}${query ? '?' + query : ''}`, document.baseURI).href);
}

/**
 * The portal's pages: otherwise to its login page, then back here. The page
 * they were headed for is sent as the route table has it (portalRoute), since
 * it travels through the backend's own form post, which answers in terms of
 * /portal (LoginController::portalWanted) and not of the shorter address the
 * portal's own name shows.
 */
export const portalGuard: CanActivateFn = async (_route, state) => {
  // The portal's first page read while who is signed in is asked (core/early.ts).
  const api = inject(Api);
  beginEarly(state.url, 'portal', PORTAL_HOME_KEY, () => api.get('portal/pets'));
  if (await inject(PortalAuth).check()) {
    return true;
  }
  goToPortalLogin({ return: portalRoute(state.url) });

  return false;
};
