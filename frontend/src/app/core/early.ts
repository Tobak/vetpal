import { inject } from '@angular/core';
import { Router } from '@angular/router';

/**
 * A page's first read, begun **beside** the sign-in check rather than after it.
 *
 * A login is a form post ending in a page load (pages/login-page.ts), and the
 * app it lands on used to ask its questions one after the other: who is signed
 * in, then the table definitions (the root route's resolver), then the page's
 * own data — each waiting for the one before, and on a phone each a round trip
 * of its own. None of them depends on another's answer, only on the session,
 * so the guards start the page's read while they are still asking who it is,
 * and the page takes the answer already on its way.
 *
 * Only on the **first** navigation of a page load, which is the one a login
 * lands on: later ones read as they always did. An answer is taken once, and
 * only while fresh — one begun for a page a guard then sent elsewhere (an
 * administrator at the start page) must not stand in for a later read. A read
 * for somebody signed out is a 401 that nobody takes; the interceptor only
 * acts on one while a user is known (core/http.ts).
 */

/** How long a begun read may wait for its page, in ms. */
const FRESH_MS = 15_000;

const kept = new Map<string, { at: number; answer: Promise<unknown> }>();

/** Begin `read` under `key`, if this is the page load's first navigation and the target is `path`. */
export function beginEarly<T>(url: string, path: string, key: string, read: () => Promise<T>): void {
  const router = inject(Router);
  if (router.navigated) return;
  const tree = router.parseUrl(url);
  const at = tree.root.children['primary']?.segments.map(s => s.path).join('/') ?? '';
  if (at !== path || kept.has(key)) return;
  const answer = read();
  answer.catch(() => undefined); // taken by nobody, or rejected for the taker to handle
  kept.set(key, { at: Date.now(), answer });
}

/** The read begun under `key`, once, if it is still fresh; undefined otherwise. */
export function takeEarly<T>(key: string): Promise<T> | undefined {
  const begun = kept.get(key);
  kept.delete(key);

  return begun && Date.now() - begun.at < FRESH_MS ? (begun.answer as Promise<T>) : undefined;
}

/** What the start page's read is kept under: its day and its vet (pages/dashboard-page.ts). */
export function dashboardKey(date: string, vet: string): string {
  return `dashboard?date=${date}&vet=${vet}`;
}

/** What the portal's first page read is kept under (portal/portal-home.ts). */
export const PORTAL_HOME_KEY = 'portal/pets';

/** The query parameter of a URL as the router reads it, '' when absent. */
export function earlyParam(url: string, name: string): string {
  return inject(Router).parseUrl(url).queryParamMap.get(name) ?? '';
}
