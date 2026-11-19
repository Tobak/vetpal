import { Injectable, computed, inject, signal } from '@angular/core';
import { Api } from './api';
import { NavCounts } from './nav-counts';

/** One act, as `App\Services\ActivityService` hands it over. */
export interface ActivityEntry {
  id: number;
  person_name: string;
  /** Done by one of VetPal's own people while viewing the account. */
  support: boolean;
  /** One of the server's `ActivityService::ACTIONS`; the dock has words for each. */
  action: string;
  subject_table: string | null;
  subject_id: string | null;
  /** What the record was called when it happened. */
  subject_name: string | null;
  detail: string | null;
  created_at: string;
  /** This reader's own act. */
  mine: boolean;
  /** Whether the record is still there to be opened. */
  there: boolean;
}

/** How often the open panel asks what has happened since, while it shows today. */
const POLL_MS = 5_000;

/**
 * And how often the **shut** panel's badge asks for its figure [343]: live
 * enough that a colleague's act shows on everybody's button within seconds,
 * and cheap enough to ask from every open tab — one indexed COUNT, nothing
 * read, and nothing at all in a tab nobody is looking at.
 */
export const BADGE_POLL_MS = 10_000;

/**
 * **The clinic's activity log** [342]: what everybody in the practice did,
 * who did it and when — read a day at a time in a panel beside the chat
 * (`shared/activity-dock.ts`), opened from the bar (`shared/activity-button.ts`).
 *
 * A root service for the chat's reason: the panel is in the app's frame and
 * is open across every navigation.
 *
 * **It asks only while the panel is open and on today**: what has happened
 * since the newest entry it holds (`?after=`), every few seconds, in a tab
 * somebody is looking at. Shut, it asks nothing — the badge on the button is
 * the `/nav-counts` figure every page already polls, and every answer here
 * hands the fresher figure back (`NavCounts.setActivity`). Another day is
 * history and is read once.
 *
 * **Seen** is what this reader has seen of what the **others** did, moved
 * when the panel is open on today — on opening, and with every poll that
 * brings something — so the badge goes when the reader is looking at the
 * page that carries the news. What was new when the panel opened stays marked
 * until it is shut (`seenAtOpen`), so a reader can still tell which lines
 * they had not seen.
 */
@Injectable({ providedIn: 'root' })
export class Activity {
  private api = inject(Api);
  private counts = inject(NavCounts);

  readonly open = signal(false);
  /** The day being read, `YYYY-MM-DD`; empty until the first answer says which today is. */
  readonly day = signal('');
  /** The server's today, so the panel never steps into a day that has not come. */
  readonly today = signal('');
  readonly entries = signal<ActivityEntry[]>([]);
  readonly loading = signal(false);
  /**
   * Whether the day has more than is drawn [344]: it comes twenty at a time
   * [351], newest first, and the next twenty are asked for as the panel is scrolled
   * down (`older()`). `fetchingOlder` is the one guard against the handful
   * of scroll events one wheel turn makes.
   */
  readonly more = signal(false);
  readonly fetchingOlder = signal(false);
  /** How far this reader had seen when the panel opened: lines newer than this are marked new. */
  readonly seenAtOpen = signal(0);
  readonly onToday = computed(() => this.day() !== '' && this.day() === this.today());

  /** Whether there is a log at all: a practice of one has nobody else's acts. */
  readonly exists = (): boolean => this.counts.activity() !== null;

  private newest = 0;
  private timer: ReturnType<typeof setTimeout> | undefined;

  /**
   * The badge's live figure [343], asked while the panel is **shut** — open,
   * the panel's own poll already hands it over with everything else — and
   * only where there is a log at all. Called on `BADGE_POLL_MS` by the button
   * (`shared/activity-button.ts`, `pollWhileVisible`).
   */
  async refreshFigure(): Promise<void> {
    if (this.open() || !this.exists()) {
      return;
    }
    try {
      const answer = await this.api.get<{ unseen: number | null }>('activity/unseen', {}, true);
      if (answer.unseen !== null && !this.open()) {
        this.counts.setActivity(answer.unseen);
      }
    } catch {
      // The figure keeps what it had; the next tick asks again.
    }
  }

  toggle(): void {
    if (this.open()) {
      this.shut();
    } else {
      this.show();
    }
  }

