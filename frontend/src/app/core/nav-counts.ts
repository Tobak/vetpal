import { Injectable, computed, inject, signal } from '@angular/core';
import type { SpaceUsed } from '../shared/plans';
import { Api } from './api';
import { Auth } from './auth';
import { stopped } from './stopped';

/**
 * What the navbar draws, in one answer (`GET /nav-counts`):
 *
 *   the **badges** on the menu's items — the appointment requests the clinic
 *     has not answered, and the animals in the ward right now;
 *   the **meters** in the bar [326] — how full the clinic's file space is,
 *     and how many SMS it has left to send;
 *   the **conversation**'s unread figure [327] — what this reader has not
 *     read of what the clinic's own people have said.
 *
 * It is a service and not a page's own state because all of it is on the
 * **frame**, which is on every page: a figure fetched by the dashboard would
 * be right on the dashboard and stale everywhere else, which is the one place
 * a badge or a meter must not be wrong.
 *
 * **What earns a badge** is a list that can be right and longer than the
 * reader last saw it. Two are: the owners' asks, which somebody *outside* the
 * clinic creates [198], and the ward, which a colleague on another device
 * admits to and discharges from — a clinic's people share its records
 * (`Tenant`), so «how many are in» is never only this browser's doing, and it
 * is the one number a ward is read for. Every other list is as long as this
 * reader last made it, and a badge on it would say nothing.
 *
 * **What earns a meter** is a figure that decides whether the next thing the
 * clinic tries will work at all — an upload is refused when the space is
 * full, an owner cannot be told by SMS with nothing left to send — and that
 * has somewhere to be **fixed**. Both are the clinic owner's: the server
 * hands a colleague `null` for each, because the meters are the way to the
 * form that buys more and that form is the account holder's alone.
 *
 * **The chat's figure is the one thing here about the reader** and not about
 * the practice: two people of the same clinic are behind on different things.
 * It is `null` by the meters' own rule where there is nobody to talk to, so
 * one test — «did the server give me a figure?» — decides whether the button
 * and the dock exist at all, and the browser keeps no second opinion.
 *
 * Everything comes in **one** answer, not one request per figure: this is
 * read by every open page on a timer, so a route apiece would put another
 * round trip on that timer for every figure ever added.
 *
 * Three things keep them fresh, in order of how much they cost:
 *
 *   nothing at all — the dashboard already reads the queue, the ward board
 *     and the space summary with its own page, and hands the figures over
 *     through `set()` / `setSpace()`. A clinic sitting on the dashboard never
 *     pays for them twice; `core/chat.ts` does the same with `setChat()`,
 *     and far oftener, since the dock reads the room every few seconds.
 *   a refresh on the acts that change them — booking an ask from the
 *     calendar, declining one, admitting or discharging an animal
 *     (`changed()`, called from the two seams every write goes through), a
 *     message sent (`sent()`) and a file uploaded or deleted (`filesMoved()`).
 *   a slow poll (`core/poll.ts`), for the owner who asks and the colleague who
 *     discharges, sends or uploads while this reader is looking at some other
 *     page. Worth paying for only because the answer is the cheapest question
 *     in the app: two indexed COUNTs over (user_id, status), a primary-key
 *     lookup for the SMS and one SUM over this clinic's own files — no joins,
 *     and the space is the very read the dashboard makes on every load.
 *
 * Nobody without a clinic ever asks: an administrator has no records, a signed
 * out reader has no menu, and a clinic that has stopped reaches no route of
 * its records (the server would answer 403, and `mine` is the same rule from
 * this end — see `core/stopped.ts`).
 */

/** The answer, as `App\Http\Controllers\Api\NavCountController` writes it. */
interface NavAnswer {
  appointment_requests?: number;
  /** Orders from the owners' portal nobody has answered. */
  product_orders?: number;
  hospitalizations?: number;
  /** How full the clinic is; null for anyone but its owner. */
  space?: SpaceUsed | null;
  /** How many SMS it has left; null for anyone but its owner. */
  sms?: number | null;
  /** Messages this reader has not read; null where there is nobody to talk to. */
  chat?: number | null;
  /** How often this practice has told an owner anything [333]; drawn nowhere. */
  told?: number | null;
  /** What the others in the practice did that this reader has not seen [342]; null in a practice of one. */
  activity?: number | null;
}

@Injectable({ providedIn: 'root' })
export class NavCounts {
  /**
   * The tables that carry a number, in the order the answer names them.
   * `app.ts` draws a badge wherever the menu reaches one of these and
   * `changed()` below answers for writes to them, so the names are here once
   * rather than in each of them.
   */
  static readonly TABLES = ['appointment_requests', 'product_orders', 'hospitalizations'];

  private api = inject(Api);
  private auth = inject(Auth);

  /** What the badges draw, by table. A missing or 0 count draws nothing. */
  private counts = signal<Record<string, number>>({});
  /** What the two meters draw; null while nothing has arrived, and for anyone but the owner. */
  private spaceUsed = signal<SpaceUsed | null>(null);
  private smsLeft = signal<number | null>(null);
  /** And the conversation's figure; null while nothing has arrived, and in a practice of one. */
  private chatUnread = signal<number | null>(null);
  /**
   * And how often anybody here has told an owner anything [333] — the one
   * figure in this answer that is **never drawn**. It is a number to compare
   * with itself: `core/told-watch.ts` re-reads a page when it has moved, so a
   * message one colleague sends stops being offered on everybody else's
   * screen. Null until the first answer, which is «we do not know yet» and
   * not «nothing has been sent».
   */
  private toldCount = signal<number | null>(null);
  /**
   * And the activity log's figure [342]: what the **others** in the practice
   * did since this reader last looked. `null` by the chat's rule where there
   * is nobody else, and that is also what decides whether its button exists.
   */
  private activityUnseen = signal<number | null>(null);

