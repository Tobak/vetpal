import { ChangeDetectionStrategy, Component, DestroyRef, ElementRef, Injector, afterNextRender, computed, effect, inject, signal, untracked, viewChild } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { Dialog } from '../core/dialog';
import { Flash } from '../core/flash';
import { pageBand } from '../core/fold';
import { I18n } from '../core/i18n';
import { Loading } from '../core/loading';
import { Meta, Option } from '../core/meta';
import { NotifyOff } from '../core/notify-off';
import { VET_CANCEL, VET_CHOICES, VetRetell } from '../core/vet-retell';
import { SLOW_POLL_MS, pollWhileVisible } from '../core/poll';
import { watchTold } from '../core/told-watch';
import { NavCounts } from '../core/nav-counts';
import { samePage } from '../core/same-page';
import { DatePicker } from '../shared/date-picker';
import { TopScroll } from '../shared/directives';
import { Icon } from '../shared/icons';
import { NotifyButton } from '../shared/notify-button';
import { VetInviteButton } from '../shared/vet-invite';
import { NotifyState } from '../shared/notify-card';
import { Booked, QuickAppointment } from '../shared/quick-appointment';
import { Admitted, QuickStay } from '../shared/quick-stay';

interface Appointment {
  id: string;
  start_time: string;
  end_time: string | null;
  status: string;
  reason: string | null;
  patient: string | null;
  /**
   * The pet's code, or null where the pet has been deleted: the name is then
   * the one the appointment kept of it (the Registry's 'keeps_name'), and the
   * card says as much rather than reading like any other.
   */
  patient_id: string | null;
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
  /** The owner has said no to these messages on their card: why both buttons are greyed out. */
  opted_out: boolean;
  /** Its vet has an email: whether the calendar-invitation button is drawn at all. */
  invite_reach: boolean;
  /** It may be sent to the vet now (App\Services\VetInviteService). */
  can_invite: boolean;
  /** When the vet was last sent it ('Y-m-d H:i'); null: never. */
  vet_invited_at: string | null;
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
  movable: boolean; // scheduled, and its pet still there: can be dragged to another time
  href: string; // the appointment's page, relative to <base href>
  // Whether the SMS icon is drawn at all (shared/notify-button hides it where it
  // could never send): the corner buttons sit in a row, so the email one moves
  // up into its place for an owner with no mobile number.
  smsIcon: boolean;
  /** And whether the email one is, for the vet's invitation that comes after it. */
  emailIcon: boolean;
}

/** One stay as the ward tab receives it (GET /calendar/ward). */
interface Stay {
  id: string;
  patient_id: string | null;
  patient: string | null;
  owner: string | null;
  cage: string | null;
  vet: string | null;
  reason: string | null;
  status: string;
  admitted_at: string;
  discharged_at: string | null;
  expected_discharge: string | null;
}

interface WardWeek {
  monday: string;
  date: string;
  stays: Stay[];
}

/** A stay as a bar across the days drawn: which column it starts in and how many it covers. */
interface WardRow extends Stay {
  /** 0-based index of the first day drawn that it covers. */
  start: number;
  span: number;
  /** It was already in before the first day drawn, or runs on past the last. */
  before: boolean;
  after: boolean;
  /**
   * How much of the bar is the stay so far, as a percentage of its width
   * [249]: 100 for every bar that is all **past**, and less where an animal is
   * still in and the days to the one it is expected out are drawn beyond
   * today. What is after that mark is a plan and is drawn as one.
   */
  known: number;
  /** Whether each end can be taken hold of: in hospital, and that end drawn in this week. */
  canIn: boolean;
  canOut: boolean;
  /**
   * What the bar is coloured as: its status, or `overdue` for an animal still
   * in after the day it was expected out — a colour and a legend switch of
   * its own (`wardLook`).
   */
  look: string;
  /** Where on an overdue bar the days past its expected one begin, as a % of its width; 100 elsewhere. */
  late: number;
  /** An overdue stay's expected day, as the week's headings write a day («19 Nov»); null elsewhere. */
  lateSince: string | null;
  href: string;
  /** The `?return=` for a link off this row (the pet's card): back to this bar. */
  back: { return: string };
  tooltip: string;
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
/** How much of a card a corner icon must leave beside it: the start of a name, a few letters. */
const CARD_TEXT_PX = 44;
/** Dragging a card this near the grid's right edge — or onto the hours column at its left — steps the week on. */
const EDGE_PX = 24;
const EDGE_WAIT_MS = 500; // held there that long before the first step: a card flicked past the edge moves nothing
const EDGE_STEP_MS = 1000; // and a second between the steps after it, so that no week is crossed unmeant
/** How long one week takes to slide into the other's place — unhurried, like the pulling back, and well inside a step. */
const SLIDE_MS = 550;
/**
 * How long the ring round the row the calendar was **opened on** (`?at=A001`)
 * is drawn for. Long enough to be seen after the page has settled and the
 * scroll has arrived, short enough that it is gone before the reader is
 * reading the week itself: a mark that stayed would read as a state the row is
 * in, and the row is in no state — it is simply the one that was asked for.
 */
const FOUND_MS = 1800;
/** The top and foot of the window a card held in makes the page scroll, and how fast it goes at the very edge. */
const SCROLL_BAND = 90;
const SCROLL_MAX = 14;
const DAY_NAMES = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/**
 * /calendar?week=YYYY-MM-DD&vet=V001&room=W001&at=A001 — the week (Monday–Sunday) containing
 * any date, in half-hour slots. Clicking an empty slot opens a new
 * appointment at that time; overlapping appointments share the width. `at` is
 * the one row the week was opened **on**, brought into view and marked.
 *
 * Kept fast on purpose: OnPush change detection, everything the template
 * shows is computed once per week/language (no function calls creating new
 * objects in bindings), the 168 empty slots are plain buttons handled by one
 * click listener per day instead of router links, and weeks are cached with
 * the previous/next week fetched in the background.
 */
@Component({
  selector: 'app-calendar-page',
  imports: [RouterLink, TopScroll, DatePicker, Icon, NotifyButton, VetInviteButton, QuickAppointment, QuickStay],
  templateUrl: './calendar-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
  // A key pressed is the keyboard being used: the card it is on shows its icons again (`quiet`).
  host: { '(document:keydown)': 'quiet.set("")' },
})
export class CalendarPage {
  protected i18n = inject(I18n);
  protected meta = inject(Meta);
  private api = inject(Api);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private flash = inject(Flash);
  private dialog = inject(Dialog);
  /** The navbar's badge, which an ask booked here has just made one shorter. */
  private counts = inject(NavCounts);
  private off = inject(NotifyOff);
  private vetRetell = inject(VetRetell);
  private query = toSignal(this.route.queryParamMap, { requireSync: true });

  protected vet = computed(() => this.query().get('vet') ?? '');
  /** The room the week is narrowed to; empty: every room's. */
  protected room = computed(() => this.query().get('room') ?? '');
  protected picked = computed(() => this.query().get('week') ?? '');
  /**
   * The one row the week was opened **on** (`?at=A001`): an appointment on the
   * diary, a stay on the ward — whichever table the tab draws, since a code is
   * only ever one of them. It is what «Open in Calendar» on a record's card
   * means by the week it writes, and what every card and bar here puts in its
   * own `?return=`, so coming back from a record lands on the row it was
   * opened from rather than at the top of the week.
   *
   * It is in the address like everything else about how this page is being
   * read — a reload comes back to it, and the link can be sent — and it is
   * acted on **once** (see `bringIn`): a week read again for any of the
   * reasons it is read again here (the poll, a move, a booking) must never
   * haul the page back to it.
   */
  protected askedAt = computed(() => this.query().get('at') ?? '');
  /**
   * An owner's appointment request the clinic came here to book
   * (pages/dashboard-page.ts: ?request=X001 with the animal and the reason).
   * The address carries it, as everything else here is carried, so the page
   * can be reloaded on it and the booking still stamps the right ask.
   *
   * The request said a day and a part of the day and no hour — VetPal has one
   * set of clinic hours for every practice and no schedules to work a free
   * slot out of — so what is left to do is exactly what this page is for.
   */
  protected askedRequest = computed(() => this.query().get('request') ?? '');
  protected askedPatient = computed(() => this.query().get('patient_id') ?? '');
  protected askedReason = computed(() => this.query().get('reason') ?? '');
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
  protected noAppointments = computed(() => this.tab() === 'appointments' && this.ready() && !this.appointments().length);

