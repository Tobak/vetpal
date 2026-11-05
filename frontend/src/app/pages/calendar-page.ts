import { ChangeDetectionStrategy, Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { Dialog } from '../core/dialog';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { Loading } from '../core/loading';
import { Meta, Option } from '../core/meta';
import { NotifyOff } from '../core/notify-off';
import { SLOW_POLL_MS, pollWhileVisible } from '../core/poll';
import { DatePicker } from '../shared/date-picker';
import { TopScroll } from '../shared/directives';
import { Icon } from '../shared/icons';
import { NotifyButton } from '../shared/notify-button';
import { Booked, QuickAppointment } from '../shared/quick-appointment';

interface Appointment {
  id: string;
  start_time: string;
  end_time: string | null;
  status: string;
  reason: string | null;
  patient: string | null;
  vet: string | null;
  /** The room it is booked into, by name; null where its room has been deleted. */
  room: string | null;
  /** When the owner was last told about it, per channel ('Y-m-d H:i'); null: not yet. */
  sms_sent_at: string | null;
  email_sent_at: string | null;
  /** Whether either could reach the owner at all (past, or no email / no mobile number). */
  can_sms: boolean;
  can_email: boolean;
  /** Whether either reaches the owner whatever the time (an email, a Greek or Cypriot mobile). */
  reach_sms: boolean;
  reach_email: boolean;
  /** The owner has an address but has not confirmed it: why the email button is greyed out. */
  email_unconfirmed: boolean;
}

interface Week {
  monday: string;
  appointments: Appointment[];
}

interface Placed extends Appointment {
  start: number; // minutes after midnight
  end: number;
  top: number; // % of the day column
  height: number;
  left: number; // % of the day width
  width: number;
  short: boolean;
  time: string;
  tooltip: string;
  deletable: boolean; // upcoming and scheduled (Meta.canDelete)
  movable: boolean; // scheduled: can be dragged to another time
  href: string; // the appointment's page, relative to <base href>
  // Whether the SMS icon is drawn at all (shared/notify-button hides it where it
  // could never send): the corner buttons sit in a row, so the email one moves
  // up into its place for an owner with no mobile number.
  smsIcon: boolean;
}

/** A drag in progress: the appointment and where it would land. */
interface Drag {
  id: string;
  date: string;
  start: number; // minutes after midnight
  duration: number;
  ok: boolean; // within clinic hours and still ahead
  mode: 'move' | 'resize';
}

const SLOT_MINUTES = 30;
const DEFAULT_HOURS = [8, 20];
const DEFAULT_DURATION = 30;
const DAY_NAMES = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/**
 * /calendar?week=YYYY-MM-DD&vet=V001&room=W001 — the week (Monday–Sunday) containing
 * any date, in half-hour slots. Clicking an empty slot opens a new
 * appointment at that time; overlapping appointments share the width.
 *
 * Kept fast on purpose: OnPush change detection, everything the template
 * shows is computed once per week/language (no function calls creating new
 * objects in bindings), the 168 empty slots are plain buttons handled by one
 * click listener per day instead of router links, and weeks are cached with
 * the previous/next week fetched in the background.
 */
@Component({
  selector: 'app-calendar-page',
  imports: [RouterLink, TopScroll, DatePicker, Icon, NotifyButton, QuickAppointment],
  templateUrl: './calendar-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CalendarPage {
  protected i18n = inject(I18n);
  private meta = inject(Meta);
  private api = inject(Api);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private flash = inject(Flash);
  private dialog = inject(Dialog);
  private off = inject(NotifyOff);
  private query = toSignal(this.route.queryParamMap, { requireSync: true });

  protected vet = computed(() => this.query().get('vet') ?? '');
  /** The room the week is narrowed to; empty: every room's. */
  protected room = computed(() => this.query().get('room') ?? '');
  protected picked = computed(() => this.query().get('week') ?? '');
  /** What the address itself says about week or day — null when it says nothing. */
  private urlView = computed(() => {
    const v = this.query().get('view');

    return v === 'day' || v === 'week' ? v : null;
  });
  /**
   * Whether one day is drawn instead of the whole week. The address is the
   * state, as it is for the week, the vet and the room — but with nothing in
   * it a screen too narrow for seven columns opens on the day by itself: a
   * week on a phone is seven columns of about fifty pixels, and a name and a
   * reason cannot be read in one. Only the toggle ever writes it, so a link
   * shared from a desktop still opens the week on a phone.
   */
  private readonly narrow = typeof matchMedia === 'function' && matchMedia('(max-width: 767.98px)').matches;
  protected view = computed<'week' | 'day'>(() => this.urlView() ?? (this.narrow ? 'day' : 'week'));
  /** How many days are drawn, which is also how far ‹ and › step. */
  protected days = computed(() => (this.view() === 'day' ? 1 : 7));
  protected vets = signal<Option[]>([]);
  protected rooms = signal<Option[]>([]);
  /**
   * Whether the clinic has rooms to tell apart at all. With one — which is
   * every clinic that never adds a second — there is nothing to choose between
   * and nothing to say on a card, so neither is drawn.
   */
  protected manyRooms = computed(() => this.rooms().length > 1);
  /**
   * The room list is also drawn for a clinic with one room while a `?room=` is
   * in the address — the room's own card links here that way. Without it the
   * week would be narrowed with nothing on the page saying so, and no way back
   * to «All rooms».
   */
  protected showRooms = computed(() => this.manyRooms() || this.room() !== '');
  protected readonly today = ymd(new Date());
  /** Weeks already fetched, by "monday|vet|room" — and in-flight requests, so nothing is fetched twice. */
  private cache = new Map<string, Promise<Week>>();
  /** Weeks whose data has arrived, so they can be shown synchronously. */
  private received = new Map<string, Week>();

  /**
   * The week shown is known before any data arrives (Monday of the picked
   * date, computed exactly as the backend does), so the grid, days and title
   * render at once and the appointments simply appear in it — no layout jump.
   */
  protected monday = computed(() => mondayOf(this.picked() || this.today));
  /**
   * The first day drawn: Monday, or the day itself. A day view fetches and
   * caches the **week** it is in all the same (the payload is the same one),
   * so `view` is deliberately no part of the key below: stepping between the
   * two draws what is already here.
   */
  private from = computed(() => (this.view() === 'day' ? (this.picked() || this.today) : this.monday()));
  private key = computed(() => cacheKey(this.monday(), this.vet(), this.room()));
  /** The last week received, with the key it was requested for. */
  private loaded = signal<{ key: string; week: Week } | null>(null);
  /** True once this week's appointments are here (also when there are none). */
  protected ready = computed(() => this.loaded()?.key === this.key());
  private all = computed(() => (this.ready() ? this.loaded()!.week.appointments : []));
  /**
   * The ones actually drawn: the week's, or one day's of it. The hours the
   * grid covers and the blocks in it are both read off this, so a day view is
   * as tall as that day needs and says «nothing today» about that day alone.
   */
  private appointments = computed(() => {
    if (this.view() !== 'day') return this.all();
    const day = this.from();

    return this.all().filter(a => a.start_time.slice(0, 10) === day);
  });
  protected noAppointments = computed(() => this.ready() && !this.appointments().length);
  private loading = inject(Loading);

  /** Visible hours: 08–20, widened to fit every appointment of the week. */
  private hours = computed(() => {
    let [first, last] = DEFAULT_HOURS;
    for (const a of this.appointments()) {
      const [s, e] = span(a);
      first = Math.min(first, Math.floor(s / 60));
      last = Math.max(last, Math.ceil(e / 60));
    }
    return { first, last };
  });

  protected hourLabels = computed(() => {
    const { first, last } = this.hours();
    return Array.from({ length: last - first }, (_, i) => hhmm((first + i) * 60));
  });

  /** The whole grid, computed once per week and language: days with their slots and tooltips. */
  protected grid = computed(() => {
    const { first, last } = this.hours();
    const times: string[] = [];
    for (let min = first * 60; min < last * 60; min += SLOT_MINUTES) times.push(hhmm(min));
    const newLabel = this.i18n.t('New appointment');
    return Array.from({ length: this.days() }, (_, i) => {
      const d = addDays(parseYmd(this.from()), i);
      // By the date's own weekday, not by its place in the row: a day view
      // draws whichever day it is on, and only a week starts on a Monday.
      const name = this.i18n.t(DAY_NAMES[(d.getDay() + 6) % 7]);
      const dayMonth = this.dayMonth(d);
      return {
        date: ymd(d),
        name,
        dayMonth,
        slots: times.map(time => ({ time, title: `${newLabel} · ${name} ${dayMonth} ${time}` })),
      };
    });
  });

  /** Appointment blocks per day, positioned as % of the day column. */
  protected placed = computed(() => {
    const { first, last } = this.hours();
    const total = (last - first) * 60;
    const rooms = this.manyRooms();
    const byDay: Partial<Record<string, Placed[]>> = {};
    for (const a of this.appointments()) {
      const [start, end] = span(a);
      const time = a.start_time.slice(11, 16);
      (byDay[a.start_time.slice(0, 10)] ??= []).push({
        ...a, start, end, time, top: 0, height: 0, left: 0, width: 100, short: end - start < 20,
        deletable: this.meta.canDelete('appointments', { ...a }),
        movable: a.status === 'scheduled',
        smsIcon: a.reach_sms || !!a.sms_sent_at,
        href: this.router.serializeUrl(this.router.createUrlTree(['/records/appointments', a.id], { queryParams: this.returnParams() })).slice(1),
        tooltip: `${time} ${a.patient ?? ''} — ${a.reason ?? ''} (${this.statusLabel(a.status)}${a.vet ? ', ' + a.vet : ''}`
          + `${rooms && a.room ? ', ' + a.room : ''})`,
      });
    }
    for (const events of Object.values(byDay) as Placed[][]) {
      events.sort((a, b) => a.start - b.start || b.end - a.end);
      // Clusters of overlapping appointments; each gets the first free lane.
      let cluster: Placed[] = [];
      let clusterEnd = -1;
      const layout = () => {
        const lanes: number[] = [];
        const laneOf = new Map<Placed, number>();
        for (const ev of cluster) {
          let lane = 0;
          while (lanes[lane] > ev.start) lane++;
          lanes[lane] = ev.end;
          laneOf.set(ev, lane);
        }
        for (const ev of cluster) {
          ev.top = ((ev.start - first * 60) / total) * 100;
          ev.height = ((ev.end - ev.start) / total) * 100;
          ev.width = 100 / lanes.length;
          ev.left = laneOf.get(ev)! * ev.width;
        }
        cluster = [];
      };
      for (const ev of events) {
        if (cluster.length && ev.start >= clusterEnd) layout();
        cluster.push(ev);
        clusterEnd = Math.max(clusterEnd, ev.end);
      }
      if (cluster.length) layout();
    }
    return byDay;
  });

  protected title = computed(() => {
    if (this.view() === 'day') {
      const d = parseYmd(this.from());

      return `${this.i18n.t(DAY_NAMES[(d.getDay() + 6) % 7])} ${this.dayMonth(d)} ${d.getFullYear()}`;
    }
    const mon = parseYmd(this.monday());
    const sun = addDays(mon, 6);
    const from = mon.getFullYear() !== sun.getFullYear() ? `${this.dayMonth(mon)} ${mon.getFullYear()}`
      : mon.getMonth() !== sun.getMonth() ? this.dayMonth(mon) : String(mon.getDate());
    return `${from} – ${this.dayMonth(sun)} ${sun.getFullYear()}`;
  });

  /** Link targets, as stable objects (recomputed only when the week, vet or room changes). */
  protected nav = computed(() => {
    const [vet, room] = [this.vet() || null, this.room() || null];
    // A week at a time, or a day at a time — and `view` only as the address
    // already holds it, so stepping never writes a view nobody asked for.
    const shift = (steps: number) => ymd(addDays(parseYmd(this.from()), steps * this.days()));
    const view = this.urlView();
    return { prev: { week: shift(-1), vet, room, view }, today: { week: null, vet, room, view }, next: { week: shift(1), vet, room, view } };
  });
  /** Where an appointment form returns to: this week, this vet, this room. */
  protected returnParams = computed(() => ({ return: this.calendarUrl(this.monday(), this.vet(), this.room()) }));
  protected newButtonParams = computed(() => this.newParams(this.monday() >= this.today ? this.monday() : this.today, '09:00'));

  /** The date shown in the picker: the picked date if it is in this week, else Monday. */
  protected pickerValue = computed(() => {
    if (this.view() === 'day') return this.from(); // the day drawn is the day picked
    const p = this.picked();
    const mon = this.monday();
    return p && p >= mon && p < ymd(addDays(parseYmd(mon), 7)) ? p : mon;
  });

  constructor() {
    this.meta.optionsFor('veterinarians').then(v => this.vets.set(v));
    this.meta.optionsFor('rooms').then(r => this.rooms.set(r));
    effect(() => {
      const [monday, vet, room, key] = [this.monday(), this.vet(), this.room(), this.key()];
      untracked(() => this.load(monday, vet, room, key));
    });
    pollWhileVisible(() => this.recheckEmail(), SLOW_POLL_MS);
  }

  private async load(monday: string, vet: string, room: string, key: string): Promise<void> {
    const ready = this.received.get(key);
    if (ready) {
      // Already fetched (e.g. prefetched neighbour): show it at once, no loading screen.
      this.loaded.set({ key, week: ready });
      this.prefetchAround(monday, vet, room);
      return;
    }
    // The loading screen covers the wait for the week being shown, even when
    // a background prefetch of it is already under way.
    this.loading.start();
    try {
      const week = await this.fetch(key, monday, vet, room);
      if (key !== this.key()) return; // navigated on meanwhile
      this.loaded.set({ key, week });
      this.prefetchAround(monday, vet, room);
    } catch {
      // keep the empty grid; the next navigation retries
    } finally {
      this.loading.stop();
    }
  }

  /**
   * An owner who has just confirmed their email address can be written to, and
   * the email button on their appointments' cards is the thing that says so —
   * greyed out while the address is unconfirmed (`email_unconfirmed`), and
   * pressable the moment it is not. The clinic sends that link from the owner's
   * own card or from the owners list, so nothing here is **waiting** for it:
   * the week is simply read again now and then while a button on it is greyed
   * out for that reason, and a week with none makes no request at all.
   *
   * Every cached week carries the same owners' flags, so none may be kept —
   * which is the pattern a cancelled or deleted appointment already follows
   * here. The week on screen stays drawn while the fresh one is fetched
   * (`loaded` is only replaced once it is here), so nothing blinks.
   */
  private async recheckEmail(): Promise<void> {
    if (!this.ready() || !this.loaded()!.week.appointments.some(a => a.email_unconfirmed)) return;
    const [monday, vet, room, key] = [this.monday(), this.vet(), this.room(), this.key()];
    this.cache.clear();
    this.received.clear();
    try {
      const week = await this.fetch(key, monday, vet, room);
      if (key !== this.key()) return; // navigated on meanwhile
      this.loaded.set({ key, week });
      this.prefetchAround(monday, vet, room);
    } catch {
      // A question nobody asked for: the week on screen is still right.
    }
  }

  /** Make ‹ and › instant: fetch the neighbouring weeks in the background. */
  private prefetchAround(monday: string, vet: string, room: string): void {
    for (const days of [-7, 7]) {
      const other = ymd(addDays(parseYmd(monday), days));
      this.fetch(cacheKey(other, vet, room), other, vet, room).catch(() => undefined);
    }
  }

  /** All calendar requests are background ones; load() decides when the loading screen shows. */
  private fetch(key: string, date: string, vet: string, room: string): Promise<Week> {
    let p = this.cache.get(key);
    if (!p) {
      p = this.api.get<Week>('calendar', { week: date, vet, room }, true);
      p.then(week => this.received.set(key, week), () => undefined);
      p.catch(() => this.cache.delete(key)); // let a failed week be retried
      this.cache.set(key, p);
    }
    return p;
  }

  protected go(params: { week?: string | null; vet?: string | null; room?: string | null; view?: string | null }): void {
    if (params.week === '') return; // half-typed date
    this.router.navigate([], { relativeTo: this.route, queryParams: params, queryParamsHandling: 'merge' });
  }

  /* --------------------------------------------- drag to another time */

  protected drag = signal<Drag | null>(null);
  private pointer: { a: Placed; x: number; y: number; started: boolean; grab: number; mode: 'move' | 'resize' } | null = null;
  private dragged = false; // swallow the click that ends a drag

  /** Clinic hours and steps for moved appointments (Registry: start_time 'hours', 'step'). */
  private clinic = computed(() => {
    const f = this.meta.table('appointments')?.fields['start_time'];
    return { open: (f?.hours?.[0] ?? 8) * 60, close: (f?.hours?.[1] ?? 20) * 60, step: f?.step ?? 15 };
  });

  /** The dragged appointment's landing place, in the grid's percentages. */
  protected ghost = computed(() => {
    const g = this.drag();
    if (!g) return null;
    const { first, last } = this.hours();
    const total = (last - first) * 60;
    return {
      ...g,
      top: ((g.start - first * 60) / total) * 100,
      height: (g.duration / total) * 100,
      label: `${hhmm(g.start)}–${hhmm(g.start + g.duration)}`,
    };
  });

  protected dragStart(event: PointerEvent, a: Placed): void {
    if (!a.movable || event.button !== 0) return;
    this.pointer = { a, x: event.clientX, y: event.clientY, started: false, grab: 0, mode: 'move' };
    (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId);
  }

  /** The card's bottom edge: drag to change the end time (the start stays). */
  protected resizeStart(event: PointerEvent, a: Placed): void {
    if (!a.movable || event.button !== 0) return;
    event.stopPropagation(); // not a move
    this.pointer = { a, x: event.clientX, y: event.clientY, started: false, grab: 0, mode: 'resize' };
    (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId);
  }

  protected dragMove(event: PointerEvent): void {
    const p = this.pointer;
    if (!p) return;
    if (!p.started) {
      if (Math.hypot(event.clientX - p.x, event.clientY - p.y) < (p.mode === 'resize' ? 3 : 6)) return; // a click, not a drag yet
      p.started = true;
      const day = this.dayAt(p.x, p.y);
      p.grab = day ? this.minuteAt(day, p.y) - p.a.start : 0; // keep the card where it was grabbed
    }
    event.preventDefault();
    const { open, close, step } = this.clinic();
    if (p.mode === 'resize') {
      // Same day, same start: the end follows the pointer, at least one step long, until closing.
      const date = p.a.start_time.slice(0, 10);
      const own = document.querySelector<HTMLElement>(`.cal-day[data-date="${date}"]`);
      if (!own) return;
      const end = Math.min(Math.max(Math.round(this.minuteAt(own, event.clientY) / step) * step, p.a.start + step), close);
      this.drag.set({ id: p.a.id, date, start: p.a.start, duration: end - p.a.start, ok: true, mode: 'resize' });
      return;
    }
    const day = this.dayAt(event.clientX, event.clientY);
    if (!day) return;
    const duration = p.a.end - p.a.start;
    const raw = this.minuteAt(day, event.clientY) - p.grab;
    const start = Math.min(Math.max(Math.round(raw / step) * step, open), Math.max(open, close - duration));
    const date = day.dataset['date']!;
    this.drag.set({ id: p.a.id, date, start, duration, ok: `${date} ${hhmm(start)}:00` > localNow() && start + duration <= close, mode: 'move' });
  }

  protected dragEnd(event: PointerEvent): void {
    const p = this.pointer;
    const g = this.drag();
    this.pointer = null;
    this.drag.set(null);
    if (!p?.started) return;
    this.dragged = true;
    setTimeout(() => (this.dragged = false));
    if (!g?.ok) return;
    const changed = g.mode === 'resize' ? g.duration !== p.a.end - p.a.start : g.date !== p.a.start_time.slice(0, 10) || g.start !== p.a.start;
    if (changed) this.move(p.a, g);
  }

  protected dragCancel(): void {
    this.pointer = null;
    this.drag.set(null);
  }

  /** Open the appointment, unless the click ends a drag; modified clicks keep the browser's behaviour (new tab). */
  protected open(event: MouseEvent, a: Placed): void {
    if (this.dragged) {
      event.preventDefault();
      return;
    }
    if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    this.router.navigateByUrl('/' + a.href);
  }

  private dayAt(x: number, y: number): HTMLElement | null {
    return (document.elementsFromPoint(x, y).find(el => el.classList.contains('cal-day')) as HTMLElement | undefined) ?? null;
  }

  private minuteAt(day: HTMLElement, y: number): number {
    const { first, last } = this.hours();
    const rect = day.getBoundingClientRect();
    return first * 60 + ((y - rect.top) / rect.height) * (last - first) * 60;
  }

  /**
   * Save a move or resize; the card changes at once and goes back if the
   * server refuses. An appointment moved to another time is no longer the one
   * its owner was told of, so the question before it offers to write to them
   * about the new time — and the stamps go, here and on the server
   * (App\Listeners\ForgetNotified), whether or not anything is sent.
   */
  private async move(a: Placed, g: Drag): Promise<void> {
    const start = `${g.date} ${hhmm(g.start)}:00`;
    const end = g.mode === 'resize' ? `${g.date} ${hhmm(g.start + g.duration)}:00` : undefined;
    const retimed = start !== a.start_time; // a resize leaves the time they were told of alone
    const retell = retimed ? await this.askMoved(a, start) : [];
    if (retell === null) return; // the question itself was cancelled: nothing moves
    const shift = (x: Appointment): Appointment => (x.id !== a.id ? x : {
      ...x,
      start_time: start,
      end_time: end ?? (x.end_time ? `${g.date} ${hhmm(g.start + (minutes(x.end_time) - minutes(x.start_time)))}:00` : null),
      ...(retimed ? { sms_sent_at: null, email_sent_at: null } : {}),
    });
    const before = this.loaded();
    if (!before) return;
    this.loaded.set({ key: before.key, week: { ...before.week, appointments: before.week.appointments.map(shift) } });
    try {
      const r = await this.api.patch<{ message: string; warnings?: string[]; data: Appointment }>(
        `calendar/appointments/${encodeURIComponent(a.id)}`,
        end ? { start_time: start, end_time: end } : { start_time: start });
      // Only now that it really has moved: the owner is written to about the
      // time it is at, and the card says so again.
      const told = await this.off.tell('appointment', a.id, retell);
      // Moved, and still worth a word: the room it has landed in may be taken at
      // that hour, which is said in amber and never a reason to put it back.
      const warned = r.warnings ?? [];
      this.flash.next([r.message, ...warned, ...told.said].join(' '),
        warned.length || told.failed ? 'warning' : 'success');
      // Other cached weeks, vets and rooms may show it too: refetch those when visited.
      for (const key of [...this.cache.keys()]) {
        if (key !== before.key) {
          this.cache.delete(key);
          this.received.delete(key);
        }
      }
      const shown = this.loaded()!;
      this.received.set(shown.key, shown.week);
      this.cache.set(shown.key, Promise.resolve(shown.week));
      for (const [channel, at] of Object.entries(told.at)) {
        this.notified(a, channel as 'sms' | 'email', at);
      }
      this.meta.invalidate('appointments');
    } catch (e) {
      if (this.loaded()?.key === before.key) this.loaded.set(before);
      this.flash.next(apiErrors(e)[0], 'danger');
    }
  }

  /**
   * The owner has been told about this appointment: remember it in the week on
   * screen and in every cached one (weeks are kept for the session, so without
   * this the tick would be gone on coming back to the week).
   */
  protected notified(a: Placed, channel: 'sms' | 'email', at: string): void {
    const mark = (x: Appointment): Appointment =>
      x.id === a.id ? { ...x, ...(channel === 'sms' ? { sms_sent_at: at } : { email_sent_at: at }) } : x;
    for (const [key, week] of this.received) {
      const marked = { ...week, appointments: week.appointments.map(mark) };
      this.received.set(key, marked);
      this.cache.set(key, Promise.resolve(marked));
    }
    const shown = this.loaded();
    if (shown) {
      this.loaded.set({ key: shown.key, week: { ...shown.week, appointments: shown.week.appointments.map(mark) } });
    }
  }

  /**
   * Moving an appointment the owner was told of: whether to write to them
   * about the new time, in the same words as cancelling and deleting put it
   * (core/notify-off.ts). Empty when there is nothing to ask — nobody was told,
   * or no channel reaches them about the new time — and null when the question
   * was cancelled, which leaves the appointment where it was.
   *
   * The card knows whether anything was ever sent, so a drag of an appointment
   * nobody was told about asks nothing and waits for nothing; what may then be
   * offered is the server's to say, of the time it is being moved to.
   */
  private async askMoved(a: Placed, start: string): Promise<string[] | null> {
    if (!a.sms_sent_at && !a.email_sent_at) return [];
    const choices = this.off.choices(await this.off.offer('appointments', a.id, 'appointment', start.slice(0, 16)));
    if (!choices.length) return [];
    const answer = await this.dialog.ask({
      title: this.i18n.t('Move the appointment to %s?', `${start.slice(0, 10)} ${start.slice(11, 16)}`),
      message: a.patient ?? undefined,
      choices,
      choicesTitle: this.off.movedTitle(),
      confirm: this.i18n.t('Move'),
    });

    return answer.ok ? answer.picked : null;
  }

  /**
   * Delete an appointment from its card, after confirming; the week updates in
   * place. The card already knows whether the owner has been told about it and
   * which channel can still reach them, so the question offers to tell them it
   * is off without asking the server first (which checks it again anyway).
   */
  protected async remove(a: Placed): Promise<void> {
    const told = !!a.sms_sent_at || !!a.email_sent_at;
    const choices = this.off.choices({ sms: told && a.can_sms, email: told && a.can_email });
    const answer = await this.dialog.ask({
      title: this.i18n.t('Delete appointment: %s, %s?', a.patient ?? a.id, `${a.start_time.slice(0, 10)} ${a.time}`),
      message: a.reason ?? undefined,
      choices,
      choicesTitle: choices.length ? this.off.title() : undefined,
      confirm: this.i18n.t('Delete'),
      danger: true,
    });
    if (!answer.ok) return;
    try {
      const r = await this.api.delete<{ message: string }>(`records/appointments/${encodeURIComponent(a.id)}`,
        answer.picked.length ? { notify: answer.picked.join(',') } : {});
      this.flash.next(r.message);
    } catch (e) {
      this.flash.next(apiErrors(e)[0], 'danger');
      return;
    }
    this.meta.invalidate('appointments');
    // Drop it from every cached week (with or without a vet filter) and the one on screen.
    for (const [key, week] of this.received) {
      const kept = { ...week, appointments: week.appointments.filter(x => x.id !== a.id) };
      this.received.set(key, kept);
      this.cache.set(key, Promise.resolve(kept));
    }
    const shown = this.loaded();
    if (shown) {
      this.loaded.set({ key: shown.key, week: { ...shown.week, appointments: shown.week.appointments.filter(x => x.id !== a.id) } });
    }
  }

  /** One listener per day column: a click on an empty slot opens a new appointment at that time. */
  /**
   * An empty slot: the booking is asked for over the week
   * (shared/quick-appointment.ts) instead of changing the page for the whole
   * card. The slot already knows the day and the hour, which is most of what a
   * booking is; «More details…» in the dialog opens the card after all, with
   * what was typed carried into it.
   */
  protected onDayClick(event: MouseEvent, date: string): void {
    const slot = (event.target as HTMLElement).closest<HTMLElement>('.cal-slot');
    if (slot?.dataset['time']) {
      this.booking.set({ date, time: slot.dataset['time'] });
    }
  }

  /** The slot being booked into, while the dialog is open. */
  protected booking = signal<{ date: string; time: string } | null>(null);

  /** Saved: the week is read again (in the background) so the card appears in it. */
  protected async bookedOne(booked: Booked): Promise<void> {
    this.booking.set(null);
    this.flash.next([booked.message, ...booked.warnings].join(' '), booked.warnings.length ? 'warning' : 'success');
    const [monday, vet, room, key] = [this.monday(), this.vet(), this.room(), this.key()];
    // Every cached week may now be out of date for this one's appointment —
    // another vet's and another room's included, as a move already does.
    this.cache.clear();
    this.received.clear();
    try {
      const week = await this.fetch(key, monday, vet, room);
      if (key === this.key()) this.loaded.set({ key, week });
    } catch {
      // the week on screen is one appointment behind; the next navigation reads it again
    }
  }

  /** «More details…»: the full card, with what the dialog had in it. */
  protected bookInFull(values: Record<string, string>): void {
    const slot = this.booking();
    this.booking.set(null);
    if (!slot) return;
    this.router.navigate(['/records/appointments/new'],
      { queryParams: { ...this.newParams(slot.date, slot.time), ...values } });
  }

  private newParams(date: string, time: string): Record<string, string> {
    const [h, m] = time.split(':').map(Number);
    const endMin = h * 60 + m + DEFAULT_DURATION;
    const params: Record<string, string> = { start_time: `${date}T${time}`, status: 'scheduled', return: this.calendarUrl(date, this.vet(), this.room()) };
    if (endMin < 24 * 60) params['end_time'] = `${date}T${hhmm(endMin)}`;
    if (this.vet()) params['veterinarian_id'] = this.vet();
    // Booking into the room being looked at; else the form takes the first one.
    if (this.room()) params['room_id'] = this.room();
    return params;
  }

  private calendarUrl(week: string, vet: string, room: string): string {
    return this.router.serializeUrl(this.router.createUrlTree(['/calendar'],
      // `view` as the address holds it, so coming back from a form comes back
      // to the day that was being read and not to its week.
      { queryParams: { week: week || null, vet: vet || null, room: room || null, view: this.urlView() } }));
  }

  private statusLabel(code: string): string {
    const f = this.meta.table('appointments')?.fields['status'];
    return f ? this.meta.enumLabel(f, code) : code;
  }

  private dayMonth(d: Date): string {
    return `${d.getDate()} ${this.i18n.t(MONTHS[d.getMonth()])}`;
  }
}

/** [start, end] in minutes after midnight; a missing or next-day end lasts the default duration. */
function span(a: Appointment): [number, number] {
  const start = minutes(a.start_time);
  const end = a.end_time && a.end_time.slice(0, 10) === a.start_time.slice(0, 10)
    ? Math.max(minutes(a.end_time), start + 15)
    : Math.min(start + DEFAULT_DURATION, 24 * 60);
  return [start, end];
}

/** Now as local "Y-m-d H:i:s", comparable with the appointments' times. */
function localNow(): string {
  const d = new Date();
  return `${ymd(d)} ${hhmm(d.getHours() * 60 + d.getMinutes())}:${String(d.getSeconds()).padStart(2, '0')}`;
}

function minutes(dt: string): number {
  return Number(dt.slice(11, 13)) * 60 + Number(dt.slice(14, 16));
}

function hhmm(min: number): string {
  return `${String(Math.floor(min / 60)).padStart(2, '0')}:${String(min % 60).padStart(2, '0')}`;
}

/** Monday of the week containing a Y-m-d date (today's week if the date is invalid, like the backend). */
function mondayOf(date: string): string {
  const d = /^\d{4}-\d{2}-\d{2}$/.test(date) ? parseYmd(date) : new Date();
  const valid = !isNaN(d.getTime()) && ymd(d) === date ? d : new Date();
  return ymd(addDays(valid, -((valid.getDay() + 6) % 7)));
}

function cacheKey(monday: string, vet: string, room: string): string {
  return `${monday}|${vet}|${room}`;
}

function parseYmd(s: string): Date {
  const [y, m, d] = s.split('-').map(Number);
  return new Date(y, m - 1, d);
}

function ymd(d: Date): string {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function addDays(d: Date, n: number): Date {
  const out = new Date(d);
  out.setDate(out.getDate() + n);
  return out;
}
