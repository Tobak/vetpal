import { Injectable, computed, inject, signal } from '@angular/core';
import { Api } from './api';
import { Auth } from './auth';
import { stopped } from './stopped';

/**
 * The numbers on the menu's badges — the appointment requests the clinic has
 * not answered, and the animals in the ward right now — and nothing else.
 *
 * It is a service and not a page's own state because the badges are on the
 * **menu**, which is on every page: a count fetched by the dashboard would be
 * right on the dashboard and stale everywhere else, which is the one place a
 * badge must not be wrong.
 *
 * **What earns a badge** is a list that can be right and longer than the
 * reader last saw it. Two are: the owners' asks, which somebody *outside* the
 * clinic creates [198], and the ward, which a colleague on another device
 * admits to and discharges from — a clinic's people share its records
 * (`Tenant`), so «how many are in» is never only this browser's doing, and it
 * is the one number a ward is read for. Every other list is as long as this
 * reader last made it, and a badge on it would say nothing.
 *
 * Both numbers come in **one** answer (`GET /nav-counts`), not one request per
 * badge: this is read by every open page on a timer, so a route per badge
 * would put another round trip on that timer for every badge ever added.
 *
 * Three things keep them fresh, in order of how much they cost:
 *
 *   nothing at all — the dashboard already reads both the queue and the ward
 *     board with its own page, and hands the numbers over through `set()`. A
 *     clinic sitting on the dashboard never pays for them twice.
 *   a refresh on the acts that change them — booking an ask from the
 *     calendar, declining one, admitting or discharging an animal, a page the
 *     clinic answers on (`changed()` below, called from the two seams every
 *     write goes through).
 *   a slow poll (`core/poll.ts`), for the owner who asks and the colleague who
 *     discharges while this reader is looking at some other page. Worth paying
 *     for only because the answer is the cheapest question in the app: two
 *     indexed COUNTs over (user_id, status) and no joins, which together are
 *     less than the single-row lookup `poll.ts` already calls cheap.
 *
 * Nobody without a clinic ever asks: an administrator has no records, a signed
 * out reader has no menu, and a clinic that has stopped reaches no route of
 * its records (the server would answer 403, and `mine` is the same rule from
 * this end — see `core/stopped.ts`).
 */
@Injectable({ providedIn: 'root' })
export class NavCounts {
  /**
   * The tables that carry a number, in the order the answer names them.
   * `app.ts` draws a badge wherever the menu reaches one of these and
   * `changed()` below answers for writes to them, so the names are here once
   * rather than in each of them.
   */
  static readonly TABLES = ['appointment_requests', 'hospitalizations'];

  private api = inject(Api);
  private auth = inject(Auth);

  /** What the badges draw, by table. A missing or 0 count draws nothing. */
  private counts = signal<Record<string, number>>({});

  /**
   * Whether this reader has counts to draw. Read by the app before asking and
   * by the badges before drawing, so neither has its own version of it.
   */
  readonly mine = computed(() => {
    const user = this.auth.user();

    return !!user && !user.is_admin && !stopped(user);
  });

  /** One table's number, 0 where there is none. */
  count(table: string): number {
    return this.counts()[table] ?? 0;
  }

  /**
   * Ask the server. In the background (`Api`'s third argument), so the
   * loading bar never moves for a badge: nobody asked for this and nobody is
   * waiting on it.
   *
   * A failure leaves the last numbers standing and says nothing. A badge is
   * not worth an error message, and a count that is a minute old is a far
   * better answer than a bar that flickers to nothing whenever a request
   * fails.
   */
  async refresh(): Promise<void> {
    if (!this.mine()) {
      this.counts.set({});

      return;
    }
    try {
      this.counts.set(await this.api.get<Record<string, number>>('nav-counts', {}, true));
    } catch {
      // The badges keep the numbers they had; see above.
    }
  }

  /**
   * A number a page has already been given, so it is not asked for twice.
   * One table at a time, because the dashboard works its two out in two
   * different blocks and a page that knows one of them must not blank the
   * other by handing over a whole object.
   */
  set(table: string, count: number): void {
    this.counts.update(c => ({ ...c, [table]: count }));
  }

  /**
   * A record of `table` has just been written or deleted in here, so a number
   * may have moved: they are read again where that table is one of ours, and
   * nothing happens for any other.
   *
   * It is called from the two seams every write goes through — the save
   * (`pages/edit-page.ts`) and the delete (`core/record-delete.ts`), beside
   * the dropdown caches being dropped there — because everything that moves
   * these counts from **inside** the clinic is one of those: an ask answered
   * on its own card (its status leaves «pending»), a pending one deleted, a
   * new one the clinic typed in itself; an animal admitted, a stay deleted,
   * and a stay whose status leaves «in hospital» or comes back to it, which is
   * an ordinary save of that field like any other. A delete says every table
   * it cascaded into, so an owner or a pet taken away moves both badges too,
   * their asks and their stays going with them. What arrives from **outside** —
   * the owners' own asks and withdrawals, and whatever a colleague is doing on
   * another device — is what the poll above is for, and the dashboard hands
   * its own numbers over through `set()`.
   */
  changed(table: string): void {
    if (NavCounts.TABLES.includes(table)) {
      void this.refresh();
    }
  }
}