  /**
   * Which of the page's two weeks is drawn: the appointments in their hours,
   * or the **ward** — who was in the clinic on each day. The address is the
   * state, as it is for the week, the day, the vet and the room, so a ward
   * week is a link somebody can be sent; nothing in it means the diary, which
   * is what this page has always opened on.
   */
  protected tab = computed<'appointments' | 'ward'>(() => (this.query().get('tab') === 'ward' ? 'ward' : 'appointments'));
  /** The ward weeks already fetched, and the one being shown, exactly as the appointments' are. */
  private wardCache = new Map<string, Promise<WardWeek>>();
  private wardLoaded = signal<{ monday: string; week: WardWeek } | null>(null);
  protected wardReady = computed(() => this.wardLoaded()?.monday === this.monday());
  private stays = computed(() => (this.wardReady() ? this.wardLoaded()!.week.stays : []));

  /**
   * The stays as bars across the days drawn.
   *
   * A stay is a **span** and not an hour, so what is worked out here is which
   * of the drawn days it covers. The bar ends where the stay does: on the day
   * the animal **left**, and while it is still in, on the day it is expected
   * out [249] — never short of today, because everything up to today has
   * happened, and never past the days drawn. A stay with nothing left to draw
   * in these days is left out altogether rather than drawn as a sliver.
   *
   * The two halves of an open bar are not the same kind of thing and are not
   * drawn alike: up to today is the stay **so far**, and the days after it are
   * what the clinic expects, which is a plan and is drawn as one (`known`, the
   * percentage where the one becomes the other). A bar with no expected day
   * ends at today and says «…» as it always did.
   *
   * `before` and `after` are what the bar says about the rest of it: an animal
   * that came in before this week, and one whose stay runs on past it — which
   * is also what says an end cannot be taken hold of, there being nothing of
   * it on screen to take (`canIn`, `canOut`).
   *
   * The bar being **dragged** is drawn from the same arithmetic: the drag
   * patches the stay's own date (`stayDrag`) and everything below works it out
   * again, so what is under the hand can never read differently from what is
   * saved a moment later.
   */
  protected wardRows = computed(() => {
    const first = this.from();
    const days = this.days();
    const last = ymd(addDays(parseYmd(first), days - 1));
    const hidden = this.hiddenStatuses();
    const rows: WardRow[] = [];
    for (const s of this.staysDrawn()) {
      const look = this.wardLook(s);
      if (hidden.has(look)) continue;
      const open = s.discharged_at === null;
      const came = s.admitted_at.slice(0, 10);
      const left = s.discharged_at?.slice(0, 10) ?? null;
      // Where the bar means to end: the day it left, or — still in — the day it
      // is expected out, and with neither it is open-ended.
      const meant = left ?? (open ? s.expected_discharge : null);
      // And where it is drawn to: never short of today while the animal is in,
      // never past the days drawn.
      const reaches = open && (meant === null || meant < this.today) ? this.today : meant ?? this.today;
      const until = reaches < last ? reaches : last;
      if (until < first || came > last) continue;
      const start = Math.max(0, daysApart(first, came));
      const end = Math.min(days - 1, daysApart(first, until));
      if (end < start) continue;
      const span = end - start + 1;
      // The share of the bar that has happened: all of it unless an expected
      // day is drawn beyond today.
      const doneTo = Math.min(end, daysApart(first, this.today));
      // Overdue: the days after the expected one are hatched, from the day
      // boundary after it — before this week, that is the whole bar.
      const late = look === 'overdue'
        ? Math.min(100, Math.max(0, ((daysApart(first, s.expected_discharge!) + 1 - start) / span) * 100))
        : 100;
      rows.push({
        ...s,
        look,
        late,
        lateSince: look === 'overdue' ? this.dayMonth(parseYmd(s.expected_discharge!)) : null,
        start,
        span,
        before: came < first,
        after: meant === null || meant > last,
        known: open && doneTo < end ? Math.max(0, ((doneTo - start + 1) / span) * 100) : 100,
        canIn: open && came >= first,
        canOut: open && (meant === null || meant <= last),
        href: this.router.serializeUrl(this.router.createUrlTree(['/records/hospitalizations', s.id],
          { queryParams: this.returnTo(s.id) })).slice(1),
        back: this.returnTo(s.id),
        tooltip: [s.patient, s.reason, s.cage, s.vet].filter(Boolean).join(' · ')
          + ` (${s.admitted_at}${s.discharged_at ? ' – ' + s.discharged_at
            : s.expected_discharge ? ' … ' + this.i18n.t('Expected out') + ' ' + s.expected_discharge : ' …'})`
          + (look === 'overdue' ? ' · ' + this.i18n.t('Overdue for discharge') : ''),
      });
    }

    return rows;
  });

  /**
   * The week's stays as they are being drawn **now**: the ones the server
   * sent, with the end being dragged where the hand has it [249]. A stay
   * dragged into a week it does not reach is not among them at all — it is
   * added, from the row the drag is holding — which is what lets an expected
   * day be pulled into next week and seen landing there.
   */
  private staysDrawn = computed<Stay[]>(() => {
    const g = this.stayDrag();
    const held = this.stayHeld();
    const list = this.stays();
    if (!g || !held || held.id !== g.id) return list;
    const patched: Stay = g.end === 'in'
      ? { ...held, admitted_at: `${g.day} ${held.admitted_at.slice(11)}` }
      : { ...held, expected_discharge: g.day };

    return list.some(s => s.id === g.id) ? list.map(s => (s.id === g.id ? patched : s)) : [...list, patched];
  });

  /**
   * How a stay is coloured, and which legend chip switches it: its status —
   * or `overdue`, for an animal still in hospital after the day it was
   * expected out (the list's «Overdue for discharge» section). Read from the
   * stay as drawn, so pulling the expected day past today recolours the bar
   * under the hand.
   */
  private wardLook(s: Stay): string {
    return s.status === 'in' && s.discharged_at === null && !!s.expected_discharge
      && s.expected_discharge < this.today ? 'overdue' : s.status;
  }

  protected noStays = computed(() => this.tab() === 'ward' && this.wardReady() && !this.wardRows().length);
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

  /**
   * How wide one day column is drawn, in pixels, measured as the grid resizes:
   * the corner icons are placed in pixels from a card's right edge while the
   * card is a percentage of the day, so only this says whether they fit.
   */
  private readonly gridEl = viewChild<ElementRef<HTMLElement>>('calGrid');
  private readonly dayPx = signal(0);

  /**
   * Whether the corner icon `fromRight` pixels in from the card's right edge
   * would leave too little of the card for its name — a week on a phone, a
   * lane of a busy hour. Such an icon is not drawn: a button nobody can read
   * the card past is worse than none, and the card's own page has them all.
   * `whole` asks the same of the card widened to the whole day, as a hovered
   * one is (`.cal-group:hover`), so an icon hidden in its lane comes back then.
   */
  protected cramped(a: Placed, fromRight: number, whole = false): boolean {
    const day = this.dayPx();
    return day > 0 && (day * (whole ? 100 : a.width)) / 100 - 3 < fromRight + CARD_TEXT_PX;
  }

