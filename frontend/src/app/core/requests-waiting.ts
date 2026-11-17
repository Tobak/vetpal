import { Injectable, computed, inject, signal } from '@angular/core';
import { Api } from './api';
import { Auth } from './auth';
import { stopped } from './stopped';

/**
 * How many appointment requests the clinic has not answered — the number on
 * the navbar's badge, and nothing else.
 *
 * It is a service and not a page's own state because the badge is on the
 * **menu**, which is on every page: a count fetched by the dashboard would be
 * right on the dashboard and stale everywhere else, which is the one place a
 * badge must not be wrong.
 *
 * Three things keep it fresh, in order of how much they cost:
 *
 *   nothing at all — the dashboard already reads the queue with its own page,
 *     and hands the number over through `set()`. A clinic sitting on the
 *     dashboard never pays for this service twice.
 *   a refresh on the acts that change it — booking one from the calendar,
 *     declining one, a page the clinic answers on.
 *   a slow poll (`core/poll.ts`), for the owner who asks while the clinic is
 *     looking at some other page. Worth paying for only because the answer is
 *     the cheapest question in the app: one indexed COUNT over
 *     (user_id, status, preferred_date) and no joins, which is less than the
 *     single-row lookup `poll.ts` already calls cheap.
 *
 * Nobody without a queue ever asks: an administrator has no clinic, a signed
 * out reader has no bar, and a clinic that has stopped reaches no route of
 * its records (the server would answer 403, and `mine` is the same rule from
 * this end — see `core/stopped.ts`).
 */
@Injectable({ providedIn: 'root' })
export class RequestsWaiting {
  /**
   * The one table this counts. `app.ts` draws the badge on that menu item and
   * `changed()` below answers for writes to it, so the name is here once
   * rather than in each of them.
   */
  static readonly TABLE = 'appointment_requests';

  private api = inject(Api);
  private auth = inject(Auth);

  /** What the badge draws; 0 draws nothing at all. */
  readonly count = signal(0);

  /**
   * Whether this reader has a queue to count. Read by the app before asking
   * and by the badge before drawing, so neither has its own version of it.
   */
  readonly mine = computed(() => {
    const user = this.auth.user();

    return !!user && !user.is_admin && !stopped(user);
  });

  /**
   * Ask the server. In the background (`Api`'s third argument), so the
   * loading bar never moves for a badge: nobody asked for this and nobody is
   * waiting on it.
   *
   * A failure leaves the last number standing and says nothing. A badge is
   * not worth an error message, and a count that is a minute old is a far
   * better answer than a bar that flickers to nothing whenever a request
   * fails.
   */
  async refresh(): Promise<void> {
    if (!this.mine()) {
      this.count.set(0);

      return;
    }
    try {
      const r = await this.api.get<{ count: number }>('appointment-requests/waiting', {}, true);
      this.count.set(r.count);
    } catch {
      // The badge keeps the number it had; see above.
    }
  }

  /** The number a page has already been given, so it is not asked for twice. */
  set(count: number): void {
    this.count.set(count);
  }

  /**
   * A record of `table` has just been written or deleted in here, so the
   * number may have moved: it is read again where that table is the one it
   * counts, and nothing happens for any other.
   *
   * It is called from the two seams every write goes through — the save
   * (`pages/edit-page.ts`) and the delete (`core/record-delete.ts`), beside
   * the dropdown caches being dropped there — because the three things that
   * move this count from **inside** the clinic are all one of those: an ask
   * answered on its own card (its status leaves «pending»), a pending one
   * deleted, and a new one the clinic typed in itself. A delete says every
   * table it cascaded into, so an owner or a pet taken away moves the badge
   * too, their asks going with them. What arrives from **outside** — the
   * owner's own asks and withdrawals — is what the poll above is for, and
   * the dashboard hands its own number over through `set()`.
   */
  changed(table: string): void {
    if (table === RequestsWaiting.TABLE) {
      void this.refresh();
    }
  }
}