  show(): void {
    if (this.open()) {
      return;
    }
    this.open.set(true);
    this.seenAtOpen.set(0);
    void this.read('');
  }

  shut(): void {
    this.open.set(false);
    this.stopAsking();
  }

  /** One day back or forward — never past today. */
  step(by: -1 | 1): void {
    const at = new Date(this.day() + 'T12:00:00');
    at.setDate(at.getDate() + by);
    const day = `${at.getFullYear()}-${String(at.getMonth() + 1).padStart(2, '0')}-${String(at.getDate()).padStart(2, '0')}`;
    if (by > 0 && day > this.today()) {
      return;
    }
    void this.read(day);
  }

  /**
   * The next twenty of the day being read [344][351] — older than the oldest drawn —
   * laid under what is there. Never twice at once, and not past the end.
   */
  async older(): Promise<void> {
    const oldest = this.entries().at(-1);
    if (!oldest || !this.more() || this.fetchingOlder() || this.loading()) {
      return;
    }
    const day = this.day();
    this.fetchingOlder.set(true);
    try {
      const answer = await this.api.get<{ entries: ActivityEntry[]; more: boolean }>(
        'activity', { day, before: oldest.id }, true);
      // The panel may have been shut, or moved to another day, meanwhile.
      if (!this.open() || this.day() !== day) {
        return;
      }
      const have = new Set(this.entries().map(e => e.id));
      this.entries.update(now => [...now, ...answer.entries.filter(e => !have.has(e.id))]);
      this.more.set(answer.more);
    } catch {
      // Nothing is said: scrolling again asks again.
    } finally {
      this.fetchingOlder.set(false);
    }
  }

  /** A day's first twenty; today also keeps the panel asking for what comes next. */
  private async read(day: string): Promise<void> {
    this.stopAsking();
    this.loading.set(true);
    try {
      const answer = await this.api.get<{ day: string; entries: ActivityEntry[]; more: boolean; newest: number | null; seen: number; unseen: number }>(
        'activity', day ? { day } : {}, true);
      if (!this.open()) {
        return;
      }
      this.day.set(answer.day);
      if (!day) {
        this.today.set(answer.day);
        if (!this.seenAtOpen()) this.seenAtOpen.set(answer.seen || -1);
      }
      this.entries.set(answer.entries);
      this.more.set(answer.more);
      this.newest = answer.newest ?? 0;
      this.counts.setActivity(answer.unseen);
      if (this.onToday()) {
        void this.markSeen();
        this.keepAsking();
      }
    } catch {
      // The panel keeps what it had; a failed read of history is pressed again.
    } finally {
      this.loading.set(false);
    }
  }

  /** What has been done since the newest entry held — laid on top, newest first. */
  private async poll(): Promise<void> {
    try {
      const answer = await this.api.get<{ entries: ActivityEntry[]; newest: number | null; unseen: number }>(
        'activity', { after: this.newest }, true);
      if (!this.open() || !this.onToday()) {
        return;
      }
      if (answer.entries.length) {
        const have = new Set(this.entries().map(e => e.id));
        const fresh = answer.entries.filter(e => !have.has(e.id)).reverse();
        this.entries.update(now => [...fresh, ...now]);
        this.newest = Math.max(this.newest, ...answer.entries.map(e => e.id));
        void this.markSeen();
      } else {
        this.counts.setActivity(answer.unseen);
      }
    } catch {
      // Nothing is said: the next tick asks again.
    }
  }

  private async markSeen(): Promise<void> {
    if (!this.newest) {
      return;
    }
    this.counts.setActivity(0);
    try {
      const answer = await this.api.post<{ unseen: number }>('activity/seen', { id: this.newest }, undefined, true);
      this.counts.setActivity(answer.unseen);
    } catch {
      // The bar's poll will put the figure right.
    }
  }

  private keepAsking(): void {
    this.stopAsking();
    const tick = (): void => {
      if (!this.open() || !this.onToday()) {
        return;
      }
      if (document.visibilityState === 'visible') {
        void this.poll();
      }
      this.timer = setTimeout(tick, POLL_MS);
    };
    this.timer = setTimeout(tick, POLL_MS);
  }

  private stopAsking(): void {
    clearTimeout(this.timer);
    this.timer = undefined;
  }
}