  /** Appointment blocks per day, positioned as % of the day column. */
  protected placed = computed(() => {
    const { first, last } = this.hours();
    const total = (last - first) * 60;
    const rooms = this.manyRooms();
    const byDay: Partial<Record<string, Placed[]>> = {};
    const hidden = this.hiddenStatuses();
    for (const a of this.appointments()) {
      if (hidden.has(a.status)) continue; // switched off in the legend [249]
      const [start, end] = span(a);
      const time = a.start_time.slice(11, 16);
      (byDay[a.start_time.slice(0, 10)] ??= []).push({
        ...a, start, end, time, top: 0, height: 0, left: 0, width: 100, short: end - start < 20,
        deletable: this.meta.canDelete('appointments', { ...a }),
        // Not once its pet is gone (deleted, or with its owner): the day it was
        // booked on stands as it was, and nobody is left to tell or to see.
        movable: a.status === 'scheduled' && !!a.patient_id,
        smsIcon: a.reach_sms || !!a.sms_sent_at,
        emailIcon: a.reach_email || !!a.email_sent_at,
        href: this.router.serializeUrl(this.router.createUrlTree(['/records/appointments', a.id], { queryParams: this.returnTo(a.id) })).slice(1),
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
        // A card is as wide as its cluster needs: alone in its hours it takes
        // the whole day column, and two that overlap take half each as they
        // always did. A lone card drawn half-width was the grid saying
        // something untrue about the hour — half of it booked, half of it free
        // — to keep a slot clickable beside it that was already taken; the
        // hours above and below it are the ones a clinic actually books into.
        const wide = lanes.length;
        for (const ev of cluster) {
          ev.top = ((ev.start - first * 60) / total) * 100;
          ev.height = ((ev.end - ev.start) / total) * 100;
          ev.width = 100 / wide;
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
    // The tab travels with ‹ › and «Today», which write the whole query
    // rather than merging into it: stepping a week must not land on the
    // other tab.
    const tab = this.tab() === 'ward' ? 'ward' : null;
    return { prev: { week: shift(-1), vet, room, view, tab }, today: { week: null, vet, room, view, tab },
      next: { week: shift(1), vet, room, view, tab } };
  });
  /**
   * Where a record opened from this page returns to: this week, this vet, this
   * room — **and the row it was opened from** (`?at=`), so a Cancel, a save or
   * a delete comes back to the card or the bar the reader left and not to the
   * top of the week. It is worked out per row and kept on the row (`placed()`,
   * `wardRows()`) rather than called from a binding: a new object made on
   * every change detection is the one thing this page does not do.
   */
  private returnTo(at: string): { return: string } {
    return { return: this.calendarUrl(this.monday(), this.vet(), this.room(), at) };
  }
  /**
   * «+ New», as the tab it is drawn on means it [250]. It wrote the **diary's**
   * parameters on both tabs until then — `status=scheduled`, a start and an end
   * time, a room — and a new stay opened with an appointment's status already in
   * its box, which the save then refused in the clinic's own face: «Κατάσταση: η
   * τιμή «scheduled» δεν είναι μία από…». A form is pre-filled from where the
   * reader pressed the button, and on the ward that is a day and nothing else:
   * a stay's status is «in» by its own default, and the hour an animal came in
   * is the clinic's to type.
   */
  protected newButtonParams = computed(() => {
    const day = this.monday() >= this.today ? this.monday() : this.today;

    return this.tab() === 'ward'
      ? { admitted_at: `${day}T09:00`, return: this.calendarUrl(this.monday(), this.vet(), this.room()) }
      : this.newParams(day, '09:00');
  });
  /**
   * The same appointments as a list: the days on screen as its period — the
   * week, or the one day — and the vet and the room it is narrowed to, under
   * the names the list filters by. Newest first, because a list is read down
   * from the top while a grid is read across; and the dates are then the
   * reader's to widen to a month or a year, which is the whole point of
   * leaving the calendar for it.
   */
  protected listParams = computed(() => {
    const from = this.from();
    const to = ymd(addDays(parseYmd(from), this.days() - 1));
    // The ward's list is narrowed the same way and sorted by its own date;
    // neither the vet nor the room goes with it, for the reason the tab
    // hides both (App\Services\CalendarService::ward).
    if (this.tab() === 'ward') return { from, to, sort: 'admitted_at', dir: 'desc' };

    return {
      from,
      to,
      veterinarian_id: this.vet() || null,
      room_id: this.room() || null,
      sort: 'start_time',
      dir: 'desc',
    };
  });
  /** Which list the «List» button opens: the one the tab is showing. */
  protected listLink = computed(() => (this.tab() === 'ward' ? '/records/hospitalizations' : '/records/appointments'));
  /** And which card «+ New» writes, with this week to come back to. */
  protected newLink = computed(() => (this.tab() === 'ward' ? '/records/hospitalizations/new' : '/records/appointments/new'));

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
    // Each week is fetched only while its own tab is open, and both are kept:
    // going back and forth between the two costs nothing, and the ward is
    // never made to wait behind a diary nobody is looking at — which is what
    // the loading screen over an already-drawn ward was.
    effect(() => {
      const [tab, monday, vet, room, key] = [this.tab(), this.monday(), this.vet(), this.room(), this.key()];
      untracked(() => (tab === 'appointments' ? this.load(monday, vet, room, key) : undefined));
    });
    // The day column's width, for the corner icons (`cramped`). The grid is
    // drawn again with the tab, so it is watched afresh each time it is.
    effect(onCleanup => {
      const grid = this.gridEl()?.nativeElement;
      if (!grid || typeof ResizeObserver !== 'function') return;
      const watch = new ResizeObserver(() => this.dayPx.set(grid.querySelector<HTMLElement>('.cal-day')?.clientWidth ?? 0));
      watch.observe(grid);
      onCleanup(() => watch.disconnect());
    });
    effect(() => {
      const [tab, monday] = [this.tab(), this.monday()];
      untracked(() => (tab === 'ward' ? this.loadWard(monday) : undefined));
    });
    // The row the address was opened on (`?at=`), once the week holding it is
    // drawn: the rows are read here so that every week arriving is another try
    // at finding it, the grid being drawn before them.
    effect(() => {
      const id = this.askedAt();
      const drawn = this.tab() === 'ward' ? this.wardRows().length : Object.keys(this.placed()).length;
      untracked(() => (id !== '' && drawn > 0 ? this.bringIn(id) : undefined));
    });
    pollWhileVisible(() => this.recheckEmail(), SLOW_POLL_MS);
    // And when anybody here tells an owner anything [333], so an appointment
    // somebody has already written about stops offering to write again.
    watchTold(() => void this.reread());
    // A drag holds listeners on the window and may hold a timer: leaving the
    // page mid-drag (the ‹ › links are still there) must take both away. Both
    // drags, the diary's and the ward's.
    inject(DestroyRef).onDestroy(() => {
      this.stopDrag();
      this.stopStayDrag();
      clearTimeout(this.ringOff); // the ring's own clock, on a page left before it rings off
    });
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
    // a background prefetch of it is already under way — but **never while a
    // card is being carried**: travel faster than the prefetch would otherwise
    // take the whole calendar off the screen, hand and ghost with it. Such a
    // week is fetched quietly behind its own grid, which the template keeps
    // drawn for the length of the drag.
    const quiet = !!this.drag();
    if (!quiet) this.loading.start();
    try {
      const week = await this.fetch(key, monday, vet, room);
      if (key !== this.key()) return; // navigated on meanwhile
      this.loaded.set({ key, week });
      this.prefetchAround(monday, vet, room);
    } catch {
      // keep the empty grid; the next navigation retries
    } finally {
      if (!quiet) this.loading.stop();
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
    await this.reread();
  }

  /**
   * The week again, from the server, keeping no cached copy of it — what is
   * drawn on it has changed under this browser and every cached week carries
   * the same flags.
   *
   * Asked by two different pieces of news, which is why it is its own method:
   * an owner who has confirmed their address (above), and **somebody else
   * here having told an owner something** [333] — the tick on an appointment
   * is the clinic's doing, not this browser's, and a calendar still offering
   * «Send» for a message already gone is how an owner is written to twice.
   *
   * The week on screen stays drawn while the fresh one is fetched (`loaded`
   * is only replaced once it is here), so nothing blinks, and a failure says
   * nothing: nobody asked for this read.
   */
  private async reread(): Promise<void> {
    if (!this.ready()) return;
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

  /**
   * The ward week. The grid is drawn before it arrives, as the diary's is,
   * so the days and the headings do not jump; the bars appear in them.
   */
  private async loadWard(monday: string): Promise<void> {
    let p = this.wardCache.get(monday);
    if (!p) {
      p = this.api.get<WardWeek>('calendar/ward', { week: monday }, true);
      p.catch(() => this.wardCache.delete(monday)); // let a failed week be retried
      this.wardCache.set(monday, p);
    }
    try {
      const week = await p;
      if (monday !== this.monday()) return; // navigated on meanwhile
      this.wardLoaded.set({ monday, week });
    } catch {
      // keep the empty grid; the next navigation retries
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

  /**
   * The week, the vet, the room, the view, the tab: how this page is being
   * read, into its address and never onto the history — `core/same-page.ts`
   * [292] is the whole of why, and Back from here is the page the calendar was
   * opened from rather than the room before this one.
   */
  protected go(params: { week?: string | null; vet?: string | null; room?: string | null; view?: string | null; tab?: string | null }): void {
    if (params.week === '') return; // half-typed date
    // And the row the week was opened on goes with it: another date, another
    // vet, another room is the reader saying what the page is about now, and
    // it is no longer that one card (the ‹ › links drop it the same way, by
    // writing the whole query without it).
    samePage(this.router, this.route, { ...params, at: null });
  }

  /* ------------------------------------- the row the week was opened on */

  /**
   * Which row wears the ring, if any — the template draws it off this, so the
   * mark is the component's state and not a class put on an element behind
   * Angular's back, which the next week drawn would take off again.
   */
  protected found = signal('');
  /**
   * The row already brought in. A week is read again here for several reasons
   * — the slow poll for a confirmed address, a card dropped on another hour, a
   * booking made in the dialog — and every one of them would otherwise pull
   * the page back to `?at=` again, under a reader who had scrolled on.
   */
  private brought = '';
  /** The ring's own clock (`FOUND_MS`), stopped if the page is left before it rings off. */
  private ringOff?: ReturnType<typeof setTimeout>;
  /** For `afterNextRender` outside the constructor: a row is measured once it is drawn. */
  private injector = inject(Injector);

  /**
   * Bring the row the address was opened on into view, mark it, and put the
   * keyboard on it — **once**, and only once it is actually drawn.
   *
   * The grid is drawn before its rows arrive (that is the whole point of the
   * caching here), so this is tried again on every week that arrives and
   * gives up quietly where the row is in none of them: another week, another
   * day, another vet's, or deleted since the link was written. It is `brought`
   * only on the attempt that found it, which is what makes «once» mean once
   * the row was there.
   *
   * It measures after the render and not in a frame of its own
   * (`afterNextRender`, as `core/fold.ts` does and for the same reason): asked
   * any earlier, the card it is looking for is not in the page yet.
   */
  private bringIn(id: string): void {
    if (id === this.brought) return;
    afterNextRender(() => {
      const el = this.rowEl(id);
      if (!el) return;
      this.brought = id;
      if (!this.whollyShown(el)) {
        // The window for the hours and `.cal-scroll` for the days: a card in
        // Friday's column on a phone is off the side of the grid and not of
        // the page, and one `scrollIntoView` says both. Smoothly, so what the
        // reader sees is the week travelling to the card rather than a
        // different week — and instantly where motion is not wanted.
        el.scrollIntoView({
          block: 'center',
          inline: 'center',
          behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth',
        });
      }
      // The keyboard lands on it too, so ↑/↓ and Enter are about the card that
      // is on screen (`core/key-nav.ts`) — but it is never taken out of
      // something already being used: a page just opened has the focus on
      // nothing at all, and that is the one case this can be sure of. The
      // scrolling is ours, done or deliberately not done just above, so the
      // focus is told to leave it alone.
      const live = document.activeElement;
      if (!live || live === document.body) {
        el.focus({ preventScroll: true });
        this.quiet.set(id);
      }
      this.found.set(id);
      clearTimeout(this.ringOff);
      this.ringOff = setTimeout(() => this.found.set(''), FOUND_MS);
    }, { injector: this.injector });
  }

  /** The card or the bar for one code, in whichever of the two weeks is drawn. */
  private rowEl(id: string): HTMLElement | null {
    const rows = document.querySelectorAll<HTMLElement>('.cal-event[data-at], .ward-bar[data-at]');

    // By the attribute's value and not by a selector built out of it: a code is
    // a value and has no business being read as part of a query.
    return Array.from(rows).find(el => el.dataset['at'] === id) ?? null;
  }

  /**
   * Whether a row is already whole on screen, in which case nothing moves —
   * the rule a fold already follows (`core/fold.ts`). The page is read under
   * whatever is stuck over the top of it, which is what `pageBand` knows, and
   * the days are read inside their own pane.
   */
  private whollyShown(el: HTMLElement): boolean {
    const band = pageBand();
    const box = el.getBoundingClientRect();
    const top = band.top();
    if (box.top < top || box.bottom > top + band.height()) return false;
    const pane = el.closest<HTMLElement>('.cal-scroll')?.getBoundingClientRect();

    return !pane || (box.left >= pane.left && box.right <= pane.right);
  }

  /* --------------------------------------------- drag to another time */

  protected drag = signal<Drag | null>(null);
  private pointer: { a: Placed; x: number; y: number; started: boolean; grab: number; mode: 'move' | 'resize' } | null = null;
  private dragged = false; // swallow the click that ends a drag
  /** Which way the week is being stepped while the card is held at an edge, and the timer stepping it. */
  private edge: { dir: 1 | -1; timer: ReturnType<typeof setTimeout> } | null = null;
  /**
   * Whether the grid is pulled back: the carousel's «see where you are
   * going». It is let back out **when the card is dropped** and at no other
   * moment [180] — coming back into a week only stops the stepping, since a
   * grid that sprang back to its own size there would move every day and hour
   * out from under the hand at the very moment the reader is aiming at one.
   */
  protected zoomed = signal(false);
  /**
   * And the point it is pulled back **from**: where the card was held when it
   * reached an edge, so that what is under the hand stays under it. It is kept
   * after the grid is let out again and only ever replaced by the next pull
   * back [183] — a `transform-origin` is not a thing that can be *transitioned*,
   * so taking it away at the drop moved the still-shrunken box across the page
   * in one frame and only then eased it open. Left where it is, the drop is
   * the one thing it should be: the same picture growing from the size it is
   * at. Setting it afresh costs nothing, being done while the grid is at its
   * own size, where an origin has nothing to work on.
   */
  protected zoomFrom = signal<string | null>(null);
  /** Takes the drag's window listeners off again (see `listen`). */
  private unlisten: (() => void) | null = null;
  /** The last place the pointer was seen, which the scrolling reads the ghost from again (see `place`). */
  private at: { x: number; y: number } | null = null;
  /** The frame loop scrolling the page under a card held at its top or foot (see `follow`). */
  private scroller: number | null = null;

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
    this.listen(event);
  }

  /** The card's bottom edge: drag to change the end time (the start stays). */
  protected resizeStart(event: PointerEvent, a: Placed): void {
    if (!a.movable || event.button !== 0) return;
    event.stopPropagation(); // not a move
    this.pointer = { a, x: event.clientX, y: event.clientY, started: false, grab: 0, mode: 'resize' };
    this.listen(event);
  }

  /**
   * The drag's listeners are the **window's**, not the card's: a drag that
   * steps the week on outlives the card it started from — that week is no
   * longer drawn — and handlers bound to the card would go with it, leaving a
   * ghost nothing could drop. The pointer is still captured as well, so while
   * the card is there the drag follows the pointer off the grid and the click
   * that ends it lands on the card.
   */
  private listen(event: PointerEvent, handlers?: { move: (e: PointerEvent) => void; up: () => void; cancel: () => void }): void {
    this.unlisten?.();
    const move = handlers ? handlers.move : (e: PointerEvent) => this.dragMove(e);
    const up = handlers ? handlers.up : () => this.dragEnd();
    const cancel = handlers ? handlers.cancel : () => this.dragCancel();
    addEventListener('pointermove', move, { passive: false });
    addEventListener('pointerup', up);
    addEventListener('pointercancel', cancel);
    this.unlisten = () => {
      removeEventListener('pointermove', move);
      removeEventListener('pointerup', up);
      removeEventListener('pointercancel', cancel);
      this.unlisten = null;
    };
    (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId);
  }

  private dragMove(event: PointerEvent): void {
    const p = this.pointer;
    if (!p) return;
    if (!p.started) {
      if (Math.hypot(event.clientX - p.x, event.clientY - p.y) < (p.mode === 'resize' ? 3 : 6)) return; // a click, not a drag yet
      p.started = true;
      const day = this.dayAt(p.x, p.y);
      p.grab = day ? this.minuteAt(day, p.y) - p.a.start : 0; // keep the card where it was grabbed
    }
    event.preventDefault();
    this.at = { x: event.clientX, y: event.clientY };
    this.place();
  }

  /**
   * Where the card would land, worked out from the last place the pointer was
   * seen rather than from an event — because it is asked again, with the hand
   * perfectly still, every frame the page scrolls under it.
   */
  private place(): void {
    const p = this.pointer;
    const at = this.at;
    if (!p?.started || !at) return;
    const { open, close, step } = this.clinic();
    this.follow(); // top or foot of the screen: the page comes to meet the card
    if (p.mode === 'resize') {
      // Same day, same start: the end follows the pointer, at least one step long, until closing.
      const date = p.a.start_time.slice(0, 10);
      const own = document.querySelector<HTMLElement>(`.cal-day[data-date="${date}"]`);
      if (!own) return;
      const end = Math.min(Math.max(Math.round(this.minuteAt(own, at.y) / step) * step, p.a.start + step), close);
      this.drag.set({ id: p.a.id, date, start: p.a.start, duration: end - p.a.start, ok: true, mode: 'resize' });
      return;
    }
    const day = this.dayAt(at.x, at.y);
    // Asked before the day below, since the far right of the grid may be past
    // the last column, where there is no day to land on at all.
    this.atEdge(at.x, at.y);
    if (!day) return;
    const duration = p.a.end - p.a.start;
    const raw = this.minuteAt(day, at.y) - p.grab;
    const start = Math.min(Math.max(Math.round(raw / step) * step, open), Math.max(open, close - duration));
    const date = day.dataset['date']!;
    this.drag.set({ id: p.a.id, date, start, duration, ok: this.fits(date, start, duration), mode: 'move' });
  }

  /**
   * An hour off the top or the foot of the screen is reached by **carrying the
   * card there**: the page then scrolls to meet it, a frame at a time and the
   * faster the deeper into the band the card is held, which is the up-and-down
   * answer to what holding it at a side edge does across the weeks. A day is
   * twelve hours tall and a screen holds about seven of them, so without it an
   * early appointment could not be dragged to the evening at all without
   * letting go half way. The ghost is worked out again after every frame
   * (`place`), so the time under a still hand climbs with the grid; the page's
   * own ends stop it, there being nothing to scroll into.
   */
  private follow(): void {
    if (this.scroller !== null || !this.scrollSpeed()) return; // one loop, and only where there is somewhere to go
    const frame = (): void => {
      const speed = this.scrollSpeed();
      if (!speed) {
        this.scroller = null;
        return;
      }
      scrollBy(0, speed);
      this.place();
      this.scroller = requestAnimationFrame(frame);
    };
    this.scroller = requestAnimationFrame(frame);
  }

  /** Pixels a frame, towards whichever end of the screen the card is being held at; 0 anywhere else. */
  private scrollSpeed(): number {
    const y = this.at?.y;
    if (y === undefined || !this.pointer?.started) return 0;
    const into = y < SCROLL_BAND ? (y - SCROLL_BAND) / SCROLL_BAND : y > innerHeight - SCROLL_BAND ? (y - (innerHeight - SCROLL_BAND)) / SCROLL_BAND : 0;
    if (!into) return 0;
    const page = document.scrollingElement;
    if (!page) return 0;
    const room = into < 0 ? page.scrollTop : page.scrollHeight - page.clientHeight - page.scrollTop;
    return room > 1 ? Math.max(-1, Math.min(1, into)) * SCROLL_MAX : 0;
  }

  /**
   * Where a moved appointment may land: anywhere in the clinic's hours, done
   * before closing time — **the past included** [249]. A card could only be
   * carried forwards until then, on the reasoning that a booking is a promise;
   * but half of what is done to a week that has passed is putting it right («he
   * came at nine, not at eleven»), and that correction had to be made on the
   * card's own form over a calendar where the card was under the hand all
   * along. Nothing is sent about an hour that has gone, so a card dropped
   * behind today writes to nobody.
   */
  private fits(date: string, start: number, duration: number): boolean {
    return start + duration <= this.clinic().close;
  }

  /**
   * A card held at the grid's far right steps the calendar on by a week — at
   * its far left (the hours column), back one — so an appointment can be moved
   * to a week that was never on screen. The drag lives through it (`listen`),
   * and the landing day travels with it, so the ghost is on the same weekday
   * of the week now drawn and the card can simply be dropped there. The
   * pointer has to **stay** at the edge: nothing moves for `EDGE_WAIT_MS`, so
   * a card dragged past the last column on its way somewhere else is left
   * where it is, and then a week every `EDGE_STEP_MS` — a **second** between
   * the steps, which is the length of a deliberate hold rather than of a
   * hesitation, so a week is never crossed unmeant; it is also slow enough
   * that the week stepped into is the one already prefetched. In the day view
   * it is a day at a time, which is what ‹ › do there too.
   *
   * The zones are **outside the days themselves**, which is what makes them
   * widen as the grid pulls back: the margin the zoom opens up around the week
   * is the travelling, and the card cannot be at the edge and over a day at
   * once. The right one is kept within the pointer's reach all the same, for
   * the grid that fills its box.
   */
  private atEdge(x: number, y: number): void {
    const box = document.querySelector('.cal-scroll')?.getBoundingClientRect();
    const days = document.querySelectorAll<HTMLElement>('.cal-day');
    const [first, last] = [days[0]?.getBoundingClientRect(), days[days.length - 1]?.getBoundingClientRect()];
    if (!box || !first || !last) return; // between weeks, with no grid drawn: whatever is counting down keeps counting
    const dir: 1 | -1 | 0 = x >= Math.min(last.right, box.right - EDGE_PX) ? 1 : x <= first.left ? -1 : 0;
    if (!dir) {
      this.leaveEdge();
      return;
    }
    // Pulled back around the point the card is held at, and around it alone:
    // the origin is taken while the grid is still at its own size and kept
    // until it is let back out, or the zoom would walk as the pointer does.
    if (!this.zoomed()) {
      this.zoomFrom.set(`${x - box.left}px ${y - box.top}px`);
      this.zoomed.set(true);
    }
    if (this.edge?.dir === dir) return; // already counting down that way
    if (this.edge) clearTimeout(this.edge.timer); // swung to the other edge: a new countdown, still pulled back
    const step = (): void => {
      // Not while the next week is still being fetched: the grid is not drawn
      // then, and a second step over the same wait would skip a week unseen.
      if (this.ready()) this.stepDrag(dir);
      this.edge = { dir, timer: setTimeout(step, EDGE_STEP_MS) };
    };
    this.edge = { dir, timer: setTimeout(step, EDGE_WAIT_MS) };
  }

  /** Back into a week, or the card let go of: the stepping stops. The pulling back is `stopDrag`'s to undo. */
  private leaveEdge(): void {
    if (this.edge) clearTimeout(this.edge.timer);
    this.edge = null;
  }

  /**
   * One step of that: the week shown and the landing day move together. The
   * weeks crossed on the way leave nothing in the history, as nothing `go`
   * writes does [292] — a card held at the edge for a few seconds would
   * otherwise push a dozen entries, and none of them is somewhere the reader
   * went.
   */
  private stepDrag(dir: 1 | -1): void {
    const days = this.days() * dir;
    this.go({ week: ymd(addDays(parseYmd(this.from()), days)) });
    const g = this.drag();
    if (g) {
      const date = ymd(addDays(parseYmd(g.date), days));
      this.drag.set({ ...g, date, ok: this.fits(date, g.start, g.duration) });
    }
    this.slide(dir);
  }

  /**
   * And the week that has taken the other's place comes in from the side it
   * came from, the ghost riding in with it. The grid is the one element that
   * stays while its contents are replaced, so the animation is asked of it
   * here rather than written as a class the template would have to toggle off
   * and on again to replay. It is drawn inside the pulled-back box, whose
   * overflow is hidden while that lasts, so nothing of the week arriving is
   * seen outside the calendar and no scrollbar answers it.
   */
  private slide(dir: 1 | -1, selector = '.cal'): void {
    const cal = document.querySelector(selector);
    if (!cal || (typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches)) return;
    cal.animate([{ transform: `translateX(${dir * 9}%)`, opacity: 0.15 }, { transform: 'none', opacity: 1 }],
      { duration: SLIDE_MS, easing: 'cubic-bezier(.33,.9,.35,1)' });
  }

  private dragEnd(): void {
    const p = this.pointer;
    const g = this.drag();
    this.stopDrag();
    this.catchUp();
    if (!p?.started) return;
    this.dragged = true;
    setTimeout(() => (this.dragged = false));
    if (!g?.ok) return;
    const changed = g.mode === 'resize' ? g.duration !== p.a.end - p.a.start : g.date !== p.a.start_time.slice(0, 10) || g.start !== p.a.start;
    if (changed) this.move(p.a, g);
  }

  private dragCancel(): void {
    this.stopDrag();
    this.catchUp();
  }

  /**
   * A card let go of in a week that is still arriving: it was being fetched
   * quietly behind its own grid, and with the drag over that grid goes too.
   * The week is simply asked for again — the request already in flight is the
   * one that answers it — so the rest of the wait is covered by the loading
   * screen, as any other navigation's is. Not part of `stopDrag`, which the
   * page also calls on its way out, where a loading screen has no business.
   */
  private catchUp(): void {
    if (!this.ready()) void this.load(this.monday(), this.vet(), this.room(), this.key());
  }

  /**
   * Everything a drag holds: the pointer, the ghost, the week-stepping timer,
   * the window's listeners — and the pulling back, which is let out **here**
   * and nowhere else, so the calendar is at its own size again exactly when
   * the card is out of the hand.
   */
  private stopDrag(): void {
    this.pointer = null;
    this.at = null;
    this.drag.set(null);
    this.leaveEdge();
    if (this.scroller !== null) cancelAnimationFrame(this.scroller);
    this.scroller = null;
    this.zoomed.set(false); // the origin stays with it, or the grid would jump before it opened
    this.unlisten?.();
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
    const shift = (x: Appointment): Appointment => (x.id !== a.id ? x : {
      ...x,
      start_time: start,
      end_time: end ?? (x.end_time ? `${g.date} ${hhmm(g.start + (minutes(x.end_time) - minutes(x.start_time)))}:00` : null),
      ...(retimed ? { sms_sent_at: null, email_sent_at: null } : {}),
    });
    const before = this.loaded();
    if (!before) return;
    // Whether what is loaded is the week being looked at: it is not when a
    // card is dropped in a week stepped into whose own appointments are still
    // arriving, and there is then nothing on screen to change by hand — the
    // answer below reads that week again instead.
    const here = before.key === this.key();
    if (here) {
      const list = before.week.appointments;
      // Dropped into a week stepped to during the drag: it is not in the week
      // on screen to be shifted, so the shifted one is added to it instead.
      // (What `shift` returns carries the card's layout fields too; `placed()`
      // works every one of them out again from the row, so none is read.)
      const next = list.some(x => x.id === a.id) ? list.map(shift) : [...list, shift(a)];
      this.loaded.set({ key: before.key, week: { ...before.week, appointments: next } });
    }
    // Asked with the card already where it was dropped [424], so the clinic
    // answers about what it can see: the owner and the vet are offered the new
    // hour, and the card standing at the old one read as though the drag had
    // not taken. `a` is the card as it was, which is what the question needs
    // (what was sent, and when it was).
    // The vet's calendar holds the end as well, so a resize asks about the vet too [419].
    const retell = retimed || end ? await this.askMoved(a, start, retimed, end) : [];
    if (retell === null) {
      // The question itself was cancelled: nothing moves, and the card goes back.
      if (here && this.loaded()?.key === before.key) this.loaded.set(before);
      return;
    }
    try {
      const r = await this.api.patch<{ message: string; warnings?: string[]; data: Appointment; notify: NotifyState | null;
        vet_invite: { reach: boolean; can: boolean; invited_at: string | null } | null }>(
        `calendar/appointments/${encodeURIComponent(a.id)}`,
        end ? { start_time: start, end_time: end } : { start_time: start });
      // What may be sent about it now that it is there, as the server says of the
      // hour it has landed at: an appointment dragged out of the past can be
      // written about again, and its buttons have to come alive where it lands
      // rather than staying grey until the week is read over.
      if (here && r.notify) this.restate(a.id, r.notify);
      // The vet's calendar icon likewise [429]: may it be sent at the new hour,
      // and when it last went.
      if (here && r.vet_invite) this.restateInvite(a.id, r.vet_invite);
      // Only now that it really has moved: the owner is written to about the
      // time it is at, and the card says so again.
      const told = await this.off.tell('appointment', a.id, retell.filter(c => !VET_CHOICES.includes(c)));
      // And its vet, where that box was left ticked: the same event, at its new hour.
      const vet = await this.vetRetell.send(a.id, retell);
      if (vet.at) this.invited(a, vet.at);
      // Moved, and still worth a word: the room it has landed in may be taken at
      // that hour, which is said in amber and never a reason to put it back.
      const warned = r.warnings ?? [];
      this.flash.next([r.message, ...warned, ...told.said, ...vet.said].join(' '),
        warned.length || told.failed || vet.failed ? 'warning' : 'success');
      // Other cached weeks, vets and rooms may show it too: refetch those when visited.
      for (const key of [...this.cache.keys()]) {
        if (key !== before.key || !here) {
          this.cache.delete(key);
          this.received.delete(key);
        }
      }
      if (here) {
        const shown = this.loaded()!;
        this.received.set(shown.key, shown.week);
        this.cache.set(shown.key, Promise.resolve(shown.week));
      } else {
        // The week on screen was still arriving when the card was dropped in
        // it, and what it was fetched with is older than the move: it is read
        // again, now that there is no drag for a loading screen to interrupt.
        void this.load(this.monday(), this.vet(), this.room(), this.key());
      }
      for (const [channel, at] of Object.entries(told.at)) {
        this.notified(a, channel as 'sms' | 'email', at);
      }
      this.meta.invalidate('appointments');
    } catch (e) {
      if (here && this.loaded()?.key === before.key) this.loaded.set(before); // nothing was drawn by hand when it wasn't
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

  /** The vet's invitation as the server answers of the hour the card has landed at (PATCH's `vet_invite`). */
  private restateInvite(id: string, s: { reach: boolean; can: boolean; invited_at: string | null }): void {
    const shown = this.loaded();
    if (!shown) return;
    const apply = (x: Appointment): Appointment => (x.id !== id ? x
      : { ...x, invite_reach: s.reach, can_invite: s.can, vet_invited_at: s.invited_at });
    this.loaded.set({ key: shown.key, week: { ...shown.week, appointments: shown.week.appointments.map(apply) } });
  }

  /**
   * The card whose icons stay shown after one of them was pressed [431]: the
   * button loses its focus while it sends, and the question a press opens
   * covers the card, and the icons would fade out from under the answer. They
   * go as soon as the pointer leaves the card [433] — or, where a question
   * was open, once it closes with the pointer no longer on the card.
   */
  protected held = signal<string | null>(null);
  /**
   * The card focused for the reader on arriving (`?at=`): a focused group shows
   * its icons, and this one was focused by the page, not by the reader — so they
   * show only under the pointer, as every other card's do, until a key is pressed.
   */
  protected quiet = signal('');

  /** The pointer has left the card: its icons go, unless a question it opened is still being answered. */
  protected leave(id: string): void {
    if (this.held() === id && !this.dialog.open()) this.held.set(null);
  }

  /** The question closed: a held card whose group the pointer is not over lets its icons go. */
  private releaseAfterQuestion = effect(() => {
    if (this.dialog.open()) return;
    untracked(() => {
      if (this.held() === null) return;
      const over = [...document.querySelectorAll('.cal-group.held > *')].some(el => el.matches(':hover'));
      if (!over) this.held.set(null);
    });
  });

  protected hold(event: Event, id: string): void {
    if ((event.target as Element | null)?.closest('.cal-notify')) this.held.set(id);
  }

  protected release(id: string): void {
    if (this.held() !== null && this.held() !== id) this.held.set(null);
  }

  /** Its vet has been sent it: kept in the week on screen and in every cached one, as the owner's ticks are. */
  protected invited(a: Placed, at: string): void {
    const mark = (x: Appointment): Appointment => (x.id === a.id ? { ...x, vet_invited_at: at } : x);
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
   * What may be sent about a moved appointment, and whether the owner has been
   * told, as the server answers of the time it has landed at (PATCH's
   * `notify`) — the same five answers every row of the week carries, and the
   * same ones a record's own card draws its buttons from. Nothing else of the
   * card is touched: the hour has changed, not the owner or the pet.
   */
  private restate(id: string, s: NotifyState): void {
    const shown = this.loaded();
    if (!shown) return;
    const apply = (x: Appointment): Appointment => (x.id !== id ? x : {
      ...x,
      sms_sent_at: s.sms_sent_at,
      email_sent_at: s.email_sent_at,
      can_sms: s.can_sms,
      can_email: s.can_email,
      reach_sms: s.reach_sms,
      reach_email: s.reach_email,
      email_unconfirmed: s.email_unconfirmed,
      opted_out: s.opted_out,
    });
    this.loaded.set({ key: shown.key, week: { ...shown.week, appointments: shown.week.appointments.map(apply) } });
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
  private async askMoved(a: Placed, start: string, retimed: boolean, end?: string): Promise<string[] | null> {
    // The owner only about a new hour, and only one who was told the old one.
    const owner = retimed && (a.sms_sent_at || a.email_sent_at)
      ? this.off.choices(await this.off.offer('appointments', a.id, 'appointment', start.slice(0, 16)))
      : [];
    // The vet about any new hour or end, where they have the event already: the
    // week says whether it was ever sent, so one never sent asks nothing.
    const vet = a.vet_invited_at ? await this.vetRetell.changeChoices(a.id) : [];
    const choices = [...owner, ...vet];
    if (!choices.length) return [];
    const answer = await this.dialog.ask({
      title: retimed
        ? this.i18n.t('Move the appointment to %s?', `${start.slice(0, 10)} ${start.slice(11, 16)}`)
        : this.i18n.t('End the appointment at %s?', (end ?? '').slice(11, 16)),
      message: a.patient ?? undefined,
      choices,
      choicesTitle: owner.length ? this.off.movedTitle() : undefined,
      confirm: this.i18n.t('Move'),
    });

    return answer.ok ? answer.picked : null;
  }

  /* ------------------------------------- the ward's own drag: a stay's ends */

  /**
   * The end being pulled, as the **day** it now points at [249]. A date and
   * not a column, because a drag can cross into another week (`stayEdge`) and
   * a column means a different day there; the bar is drawn from this by
   * patching the stay itself (`wardRows`), so what is seen under the hand is
   * the same arithmetic as the saved thing and cannot read differently from it.
   */
  protected stayDrag = signal<{ id: string; end: 'in' | 'out'; day: string } | null>(null);
  /**
   * The stay taken hold of, kept whole and in a signal of its own: a drag that
   * steps into a week this stay is not drawn in still has to draw it, and the
   * row it is drawn from has to be something the week can be computed over.
   */
  private stayHeld = signal<Stay | null>(null);
  private stayPointer: { s: Stay; end: 'in' | 'out'; x: number; started: boolean } | null = null;
  /** The last place the pointer was seen across the grid, which the week-stepping reads the end from again. */
  private atX: number | null = null;

  /**
   * A stay taken by the day it came in, or by the day it is expected out
   * [248][249] — and only while the animal is **in**.
   *
   * A stay that has ended is two facts of record: the day it came in and the
   * day it went home, both things that happened, and a grid where a hand can
   * slip is no place to correct them (its card is). A stay still on is the
   * other thing: the day it came in is a fact, and the day it is expected out
   * is a **plan** — what the owner was told to expect, no part of what was
   * done — and a plan is what is worth pulling about, because it changes on
   * the ward round and not at a desk.
   *
   * So the left-hand handle writes the day it came in, keeping the hour the
   * clinic typed; the right-hand one writes `expected_discharge`, which is a
   * day and has no hour at all. Neither can send an animal home or bring one
   * back: the discharge is an hour, a status and usually a summary, and stays
   * on the card.
   */
  protected stayResizeStart(event: PointerEvent, r: WardRow, end: 'in' | 'out'): void {
    if (event.button !== 0) return;
    event.preventDefault(); // the bar is a link: no dragging of it, and no text selected
    event.stopPropagation();
    this.stayPointer = { s: r, end, x: event.clientX, started: false };
    this.stayHeld.set(r);
    this.listen(event, { move: e => this.stayMove(e), up: () => this.stayEnd(), cancel: () => this.stopStayDrag() });
  }

  private stayMove(event: PointerEvent): void {
    const p = this.stayPointer;
    if (!p) return;
    if (!p.started) {
      if (Math.abs(event.clientX - p.x) < 3) return; // a click on the handle, not a drag yet
      p.started = true;
    }
    event.preventDefault();
    this.atX = event.clientX;
    this.placeStay();
  }

  /**
   * Where the end would land, worked out from the last place the pointer was
   * seen rather than from an event — because it is asked again, with the hand
   * perfectly still, every time the week is stepped under it.
   */
  private placeStay(): void {
    const p = this.stayPointer;
    if (!p?.started || this.atX === null) return;
    this.stayEdge(this.atX);
    const col = this.columnAt(this.atX);
    if (col === null) return;
    const day = ymd(addDays(parseYmd(this.from()), col));
    const came = p.s.admitted_at.slice(0, 10);
    const expected = p.s.expected_discharge;
    // The day in is a day that has **happened** — the animal is in the
    // building — and it cannot pass the day it is expected out. The day
    // expected out is the opposite: as far ahead as the clinic likes, and only
    // ever on or after the day it came in.
    const limited = p.end === 'in'
      ? [day, this.today, expected ?? day].reduce((a, b) => (a < b ? a : b))
      : (day > came ? day : came);
    this.stayDrag.set({ id: p.s.id, end: p.end, day: limited });
  }

  /**
   * An end held at the grid's far right steps the ward on by a week — at its
   * far left, back one — exactly as a card held at the diary's edge does
   * [180], with the same waits, the same pulling back of the grid and the same
   * slide of the week into its place. It is what makes «out on Friday week» a
   * drag rather than a form: a stay is longer than the seven days of it on
   * screen.
   *
   * The day under the hand is **not** carried across: it is worked out again
   * from the column the pointer is over in the week now drawn (`placeStay`),
   * which, the pointer being held at the edge, is that week's first or last
   * day. So a held end walks a week at a time and lets go on the day it is
   * over, and a drag that crosses three weeks still writes one date.
   */
  private stayEdge(x: number): void {
    const box = document.querySelector('.cal-scroll')?.getBoundingClientRect();
    const days = document.querySelectorAll<HTMLElement>('.ward .cal-dayname');
    const [first, last] = [days[0]?.getBoundingClientRect(), days[days.length - 1]?.getBoundingClientRect()];
    if (!box || !first || !last) return; // between weeks, with no grid drawn: whatever is counting down keeps counting
    const dir: 1 | -1 | 0 = x >= Math.min(last.right, box.right - EDGE_PX) ? 1 : x <= first.left ? -1 : 0;
    if (!dir) {
      this.leaveEdge();
      return;
    }
    // Pulled back around the point the end is held at, taken while the grid is
    // still at its own size and kept until it is let out again (`stopStayDrag`),
    // or the zoom would walk as the pointer does [183].
    if (!this.zoomed()) {
      this.zoomFrom.set(`${x - box.left}px ${Math.round(box.height / 2)}px`);
      this.zoomed.set(true);
    }
    if (this.edge?.dir === dir) return; // already counting down that way
    if (this.edge) clearTimeout(this.edge.timer); // swung to the other edge: a new countdown, still pulled back
    const step = (): void => {
      // Not while the next week is still being fetched, as the diary's stepping
      // waits: a second step over the same wait would cross a week unseen.
      if (this.wardReady()) {
        this.go({ week: ymd(addDays(parseYmd(this.from()), this.days() * dir)) });
        this.slide(dir, '.ward');
        this.placeStay();
      }
      this.edge = { dir, timer: setTimeout(step, EDGE_STEP_MS) };
    };
    this.edge = { dir, timer: setTimeout(step, EDGE_WAIT_MS) };
  }

  /**
   * Which day column a point is over. The **headings** are measured and not
   * the cells: a bar covers the cells it spans, so a cell under the hand is
   * exactly the one that cannot be asked. Past either side, the first or the
   * last day drawn, so a hand held off the grid is on that week's edge day —
   * which is also the day the stepping leaves it on.
   */
  private columnAt(x: number): number | null {
    const heads = [...document.querySelectorAll<HTMLElement>('.ward .cal-dayname')].map(h => h.getBoundingClientRect());
    if (!heads.length) return null;
    if (x <= heads[0].left) return 0;
    const i = heads.findIndex(h => x >= h.left && x <= h.right);

    return i >= 0 ? i : heads.length - 1;
  }

  private stayEnd(): void {
    const p = this.stayPointer;
    const g = this.stayDrag();
    this.stopStayDrag();
    this.catchUpWard();
    if (!p?.started) return;
    this.dragged = true; // the click that ends the drag must not open the stay
    setTimeout(() => (this.dragged = false));
    // Nothing was ever aimed at, or what is drawn is not what was taken hold of.
    if (!g || g.id !== p.s.id) return;
    const stay = p.s;
    if (g.end === 'in') {
      if (g.day === stay.admitted_at.slice(0, 10)) return; // back where it started
      void this.saveStay(stay, { admitted_at: `${g.day} ${stay.admitted_at.slice(11, 16)}` });
    } else if (g.day !== stay.expected_discharge) {
      void this.saveStay(stay, { expected_discharge: g.day });
    }
  }

  private stopStayDrag(): void {
    this.stayPointer = null;
    this.atX = null;
    this.stayDrag.set(null);
    this.stayHeld.set(null);
    this.leaveEdge();
    this.zoomed.set(false); // the origin stays with it, or the grid would jump before it opened
    this.unlisten?.();
  }

  /**
   * An end let go of in a week that is still arriving: it was being fetched
   * behind its own grid and the drag is over, so the week is simply asked for
   * again — the request already in flight is the one that answers it — and the
   * rest of the wait is a loading screen like any other navigation's.
   */
  private catchUpWard(): void {
    if (!this.wardReady()) void this.loadWard(this.monday());
  }

  /**
   * Open the stay, unless the click ends a drag. The bar is an `href` with
   * this on it rather than a `routerLink` for exactly that reason — the
   * diary's cards are the same — and a ctrl, middle or shift click is left to
   * the browser, which opens it in a tab of its own.
   */
  protected openStay(event: MouseEvent, r: WardRow): void {
    if (this.dragged) {
      event.preventDefault();
      return;
    }
    if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    this.router.navigateByUrl('/' + r.href);
  }

  /**
   * Save the new day. The bar is already there — the week on screen is changed
   * by hand before the request, as the diary's card is — and goes back where
   * it was if the server refuses, with what it said in red: the day out before
   * the day in, or either against the day the owner was told to expect, are
   * the stay's own rules and are answered by the same words the card would
   * answer with.
   *
   * Every **other** ward week kept for this session may draw the same stay —
   * it is one bar in each of the weeks it runs through — so they are dropped
   * and read again when they are next opened, and the one on screen is kept as
   * it now stands.
   */
  private async saveStay(stay: Stay, change: { admitted_at?: string; expected_discharge?: string }): Promise<void> {
    const before = this.wardLoaded();
    if (!before) return;
    const patch = (s: Stay): Stay => (s.id === stay.id ? { ...s, ...change } : s);
    this.wardLoaded.set({ monday: before.monday, week: { ...before.week, stays: before.week.stays.map(patch) } });
    try {
      const res = await this.api.patch<{ message: string; warnings?: string[] }>(
        `calendar/stays/${encodeURIComponent(stay.id)}`, change);
      // Moved, and still worth a word: the cage it is in may now hold two
      // animals on these days, which is said in amber and never a reason to
      // put the bar back (App\Services\HospitalizationService's warner).
      const warned = res.warnings ?? [];
      this.flash.next([res.message, ...warned].join(' '), warned.length ? 'warning' : 'success');
      for (const monday of [...this.wardCache.keys()]) {
        if (monday !== before.monday) this.wardCache.delete(monday);
      }
      const shown = this.wardLoaded();
      if (shown?.monday === before.monday) this.wardCache.set(shown.monday, Promise.resolve(shown.week));
      this.meta.invalidate('hospitalizations');
    } catch (e) {
      if (this.wardLoaded()?.monday === before.monday) this.wardLoaded.set(before);
      this.flash.next(apiErrors(e)[0], 'danger');
    }
  }

  /**
   * Delete an appointment from its card, after confirming; the week updates in
   * place. The card already knows whether the owner has been told about it and
   * which channel can still reach them, so the question offers to tell them it
   * is off without asking the server first (which checks it again anyway).
   */
  protected async remove(a: Placed): Promise<void> {
    const told = !!a.sms_sent_at || !!a.email_sent_at;
    const owner = this.off.choices({ sms: told && a.can_sms, email: told && a.can_email });
    // And the vet who has it in their calendar [421]: the cancellation goes with the delete.
    const choices = [...owner, ...(a.vet_invited_at ? await this.vetRetell.cancelChoices(a.id) : [])];
    const answer = await this.dialog.ask({
      // By the pet and the hour — and, where the pet is not known at all (its
      // record deleted and the appointment saved before there was a name to keep),
      // by the hour alone: the appointment's code says nothing to the clinic.
      title: a.patient
        ? this.i18n.t('Delete appointment: %s, %s?', a.patient, `${a.start_time.slice(0, 10)} ${a.time}`)
        : this.i18n.t('Delete appointment: %s?', `${a.start_time.slice(0, 10)} ${a.time}`),
      message: a.reason ?? undefined,
      choices,
      choicesTitle: owner.length ? this.off.title() : undefined,
      confirm: this.i18n.t('Delete'),
      danger: true,
    });
    if (!answer.ok) return;
    try {
      const channels = answer.picked.filter(c => !VET_CHOICES.includes(c));
      const r = await this.api.delete<{ message: string }>(`records/appointments/${encodeURIComponent(a.id)}`, {
        ...(channels.length ? { notify: channels.join(',') } : {}),
        ...(answer.picked.includes(VET_CANCEL) ? { vet: '1' } : {}),
      });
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
    if (this.dragged) return; // a drop, not a click on an empty slot: the card it began on may be gone with its week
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
    // An owner's ask the clinic came here to answer: it is stamped with the
    // appointment just made, which is what takes it off the dashboard's queue
    // and tells the owner in the portal that it was booked. Said in the same
    // flash as the booking, so there is one message and not two.
    const answered = await this.stampRequest(booked.id);
    // Booked with a vet who has an email: whether to invite them [434].
    const invited = await this.vetRetell.offerNew(booked.id, booked.vet, booked.start);
    this.flash.next([booked.message, ...answered, ...booked.warnings, ...invited.said].join(' '),
      booked.warnings.length || invited.failed ? 'warning' : 'success');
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

  /**
   * Saying which appointment an owner's request became, where the clinic came
   * here from one. Returns what is worth adding to the flash — nothing at all
   * where no request sent us here, which is every ordinary booking.
   *
   * The appointment is already saved by this point, so a request that cannot
   * be stamped (somebody answered it a moment ago) is **said** and never
   * undoes the booking: the clinic has made the appointment it meant to make,
   * and the ask it was about is simply already closed. The `?request=` is
   * dropped either way, so a second booking on the same page stamps nothing
   * twice.
   */
  private async stampRequest(appointmentId: string): Promise<string[]> {
    const request = this.askedRequest();
    if (!request) {
      return [];
    }
    samePage(this.router, this.route, { request: null, patient_id: null, reason: null });
    try {
      const answer = await this.api.post<{ message: string }>(`appointment-requests/${request}/booked`,
        { appointment_id: appointmentId });
      // One fewer waiting: the badge in the bar is above this page and would
      // otherwise carry the old number until its own slow poll came round.
      void this.counts.refresh();

      return [answer.message];
    } catch (e) {
      return [apiErrors(e)[0] ?? ''];
    }
  }

  /* ------------------------------------- admitting an animal from the ward */

  /**
   * The day of the ward's last row that was clicked, while its dialog is open
   * (shared/quick-stay.ts): the ward's own quick booking, the day being the
   * day the animal came in.
   */
  protected admitting = signal<string | null>(null);

  protected admitOn(date: string): void {
    if (this.stayDrag()) return;
    this.admitting.set(date);
  }

  /** Saved: the ward week is read again so the new bar is drawn, and the menu's figure with it. */
  protected async admittedOne(a: Admitted): Promise<void> {
    this.admitting.set(null);
    this.flash.next([a.message, ...a.warnings].join(' '), a.warnings.length ? 'warning' : 'success');
    // Any cached week the stay reaches may now be one bar short.
    this.wardCache.clear();
    void this.counts.refresh();
    await this.loadWard(this.monday());
  }

  /** «More details…» from the ward's dialog: the stay's full card, with what was typed. */
  protected admitInFull(values: Record<string, string>): void {
    this.admitting.set(null);
    this.router.navigate(['/records/hospitalizations/new'],
      { queryParams: { ...values, return: this.calendarUrl(this.monday(), this.vet(), this.room()) } });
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

  private calendarUrl(week: string, vet: string, room: string, at = ''): string {
    return this.router.serializeUrl(this.router.createUrlTree(['/calendar'],
      // `view` as the address holds it, so coming back from a form comes back
      // to the day that was being read and not to its week — and `tab`, so a
      // stay opened from the ward comes back to the **ward** [250] and not to
      // the diary, which is not the page it was opened from. `at` is the row
      // it was opened from, where there is one: coming back to the week is
      // coming back to that card, not to the top of the grid.
      { queryParams: { week: week || null, vet: vet || null, room: room || null, view: this.urlView(),
        tab: this.tab() === 'ward' ? 'ward' : null, at: at || null } }));
  }

  /* ------------------------------------------------ the legend, and its switches */

  /**
   * The statuses switched **off**, by code [249]. One set for both tabs: the
   * two tables' codes are different words (`scheduled`, `in`) and each tab
   * draws only its own legend, so nothing of the diary can switch anything of
   * the ward off by accident.
   *
   * It is deliberately **not** in the address, where the week, the day, the
   * vet and the room all are. Those say which records the page is about and
   * are worth sending to somebody; this says what the reader is looking at
   * right now, and it is undone by the same click that did it.
   */
  private hidden = signal<ReadonlySet<string>>(new Set());
  protected hiddenStatuses = this.hidden.asReadonly();

  /**
   * The legend of the tab being read: every status the table has, in the
   * Registry's own order, with the colour its cards are drawn in, how many of
   * them this week holds and whether it is switched on.
   *
   * It is a legend **and** a filter, which is the whole of why it is worth
   * drawing: a key that only names colours is read once and then ignored, and
   * the question a week actually raises — «show me only what is still to
   * happen», «where did Thursday's no-shows go» — is one click away from the
   * same row of words. The count is what makes an empty colour honest: a
   * status with nothing in it this week says 0 rather than quietly looking
   * switched off.
   */
  protected legend = computed(() => {
    const ward = this.tab() === 'ward';
    const table = ward ? 'hospitalizations' : 'appointments';
    const f = this.meta.table(table)?.fields['status'];
    if (!f) return [];
    const counted = new Map<string, number>();
    for (const row of ward ? this.stays() : this.appointments()) {
      const code = ward ? this.wardLook(row as Stay) : row.status;
      counted.set(code, (counted.get(code) ?? 0) + 1);
    }
    const off = this.hidden();
    // The ward's overdue stays are a chip of their own, beside «In hospital».
    const codes = Object.keys(f.options ?? {}).flatMap(code => (ward && code === 'in' ? [code, 'overdue'] : [code]));

    return codes.map(code => ({
      code,
      label: code === 'overdue' && ward ? this.i18n.t('Overdue for discharge') : this.meta.enumLabel(f, code),
      count: counted.get(code) ?? 0,
      on: !off.has(code),
      // The class the cards themselves carry, so the swatch takes its colour
      // from the one stylesheet rule that draws them and the two can never
      // come apart (`.cal-event.status-…`, `.ward-bar.status-…`).
      kind: ward ? 'ward-bar' : 'cal-event',
    }));
  });

  /** One status switched off, or back on. */
  protected toggleStatus(code: string): void {
    const off = new Set(this.hidden());
    if (!off.delete(code)) off.add(code);
    this.hidden.set(off);
  }

  /** Everything back on: drawn only while something is off, so it is never a dead button. */
  protected showAll(): void {
    this.hidden.set(new Set());
  }

  protected anyHidden = computed(() => this.hidden().size > 0);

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

/**
 * Whole days from one Y-m-d to another, counted at midday so that a clock
 * going forward or back an hour inside the two cannot round it to the day
 * before (the bars are drawn in whole days).
 */
function daysApart(from: string, to: string): number {
  const noon = (d: string) => new Date(+d.slice(0, 4), +d.slice(5, 7) - 1, +d.slice(8, 10), 12).getTime();

  return Math.round((noon(to) - noon(from)) / 86_400_000);
}