  /**
   * Whether this reader has counts to draw. Read by the app before asking and
   * by the badges before drawing, so neither has its own version of it.
   */
  readonly mine = computed(() => {
    const user = this.auth.user();

    return !!user && !user.is_admin && !stopped(user);
  });

  /** How full the clinic's space is, as the settings card and the dashboard read it. */
  readonly space = this.spaceUsed.asReadonly();
  /** How many SMS it has left to send. */
  readonly sms = this.smsLeft.asReadonly();
  /**
   * Unread messages in the clinic's conversation [327] — **this reader's**
   * own figure and not the practice's, since it is their reading that is
   * being counted. `null` is the server saying there is no room at all: a
   * practice of one person has nobody to talk to, and the bar's button and
   * the dock are both drawn from this.
   */
  readonly chat = this.chatUnread.asReadonly();
  /**
   * How often this practice has told an owner anything [333]. Watched, never
   * shown — see `core/told-watch.ts`, which is the only thing that reads it.
   */
  readonly told = this.toldCount.asReadonly();
  /** What the others did that this reader has not seen [342]; null where there are no others. */
  readonly activity = this.activityUnseen.asReadonly();

  /** One table's number, 0 where there is none. */
  count(table: string): number {
    return this.counts()[table] ?? 0;
  }

  /**
   * Ask the server. In the background (`Api`'s third argument), so the
   * loading bar never moves for a badge: nobody asked for this and nobody is
   * waiting on it.
   *
   * A failure leaves the last figures standing and says nothing. A badge is
   * not worth an error message, and a count that is a minute old is a far
   * better answer than a bar that flickers to nothing whenever a request
   * fails.
   */
  async refresh(): Promise<void> {
    if (!this.mine()) {
      this.counts.set({});
      this.spaceUsed.set(null);
      this.smsLeft.set(null);
      this.chatUnread.set(null);
      this.toldCount.set(null);
      this.activityUnseen.set(null);

      return;
    }
    try {
      this.take(await this.api.get<NavAnswer>('nav-counts', {}, true));
    } catch {
      // The figures keep the values they had; see above.
    }
  }

  /**
   * The answer, sorted into the badges and the meters. The badges are read by
   * `TABLES` and not by whatever keys came, so a figure added to the route is
   * never mistaken for a table; the meters are set from what came, `null`
   * included — that is the server saying this reader is not the owner, which
   * is an answer and not a gap.
   */
  private take(answer: NavAnswer): void {
    const counts: Record<string, number> = {};
    for (const table of NavCounts.TABLES) {
      counts[table] = Number((answer as Record<string, unknown>)[table] ?? 0);
    }
    this.counts.set(counts);
    this.spaceUsed.set(answer.space ?? null);
    this.smsLeft.set(answer.sms ?? null);
    this.chatUnread.set(answer.chat ?? null);
    this.toldCount.set(answer.told ?? null);
    this.activityUnseen.set(answer.activity ?? null);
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
   * And the space summary the dashboard is handed with its own page
   * (`DashboardService`'s `storage`), which is the same five figures this
   * route answers with: the bar can then never disagree with the alert under
   * it, and the SUM is paid for once.
   *
   * Only for the owner, who is the only reader the meter is drawn for — the
   * dashboard hands its summary to everyone working in the clinic, since the
   * alert is drawn for them all.
   */
  setSpace(space: SpaceUsed): void {
    if (this.auth.user()?.is_owner !== false) {
      this.spaceUsed.set(space);
    }
  }

  /**
   * And the chat's own figure, which `core/chat.ts` is handed by every answer
   * it gets: the dock reads the room far more often than this poll does, so
   * the bar would otherwise go on saying «3» for up to a minute after the
   * reader had read all three. Never written where there is no room — `null`
   * is the server's answer and not a figure to be overwritten by a browser.
   */
  setChat(unread: number): void {
    if (this.chatUnread() !== null) {
      this.chatUnread.set(unread);
    }
  }

  /**
   * And the activity log's [342], handed over by `core/activity.ts` with
   * every answer the open panel gets, for the chat's reason: the panel reads
   * far oftener than this poll does. Never written over the server's `null`.
   */
  setActivity(unseen: number): void {
    if (this.activityUnseen() !== null) {
      this.activityUnseen.set(unseen);
    }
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

  /**
   * A message has just gone out, so the SMS left has moved [326]. Called from
   * the three places one is sent — the button on a record, the question asked
   * when an appointment is moved or called off, and the dashboard's «tell
   * every owner» — which are to the SMS meter what the save and the delete
   * are to the badges.
   */
  sent(): void {
    void this.refresh();
  }

  /**
   * And a file has just been uploaded or deleted, which is the only thing in
   * here that moves the space [326]. One seam: `shared/attachments.ts`, the
   * card's own files part, is where every upload and every delete of this
   * clinic's goes through.
   */
  filesMoved(): void {
    void this.refresh();
  }
}
