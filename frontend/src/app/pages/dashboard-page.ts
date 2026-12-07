import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { Auth } from '../core/auth';
import { Dialog } from '../core/dialog';
import { dashboardKey, takeEarly } from '../core/early';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { Meta, Option } from '../core/meta';
import { NavCounts } from '../core/nav-counts';
import { SLOW_POLL_MS, pollWhileVisible } from '../core/poll';
import { watchTold } from '../core/told-watch';
import { samePage } from '../core/same-page';
import { PART_WORDS, URGENCY_WORDS, urgencyCss, wordFor } from '../shared/request-words';
import { DatePicker } from '../shared/date-picker';
import { Icon } from '../shared/icons';
import { money } from '../shared/money';
import { nightsText } from '../shared/nights-text';
import { NotifyButton } from '../shared/notify-button';
import { QuickStart } from '../shared/quick-start';
import { TableEmblem } from '../shared/table-emblem';
import { fileSize } from '../shared/sizes';

interface Dashboard {
  date: string;
  /**
   * What the chosen day itself came to: the appointments it holds (cancelled
   * ones left out), the visits written on it, what was taken that day and
   * what the clinic is still owed — that last one of no date at all, a debt
   * being owed now or not. The clinic's own, never the vet the lists below
   * are filtered to (the backend's DashboardService::day).
   */
  day: { appointments: number; appointments_completed: number; appointments_no_show: number; visits: number;
    hospitalizations: number; collected_eur: number; owed_eur: number; owed_entries: number };
  /** The vet both lists are filtered to, as the server read it; null: all of them. */
  vet: string | null;
  counts: Partial<Record<string, number>>;
  /**
   * The scheduled appointments of `notify.date` to `notify.appointments_until`
   * — all of them [305], that being the window the two buttons send over.
   *
   * `sms_sent_at` / `email_sent_at`: when the owner was last told about it
   * ('Y-m-d H:i'), null until then.
   */
  upcoming: { id: string; start_time: string; patient_id: string | null; patient: string | null; reason: string | null; vet: string | null; room: string | null;
    sms_sent_at: string | null; email_sent_at: string | null; can_sms: boolean; can_email: boolean;
    /** Whether either reaches the owner whatever the time (an email, a Greek or Cypriot mobile). */
    reach_sms: boolean; reach_email: boolean;
    /** An address the owner has not confirmed: why the email button is greyed out. */
    email_unconfirmed: boolean;
    /** The owner has said no to these messages on their card. */
    opted_out: boolean }[];
  /**
   * What the two «tell everyone» buttons would send from this date, counted
   * by the very rules that would send it (the backend's NotifyService): for
   * each channel, `messages` go by it, and `fallback` is what the other
   * channel would add for the owners it can't reach.
   */
  notify: {
    /**
     * `appointments_until` is the last day of appointments it reaches, `until`
     * the last day of reminders: two windows of different lengths, and the
     * caption under the buttons names both.
     *
     * `appointment_days` is how long the first of them is, which the
     * appointments list heads itself with, being that window exactly [305].
     * The second has no length here: it is the week `notification_days` gives,
     * which the Notifications list is drawn over and the sending now reaches
     * whole [307] — one number, so the heading and the button cannot part.
     */
    date: string; appointments_until: string; until: string; appointment_days: number;
    sms: { messages: number; fallback: number };
    email: { messages: number; fallback: number };
  };
  /**
   * How far the notifications below read — a week [306] — and, since [307],
   * how far «tell the owners» writes about them: one number, which the
   * heading and the empty line under the list both read.
   */
  notification_days: number;
  /** Reminders' notifications due over `notification_days` from the date: the week the buttons above send over as well [307]. */
  notifications: {
    /** number of total: its place in the reminder's series (2/3). */
    id: number; due_date: string; days_left: number; number: number; total: number; reminder_id: string; title: string; notes: string | null;
    /** The vet the reminder is for; null when none was chosen. */
    vet: string | null;
    patient_id: string; patient: string; owner_id: string; owner: string; owner_phone: string | null;
    /** When the owner was last told about this occurrence, per channel; null: not yet. */
    sms_sent_at: string | null; email_sent_at: string | null;
    /** Whether either could reach the owner at all (the day gone, or no email / no mobile number). */
    can_sms: boolean; can_email: boolean;
    /** Whether either reaches the owner whatever the day (an email, a Greek or Cypriot mobile). */
    reach_sms: boolean; reach_email: boolean;
    /** An address the owner has not confirmed: why the email button is greyed out. */
    email_unconfirmed: boolean;
    /** The owner has said no to these messages on their card. */
    opted_out: boolean;
  }[];
  /**
   * Reminders that fell due in the `days` before the date and that nothing
   * came of — no visit, no appointment since (the backend's
   * NotificationService::missed). Filtered to the vet as the list above is;
   * `rows` capped, `count` the whole of it.
   */
  missed: {
    count: number; days: number;
    rows: { id: number; due_date: string; days_ago: number; reminder_id: string; title: string; vet: string | null;
      patient_id: string; patient: string; owner_id: string; owner: string; owner_phone: string | null }[];
  };
  /** The month the date is in, from its 1st to its last day: the books' tile (AccountingService::month). */
  month: { from: string; to: string; income_eur: number; expense_eur: number; result_eur: number };
  /**
   * What the owners' portal has asked for and nobody has answered: a day and
   * a part of the day, never an hour — the clinic books the time.
   *
   * Not narrowed by the vet dropdown and not dated by the day being read: a
   * request names no doctor, and one left waiting is waiting whichever day
   * the dashboard is looking at. `rows` is capped (the backend's
   * AppointmentRequestService::QUEUE); `count` is the whole of it.
   */
  requests: {
    count: number;
    rows: { clinic_id: number; id: string; patient_id: string | null; patient: string;
      preferred_date: string; second_date: string | null; part_of_day: string; urgency: string;
      reason: string | null; status: string; appointment_id: string | null;
      requested_at: string | null; answered_at: string | null;
      owner: string | null; owner_phone: string | null }[];
  };
  /**
   * The ward: how many animals are in and the longest stay first, with no
   * day and no vet in it (App\Services\HospitalizationService::board).
   */
  hospital: {
    count: number;
    /** Of those, still in after the day they were expected out. */
    overdue: number;
    rows: { id: string; patient_id: string | null; patient: string | null; owner: string | null;
      cage_id: string | null; cage: string | null; vet: string | null; reason: string | null;
      admitted_at: string; expected_discharge: string | null; last_checked_at: string | null }[];
  };
  /** How full the clinic's file space is; `warn` from 80% on, `full` when nothing more can be uploaded. */
  storage?: { used: number; limit: number; percent: number; warn: boolean; full: boolean };
  /** Materials at or below their minimum, and batches with stock left expiring within 60 days (days_left < 0: expired). */
  stock: {
    low: { product_id: string; name: string; category: string; unit: string | null; stock: number; min_stock: number }[];
    expiring: { batch_id: string; lot_number: string; expiry_date: string; quantity: number; product_id: string; name: string; unit: string | null; days_left: number }[];
  };
}

/** The two ways an owner is told, here as on the buttons themselves. */
type Channel = 'sms' | 'email';

/**
 * / and /?date=YYYY-MM-DD — record counts, the scheduled appointments of the
 * chosen date and the day after it (today's from the current hour on; today if
 * none or invalid, the backend deciding), and the reminders' notifications due
 * from that date to four days later, so an earlier date shows what was due
 * then.
 *
 * **Both lists are the windows «tell the owners» sends over**: the
 * appointments of the day and the next [305], whole, where the list used to be
 * the next ten whenever they fell; and the reminders of the week ahead — the
 * list's own window [306], which the sending was widened to reach [307]. So
 * nothing either button will write about is left off the page and nothing on
 * the page is outside it. Both lengths come down in the answer
 * (`notify.appointment_days`, `notification_days`), so each heading and each
 * empty line says the window the server actually read.
 *
 * Read in the order a clinic reads it: the **day's own four figures** — how
 * many are coming, how many have been seen, what came in and what is still
 * owed — which is what the morning is; then the **counter cards**, an index as
 * much as a count, and always second [219], because the shortest way into
 * every list is not a thing to go looking for and so may not move with the
 * morning (they were last of all until [197], and they opened the page before
 * the figures were written: a row of nine identical cards saying how many
 * species and breeds are on file is a row of numbers no decision follows from,
 * in the one place every reader starts); and then everything there is to **do**
 * about the day, the most time-sensitive first — the owners' asks still waiting
 * for an answer, the animals in the ward, the one row that tells every owner at
 * once, and the two lists the day turns on, **together**, since what is due
 * this week and who is coming in are the same question asked twice and the
 * materials used to stand between them; last the materials themselves, what to
 * order and what to throw away being a week's chore rather than the morning's.
 */
@Component({
  selector: 'app-dashboard-page',
  imports: [RouterLink, DatePicker, TableEmblem, NotifyButton, Icon, QuickStart],
  template: `
    <!-- What the whole dashboard is read for: the day it starts from and whose it is.
         Above everything it drives — the two «tell everyone» buttons included.

         The day being read is said in words over the heading [228], which is
         the one thing this page never had a place for: the picker beside it
         has always *carried* the date, but a control is a thing you set and
         not a thing you read, and a clinic looking at last Tuesday's figures
         had only a small box in the corner to tell it so. -->
    <section class="welcome">
      <div class="welcome-who">
        <p class="eyebrow">{{ longDate() }}</p>
        <h1>{{ greeting() }}</h1>
        @if (onToday()) {
          <p class="welcome-sub">{{ i18n.t('Here’s what’s happening at your practice today.') }}</p>
        }
      </div>
      <div class="welcome-controls">
        <!-- The two records a morning most often starts by writing — the owner
             at the desk and the animal they brought — a press away from the
             first page, where they used to be the rail and then the list's own
             button. Each says what it opens, as the list's button does
             (SKILLS §4, newLabel), and a save or Cancel comes back here.
             Not behind the answer: they need nothing of it. -->
        @for (n of newLinks(); track n.table) {
          <a class="btn btn-primary btn-sm" [routerLink]="['/records', n.table, 'new']" [queryParams]="returnParams()">+ {{ n.label }}</a>
        }
      @if (data(); as d) {
          <!-- The day both lists start from; today by default. -->
          <app-date-picker [small]="true" [required]="true" [value]="d.date" [ariaLabel]="i18n.t('From date')"
                           (valueChange)="setDate($event ?? '')" />
          <!-- The way back, beside the box it undoes rather than at the end of the
               row: it is about the date and nothing else, and after the vet dropdown
               it read as something that might change the doctor too. Drawn only on
               another day, so the pair is one control on the day it already shows. -->
          @if (d.date !== today) {
            <a class="btn btn-outline-secondary btn-sm" [routerLink]="['/']" [queryParams]="{ vet: d.vet }">{{ i18n.t('Today') }}</a>
          }
          <!-- One doctor's dashboard, or the whole clinic's: it filters the notifications
               and the appointments below, and the two buttons with them. -->
          <select class="form-select form-select-sm dash-vet" [attr.aria-label]="i18n.t('Vet')"
                  (change)="setVet($any($event.target).value)">
            <option value="">{{ i18n.t('All vets') }}</option>
            @for (v of vets(); track v.id) {
              <option [value]="v.id" [selected]="v.id === d.vet">{{ v.label }}</option>
            }
          </select>
      }
      </div>
    </section>
    <!-- A new clinic's first steps, until its account holder hides them: above the
         day, which has nothing in it yet, and outside the block keyed on the
         date, which another day or another vet has no bearing on. -->
    @if (auth.user()?.quick_start) {
      <app-quick-start />
    }
    <!-- Everything the day drives, drawn afresh — and faded in — when the day
         changes: keyed on the date, so another day is new DOM and its fade
         plays, while another vet, or a background re-read of the same day (a
         message sent, somebody else's sending, an address confirmed), keeps
         the DOM it has and only the rows and figures move. Not on the first
         answer: the page's own arrival has a fade of its own. The heading
         above stays put, the date picker being in it. -->
    @for (d of shown(); track d.date) {
      <div [class.dash-fade]="fade()">
      <!-- Said once the space is nearly gone, so nobody meets the limit only when an upload is refused. -->
      @if (d.storage?.warn) {
        <div class="alert" [class]="d.storage!.full ? 'alert-danger' : 'alert-warning'">
          {{ i18n.t('Your files take %s of %s.', size(d.storage!.used), size(d.storage!.limit)) }}
          {{ i18n.t('When the space is full no more files can be uploaded. Delete files you no longer need.') }}
          <a routerLink="/profile" fragment="space">{{ i18n.t('Ask for more space') }}</a>
        </div>
      }
      <!-- The day, first: four figures a clinic acts on, where the row counts of
           the reference tables used to stand. «46 breeds» is true every morning
           and changes nothing; how many animals are coming, how many have been
           seen, what has come in and what is still owed are the morning itself.
           Each opens where that figure is worked on, and the two that are money
           carry their colour — the one still owed in the app's own red, which is
           what a thing to do is drawn in everywhere else on this page. -->
      <!-- Each wears a mark in a tinted square [228]: four cards of a word and
           a number read as a block of numbers, and the mark is what gives the
           eye somewhere to land. The tints are hues and not states (--emb-* in
           styles.css), so nothing here is being warned about. -->
      <div class="stats">
        <!-- The day on the calendar, not the week: this figure is one day's. -->
        <a class="stat-card" [routerLink]="['/calendar']" [queryParams]="dayParams()">
          <span class="stat-emblem mint" aria-hidden="true"><app-icon name="calendar" [size]="20" /></span>
          <span class="stat-body">
            <span class="stat-label">{{ i18n.t('Appointments') }}</span>
            <strong>{{ d.day.appointments }}</strong>
            <!-- How far the day has got: seen, and never came. Only once
                 either has happened, so a morning's card is just its number. -->
            @if (d.day.appointments_completed || d.day.appointments_no_show) {
              <span class="stat-note">
                {{ i18n.t('%d completed', d.day.appointments_completed) }}@if (d.day.appointments_no_show) { · <span class="ward-late">{{ i18n.t('%d no-show', d.day.appointments_no_show) }}</span> }
              </span>
            }
          </span>
        </a>
        <!-- The visits of that one day, which is what «από … έως …» narrows a
             list of events to (Registry 'order' + periodColumn). -->
        <a class="stat-card" [routerLink]="['/records/clinical_history']" [queryParams]="periodParams()">
          <span class="stat-emblem blue" aria-hidden="true"><app-icon name="paw" [size]="20" /></span>
          <span class="stat-body">
            <span class="stat-label">{{ i18n.t('Visits') }}</span>
            <strong>{{ d.day.visits }}</strong>
          </span>
        </a>
        <!-- And how many animals **still in hospital** were in that day [242],
             beside the visits for the reason they stand together: both are
             what the clinic **did** that day, where the two beside them are
             money. A stay is a span and not an hour — an animal in since
             Monday is here on Thursday — and the span is the calendar bar's:
             to today, or on to its «Expected out»; a stay that has ended is
             not counted (HospitalizationService::onDay). It opens
             the calendar's **ward** tab on that same day, which draws exactly
             the bars this figure counted; the label is the table's own, so it
             needed no string of its own in three dictionaries. -->
        <a class="stat-card" [routerLink]="['/calendar']" [queryParams]="wardParams()">
          <span class="stat-emblem slate" aria-hidden="true"><app-icon name="bed" [size]="20" /></span>
          <span class="stat-body">
            <span class="stat-label">{{ meta.tableLabel('hospitalizations') }}</span>
            <strong>{{ d.day.hospitalizations }}</strong>
            <!-- Of the ward **now**, so only on today: how many are past the
                 day they were expected out (the list's overdue section). -->
            @if (d.date === today && d.hospital.overdue) {
              <small class="ward-late d-block">{{ i18n.t('%d overdue', d.hospital.overdue) }}</small>
            }
          </span>
        </a>
        <!-- What came in that day, by the books' own reckoning: the report
             opens on the same single day, where it is broken down by how it
             was paid. -->
        <a class="stat-card" [routerLink]="['/accounting/report']" [queryParams]="periodParams()">
          <span class="stat-emblem lilac" aria-hidden="true"><app-icon name="card" [size]="20" /></span>
          <span class="stat-body">
            <span class="stat-label">{{ i18n.t('Collected') }}</span>
            <strong [class.money-in]="d.day.collected_eur > 0">{{ euro(d.day.collected_eur) }}</strong>
          </span>
        </a>
        <!-- The one figure here that is not about the day at all, and the one
             that is a thing to do: red while anything is owed, and the debtors
             report is where it is chased. The entries it is owed on are the
             note under it — which is what the design's fourth card keeps that
             line for, and the one of the four the app has a true figure for.
             The other three are left without one rather than given a number
             nobody worked out. -->
        <a class="stat-card" routerLink="/accounting/debtors">
          <span class="stat-emblem amber" aria-hidden="true"><app-icon name="clock" [size]="20" /></span>
          <span class="stat-body">
            <span class="stat-label">{{ i18n.t('Owed') }}</span>
            <strong [class.money-due]="d.day.owed_eur > 0">{{ euro(d.day.owed_eur) }}</strong>
            @if (d.day.owed_entries) {
              <span class="stat-note">{{ i18n.t('%d open entries', d.day.owed_entries) }}</span>
            }
          </span>
        </a>
      </div>
      <!-- Then the records themselves [197]: the same counter cards as ever, an
           index as much as a count, and second — under the day's four figures
           and over everything there is to do about the day. They were last of
           all, below the materials, on the reasoning that a clinic opens the
           dashboard to read its morning and not to be told how many breeds are
           on file; what that cost is that the shortest way into every list was
           also the furthest down the page, a scroll past two lists of a length
           nobody can predict. Second is both: the morning is still what the
           page opens on, and the cards are a row away from it.

           **Always** second [219], and that is the point of saying it here:
           the blocks under them come and go with the morning — asks waiting,
           animals in the ward — and each one that appeared pushed the cards
           further down a page whose shape then changed from day to day. The
           way into every list is not something to go looking for, so it is
           in the same place every morning: the day, then these, then
           whatever there is to do about the day.

           They are **not** headed by a word any more: «Εγγραφές» over a row of
           cards that each name what they count said nothing the cards do not,
           and a heading on this one block alone made the day's four figures
           above look like part of it. The gap is the row's own now (mt-4) —
           and backticks are not written in here: this template is a template
           literal, so one of them ends it. -->
      <div class="row g-3 mt-4 mb-4">
        @for (t of tables; track t) {
          <div class="col-6 col-md-4 col-lg-3 col-xl">
            <!-- Each card opens its own list; the controlled drugs open their
                 register (cardLink). -->
            <a class="card card-body stat h-100" [routerLink]="cardLink(t)">
              <app-table-emblem [table]="t" />
              <strong>{{ d.counts[t] ?? 0 }}</strong>
              <span>{{ cardLabel(t) }}</span>
            </a>
          </div>
        }
        <!-- The way into the books, as the fourth card: its figure is not a
             count of entries (which is not money) but the month the day is in
             — what came in less what went out — and it opens the report on
             that same month, where the figure is broken down. -->
        <div class="col-6 col-md-4 col-lg-3 col-xl">
          <a class="card card-body stat h-100" routerLink="/accounting/report" [queryParams]="{ from: d.month.from, to: d.month.to }">
            <app-table-emblem table="ledger_entries" />
            <strong [class.money-in]="d.month.result_eur > 0" [class.money-out]="d.month.result_eur < 0">{{ euro(d.month.result_eur) }}</strong>
            <span>{{ i18n.t('Income and expenses report') }}</span>
            <small class="muted">{{ monthName() }}</small>
          </a>
        </div>
      </div>
      <!-- What the owners' portal has asked for: the first of the things to
           **do**, under the day's four figures and the cards into the records
           [219] and above everything else, because a client waiting for an
           answer is the most time-sensitive thing on the page. It is drawn
           only while there is something in it, and on a quiet morning the
           page simply goes on to the next block.

           There is no hour in any of it, because the owner chose none: VetPal has
           one set of clinic hours for every practice and no schedules to work a
           free slot out of, so an owner says which day and which part of it would
           suit and the clinic books the time. «Κλείσε ραντεβού» opens the calendar
           on that day, where the booking is made as any other is. -->
      @if (d.requests.count) {
        <section class="dash-block">
        <div class="toolbar">
          <h2 class="h5">{{ i18n.t('Appointment Requests') }} <small class="muted">({{ d.requests.count }})</small></h2>
          <a routerLink="/records/appointment_requests">{{ i18n.t('Appointment Requests') }} →</a>
        </div>
        <div class="data-table table-responsive">
          <table class="table table-sm table-hover align-middle">
            <thead>
              <tr>
                <!-- The day reads down the left edge, as every other date on this
                     page does, its urgency badge after it. -->
                <th class="text-start">{{ i18n.t('Preferred day') }}</th>
                <th class="text-end">{{ i18n.t('Patient') }}</th>
                <th class="d-none d-sm-table-cell">{{ i18n.t('Part of the day') }}</th>
                <th class="d-none d-md-table-cell">{{ i18n.t('Owner') }}</th>
                <th class="d-none d-lg-table-cell">{{ i18n.t('Reason') }}</th>
                <th class="text-nowrap"></th>
              </tr>
            </thead>
            <tbody>
              @for (r of d.requests.rows; track r.id) {
                <tr>
                  <td class="text-start">
                    {{ r.preferred_date }}
                    <!-- The badges' own scale (SKILLS §4): red for what will not wait. -->
                    <span class="badge" [class]="urgencyCss(r.urgency)">{{ i18n.t(wordFor(URGENCY_WORDS, r.urgency)) }}</span>
                    @if (r.second_date) {
                      <small class="muted d-block">{{ i18n.t('Second choice') }}: {{ r.second_date }}</small>
                    }
                  </td>
                  <td class="text-end">
                    <!-- A name with no record behind it is muted and never a link:
                         the pet was deleted and the request kept its name. -->
                    @if (r.patient_id) {
                      <a [routerLink]="['/records/patients', r.patient_id]" [queryParams]="returnParams()">{{ r.patient }}</a>
                    } @else {
                      <span class="gone" [title]="i18n.t('No longer in the records.')">{{ r.patient }}</span>
                    }
                  </td>
                  <td class="d-none d-sm-table-cell">{{ i18n.t(wordFor(PART_WORDS, r.part_of_day)) }}</td>
                  <td class="d-none d-md-table-cell">{{ r.owner }}@if (r.owner_phone) { <small class="muted d-block">{{ r.owner_phone }}</small> }</td>
                  <td class="d-none d-lg-table-cell">{{ r.reason }}</td>
                  <td class="text-nowrap row-actions">
                    <button type="button" class="btn btn-sm btn-primary" [disabled]="!r.patient_id" (click)="book(r)">
                      {{ i18n.t('Book an appointment') }}
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-secondary ms-1"
                            [disabled]="answering() === r.id" (click)="decline(r)">
                      {{ i18n.t('Decline') }}
                    </button>
                  </td>
                </tr>
              }
            </tbody>
          </table>
        </div>
        </section>
      }
      <!-- Who is in the clinic right now. After the owners' asks, and under
           the records like every other thing to do [219]: a ward is read at
           08:30 and acted on all day, which is what the first screen is for
           [193].

           It is **not** narrowed by the day picker or by the vet dropdown above
           — a stay is open or it is not, whatever day is being read, and an
           animal in a cage is the practice's charge whoever admitted it. A row
           is read and opened and never answered from here, so the block carries
           no buttons: the animal, where it is, since when, when it is expected
           out and when it was last looked at. -->
      @if (d.hospital.count) {
        <section class="dash-block">
        <div class="toolbar">
          <h2 class="h5">{{ i18n.t('In the ward') }} <small class="muted">({{ d.hospital.count }})</small>
            @if (d.hospital.overdue) { <small class="ward-late">· {{ i18n.t('%d overdue', d.hospital.overdue) }}</small> }</h2>
          <a routerLink="/records/hospitalizations">{{ meta.tableLabel('hospitalizations') }} →</a>
        </div>
        <div class="data-table table-responsive ward-table">
          <table class="table table-sm table-hover align-middle">
            <thead>
              <tr>
                <!-- The hour it came in reads down the left edge, as every other
                     date on this page does, with how long it has been in after it. -->
                <th class="text-start">{{ i18n.t('In since') }}</th>
                <th class="text-end">{{ i18n.t('Patient') }}</th>
                <th class="d-none d-sm-table-cell">{{ meta.fieldLabel('hospitalizations', 'cage_id') }}</th>
                <th class="d-none d-lg-table-cell">{{ i18n.t('Owner') }}</th>
                <th class="d-none d-lg-table-cell">{{ i18n.t('Reason') }}</th>
                <th class="d-none d-md-table-cell">{{ meta.fieldLabel('hospitalizations', 'expected_discharge') }}</th>
                <th class="d-none d-md-table-cell">{{ i18n.t('Last check') }}</th>
              </tr>
            </thead>
            <tbody>
              @for (s of d.hospital.rows; track s.id) {
                <tr>
                  <td class="text-start nowrap">
                    <a [routerLink]="['/records/hospitalizations', s.id]" [queryParams]="returnParams()">{{ s.admitted_at }}</a>
                    <small class="muted d-block">{{ nights(s.admitted_at) }}</small>
                  </td>
                  <!-- A name with no record behind it is muted and never a link:
                       the pet was deleted and the stay kept its name. -->
                  <td class="text-end">
                    @if (s.patient_id) {
                      <a [routerLink]="['/records/patients', s.patient_id]" [queryParams]="returnParams()">{{ s.patient }}</a>
                    } @else if (s.patient) {
                      <span class="gone" [title]="i18n.t('No longer in the records.')">{{ s.patient }}</span>
                    }
                  </td>
                  <td class="d-none d-sm-table-cell">{{ s.cage }}</td>
                  <td class="d-none d-lg-table-cell">{{ s.owner }}</td>
                  <td class="d-none d-lg-table-cell">{{ s.reason }}</td>
                  <td class="d-none d-md-table-cell nowrap" [class.ward-late]="!!s.expected_discharge && s.expected_discharge < today">{{ s.expected_discharge }}</td>
                  <td class="d-none d-md-table-cell nowrap">{{ s.last_checked_at }}</td>
                </tr>
              }
            </tbody>
          </table>
        </div>
        </section>
      }
      <!-- The reminders of the month behind that nothing came of: no visit
           and no appointment since. The Notifications list only looks ahead,
           so a vaccine nobody booked used to leave the page the day after it
           was due. Drawn only while there is something in it, like the two
           blocks above, and answered the way a clinic answers it — by booking
           or by writing the visit, which takes the row away by itself. -->
      @if (d.missed.count) {
        <section class="dash-block">
        <div class="toolbar">
          <h2 class="h5">{{ i18n.t('Missed reminders') }} <small class="muted">({{ d.missed.count }} · {{ i18n.t('%d days', d.missed.days) }})</small></h2>
          <a routerLink="/records/reminders">{{ meta.tableLabel('reminders') }} →</a>
        </div>
        <p class="small muted mb-2">{{ i18n.t('Due with no visit or appointment since.') }}</p>
        <div class="data-table table-responsive">
          <table class="table table-sm table-hover align-middle">
            <thead>
              <tr>
                <th class="text-start">{{ i18n.t('Date') }}</th>
                <th class="text-end">{{ i18n.t('Reminder') }}</th>
                <th class="d-none d-sm-table-cell">{{ i18n.t('Patient') }}</th>
                <th class="d-none d-md-table-cell">{{ i18n.t('Owner') }}</th>
                <th class="d-none d-lg-table-cell">{{ i18n.t('Vet') }}</th>
              </tr>
            </thead>
            <tbody>
              @for (m of d.missed.rows; track m.id) {
                <tr>
                  <td class="text-start nowrap">
                    {{ m.due_date }}
                    <span class="badge text-bg-danger">{{ i18n.t('%d days ago', m.days_ago) }}</span>
                  </td>
                  <td class="text-end">
                    <a [routerLink]="['/records/reminders', m.reminder_id]" [queryParams]="returnParams()">{{ m.title }}</a>
                    <span class="d-sm-none"> · <a [routerLink]="['/records/patients', m.patient_id]" [queryParams]="returnParams()">{{ m.patient }}</a></span>
                  </td>
                  <td class="d-none d-sm-table-cell"><a [routerLink]="['/records/patients', m.patient_id]" [queryParams]="returnParams()">{{ m.patient }}</a></td>
                  <!-- The owner and their phone: a missed vaccine is a phone call. -->
                  <td class="d-none d-md-table-cell">
                    <a [routerLink]="['/records/owners', m.owner_id]" [queryParams]="returnParams()">{{ m.owner }}</a>@if (m.owner_phone) { · {{ m.owner_phone }} }
                  </td>
                  <td class="d-none d-lg-table-cell">{{ m.vet }}</td>
                </tr>
              }
            </tbody>
          </table>
        </div>
        </section>
      }
      <!-- Telling everyone at once, about both lists below: the appointments of
           the day and the next, and the reminders of the week ahead. Which is
           all either list holds [305][307] — the windows are read once, on the
           server, and the lists and the buttons are drawn from the one answer,
           so «send 25 messages» is 25 rows a clinic can scroll through and
           check. The buttons say how many messages
           that is before they are pressed, and the box adds the owners that
           channel can't reach through the other one, number and all. -->
      <section class="dash-block">
        <div class="dash-body">
        @if (pending()) {
          <!-- One row and not five. It is the action over the two lists under it,
               so it still stands first — but a card of its own height here pushed
               the first row of anything the reader came for off the screen. The
               buttons sit at the row's right-hand end (.toolbar's own heading
               takes the space between), and what they will do reads under them. -->
          <div class="toolbar mb-2">
            <h2 class="h5">{{ i18n.t('Tell the owners') }}</h2>
            <div class="d-flex flex-wrap gap-2">
              <button type="button" class="btn btn-outline-primary" [disabled]="!!busy() || !sms().total" (click)="sendAll('sms')">
                <app-icon name="sms" /> {{ sms().label }}
              </button>
              <button type="button" class="btn btn-outline-primary" [disabled]="!!busy() || !email().total" (click)="sendAll('email')">
                <app-icon name="email" /> {{ email().label }}
              </button>
            </div>
          </div>
          <!-- The same two sentences as ever — the caption is the one the question
               asks as well, so it says exactly what the buttons send — side by
               side instead of stacked. -->
          <div class="d-flex flex-wrap gap-3 small muted">
            <span>{{ caption() }}</span>
            <div class="form-check mb-0">
              <input class="form-check-input" type="checkbox" id="notify-fallback"
                     [checked]="fallback()" (change)="fallback.set($any($event.target).checked)">
              <label class="form-check-label" for="notify-fallback">
                {{ i18n.t('Write the other way to an owner this one can’t reach (no mobile number, or no email).') }}
              </label>
            </div>
          </div>
        } @else {
          <!-- Nobody left to write to: one line, rather than a card of dead
               buttons, a box that would change nothing and a sentence about
               messages there are none of. -->
          <div class="d-flex flex-wrap gap-2 align-items-baseline">
            <h2 class="h5 mb-0">{{ i18n.t('Tell the owners') }}</h2>
            <span class="muted">{{ i18n.t('Every owner due has been told.') }}</span>
          </div>
        }
        </div>
      </section>
      <section class="dash-block">
      <div class="toolbar">
        <!-- How many, and over how long: a heading that says whether to scroll.
             The count is the whole set, these notifications being uncapped —
             and the days are this list's own week [306], which the server sends
             down beside the rows, so the heading cannot say one window while
             the rows are another — and which the buttons above now send over
             whole [307], so it is the sending's week too. -->
        <h2 class="h5">{{ i18n.t('Notifications') }} <small class="muted">({{ d.notifications.length }} · {{ i18n.t('%d days', d.notification_days) }})</small></h2>
      </div>
      <div class="data-table table-responsive">
        <table class="table table-sm table-hover align-middle">
          <thead>
            <tr>
              <!-- The date reads down the **left** edge, as the batches table below
                   already does it and for the same reason: a date with a badge after
                   it sits in a different place in every row when it is centred, and a
                   column of dates is read down, not across. The reminder is set
                   against it from the **right**, which lines its series badges up too. -->
              <th class="text-start">{{ i18n.t('Date') }}</th>
              <th class="text-end">{{ i18n.t('Reminder') }}</th>
              <!-- On a phone the animal is read under its reminder instead of in a
                   column of its own: five columns do not fit 394px and the two
                   «tell the owner» buttons are worth more than a column heading. -->
              <th class="d-none d-sm-table-cell">{{ i18n.t('Patient') }}</th>
              <th class="d-none d-md-table-cell">{{ i18n.t('Owner') }}</th>
              <th class="d-none d-lg-table-cell">{{ i18n.t('Vet') }}</th>
              <th class="text-nowrap">SMS</th>
              <th class="text-nowrap">Email</th>
            </tr>
          </thead>
          <tbody>
            @for (n of d.notifications; track n.id) {
              <tr>
                <td class="text-start">
                  {{ n.due_date }}
                  <span class="badge" [class]="n.days_left === 0 ? 'text-bg-danger' : n.days_left <= 2 ? 'text-bg-warning' : 'text-bg-secondary'">
                    {{ n.days_left === 0 ? i18n.t('today') : n.days_left === 1 ? i18n.t('tomorrow') : i18n.t('in %d days', n.days_left) }}
                  </span>
                </td>
                <td class="text-end">
                  <a [routerLink]="['/records/reminders', n.reminder_id]" [queryParams]="returnParams()">{{ n.title }}</a>
                  <span class="badge text-bg-light border ms-1" [title]="i18n.t('%d of %d', n.number, n.total)">{{ n.number }}/{{ n.total }}</span>
                  <!-- The animal, where its own column is not drawn: after the
                       series badge and behind a separator, the way the owner's
                       phone follows their name in the column beside this one. -->
                  <span class="d-sm-none"> · <a [routerLink]="['/records/patients', n.patient_id]">{{ n.patient }}</a></span>
                  @if (n.notes) { <div class="form-text">{{ n.notes }}</div> }
                </td>
                <td class="d-none d-sm-table-cell"><a [routerLink]="['/records/patients', n.patient_id]">{{ n.patient }}</a></td>
                <!-- The owner by name, opening their card; their phone follows it. -->
                <td class="d-none d-md-table-cell">
                  <a [routerLink]="['/records/owners', n.owner_id]" [queryParams]="returnParams()">{{ n.owner }}</a>@if (n.owner_phone) { · {{ n.owner_phone }} }
                </td>
                <!-- The vet the reminder is for, as the appointments list below shows one. -->
                <td class="d-none d-lg-table-cell">{{ n.vet }}</td>
                <!-- Telling the owner about this occurrence: a tick and «Resend» once they have been told. -->
                <td class="text-nowrap">
                  <app-notify-button channel="sms" about="notification" [id]="n.id" (sent)="recount()"
                                     [sentAt]="n.sms_sent_at" [can]="n.can_sms" [reach]="n.reach_sms" [optedOut]="n.opted_out" [label]="n.patient + ' · ' + n.title" />
                </td>
                <td class="text-nowrap">
                  <app-notify-button channel="email" about="notification" [id]="n.id" (sent)="recount()"
                                     [sentAt]="n.email_sent_at" [can]="n.can_email" [reach]="n.reach_email" [unconfirmed]="n.email_unconfirmed" [optedOut]="n.opted_out" [label]="n.patient + ' · ' + n.title" />
                </td>
              </tr>
            } @empty {
              <!-- The window in the sentence, not a seven written into it: the
                   wording has to match the behaviour (SKILLS §4), and the
                   number is now one the server hands down. -->
              <tr><td colspan="7" class="muted">{{ i18n.t('Nothing due in the next %d days.', d.notification_days) }}</td></tr>
            }
          </tbody>
        </table>
      </div>
      </section>

      <section class="dash-block">
      <div class="toolbar">
        <!-- And this one says how many as well, now that it can [305]: the list
             was the next ten whenever they fell, so «(10)» over twenty-five
             would have been a wrong number; it is the sending's two days
             whole, so the count is the set and the days say which days. -->
        <h2 class="h5">{{ i18n.t('Upcoming appointments') }} <small class="muted">({{ d.upcoming.length }} · {{ i18n.t('%d days', d.notify.appointment_days) }})</small></h2>
        <!-- The list first, as the other sections link to theirs; the calendar beside it, on the week shown. -->
        <a routerLink="/records/appointments" [queryParams]="{ sort: 'start_time', dir: 'desc' }">{{ i18n.t('Appointments') }} →</a>
        <a [routerLink]="['/calendar']" [queryParams]="calendarParams()">{{ i18n.t('Open calendar') }} →</a>
      </div>
      <div class="data-table table-responsive">
        <table class="table table-sm table-hover align-middle">
          <thead>
            <tr>
              <!-- Left, like every other date on this page. -->
              <th class="text-start">{{ i18n.t('When') }}</th>
              <th>{{ i18n.t('Patient') }}</th>
              <th class="d-none d-md-table-cell">{{ i18n.t('Reason') }}</th>
              <th class="d-none d-sm-table-cell">{{ i18n.t('Vet') }}</th>
              <!-- Where the clinic has more than one room: which one it is in. -->
              @if (manyRooms()) {
                <th class="d-none d-lg-table-cell">{{ i18n.t('Room') }}</th>
              }
              <th class="text-nowrap">SMS</th>
              <th class="text-nowrap">Email</th>
            </tr>
          </thead>
          <tbody>
            @for (a of d.upcoming; track a.id) {
              <tr>
                <td class="text-start"><a [routerLink]="['/records/appointments', a.id]" [queryParams]="returnParams()">{{ a.start_time }}</a></td>
                <!-- The patient by name, opening their card — or, where the pet has
                     been deleted, the name the appointment kept of it, with no card
                     to open (the Registry's 'keeps_name'). -->
                <td>
                  @if (a.patient_id) {
                    <a [routerLink]="['/records/patients', a.patient_id]" [queryParams]="returnParams()">{{ a.patient }}</a>
                  } @else if (a.patient) {
                    <span class="gone" [title]="i18n.t('No longer in the records.')">{{ a.patient }}</span>
                  }
                </td>
                <td class="d-none d-md-table-cell">{{ a.reason }}</td>
                <td class="d-none d-sm-table-cell">{{ a.vet }}</td>
                @if (manyRooms()) {
                  <td class="d-none d-lg-table-cell">{{ a.room }}</td>
                }
                <!-- Telling the owner about this appointment: a tick and «Resend» once they have been told. -->
                <td class="text-nowrap">
                  <app-notify-button channel="sms" about="appointment" [id]="a.id" (sent)="recount()"
                                     [sentAt]="a.sms_sent_at" [can]="a.can_sms" [reach]="a.reach_sms" [optedOut]="a.opted_out" [label]="(a.patient ?? '') + ' · ' + a.start_time" />
                </td>
                <td class="text-nowrap">
                  <app-notify-button channel="email" about="appointment" [id]="a.id" (sent)="recount()"
                                     [sentAt]="a.email_sent_at" [can]="a.can_email" [reach]="a.reach_email" [unconfirmed]="a.email_unconfirmed" [optedOut]="a.opted_out" [label]="(a.patient ?? '') + ' · ' + a.start_time" />
                </td>
              </tr>
            } @empty {
              <!-- «Nothing scheduled» was true of a list with no end to it;
                   this one has two days, and says so. -->
              <tr><td colspan="6" class="muted">{{ i18n.t('Nothing scheduled in the next %d days.', d.notify.appointment_days) }}</td></tr>
            }
          </tbody>
        </table>
      </div>
      </section>

      <!-- Materials: what to order, and lots to use first or throw away. -->
      <div class="dash-pair">
        <section class="dash-block">
          <div class="toolbar">
            <h2 class="h5">{{ i18n.t('Low stock') }} <small class="muted">({{ d.stock.low.length }})</small></h2>
            <a routerLink="/records/products">{{ i18n.t('Materials') }} →</a>
          </div>
          <div class="data-table table-responsive">
            <table class="table table-sm table-hover align-middle">
              <thead>
                <tr>
                  <th>{{ i18n.t('Material') }}</th>
                  <!-- Left, unlike the rest of a .data-table: the cell is a badge with
                       the unit beside it, and centred it sits differently in every row. -->
                  <th class="text-start">{{ i18n.t('In stock') }}</th>
                  <!-- Given up on a phone: the badge already says the stock is low,
                       and the material's name is what has to stay readable. The two
                       lists above drop their columns by width the same way. -->
                  <th class="text-end d-none d-sm-table-cell">{{ i18n.t('Minimum') }}</th>
                </tr>
              </thead>
              <tbody>
                @for (p of d.stock.low; track p.product_id) {
                  <tr>
                    <td><a [routerLink]="['/records/products', p.product_id]" [queryParams]="returnParams()">{{ p.name }}</a></td>
                    <td class="text-start text-nowrap">
                      <span class="badge" [class]="p.stock === 0 ? 'text-bg-danger' : 'text-bg-warning'">{{ p.stock }}</span>
                      @if (p.unit) { <span class="muted small"> {{ p.unit }}</span> }
                    </td>
                    <td class="text-end d-none d-sm-table-cell">{{ p.min_stock }}</td>
                  </tr>
                } @empty {
                  <tr><td colspan="3" class="muted">{{ i18n.t('Every material is above its minimum.') }}</td></tr>
                }
              </tbody>
            </table>
          </div>
        </section>
        <section class="dash-block">
          <div class="toolbar">
            <h2 class="h5">{{ i18n.t('Expiring batches') }} <small class="muted">({{ d.stock.expiring.length }} · {{ i18n.t('%d days', expiryDays) }})</small></h2>
            <a routerLink="/records/stock_batches" [queryParams]="{ sort: 'expiry_date' }">{{ i18n.t('Batches') }} →</a>
          </div>
          <div class="data-table table-responsive">
            <table class="table table-sm table-hover align-middle">
              <thead>
                <tr>
                  <!-- Left for the same reason, this column and Left both: a date with a
                       badge after it, a quantity with its unit after it. -->
                  <!-- The one title here with two words in it, and so the only one
                       that can hold its column open: «Ημερομηνία λήξης» wants 182px
                       of the 346 a phone has, which is what the badge dropping under
                       the date was supposed to save. It wraps below md instead
                       (wrap-sm), and the two savings are one saving. -->
                  <th class="text-start wrap-sm">{{ i18n.t('Expiry date') }}</th>
                  <!-- The lot stands with the date: those two are what identify the
                       box on the shelf, and the material's name takes what is left
                       of the row rather than being read between them. -->
                  <th>{{ i18n.t('Lot') }}</th>
                  <th>{{ i18n.t('Material') }}</th>
                  <!-- The last thing a narrow screen needs: what is left is on the
                       batch's own card, a tap away through its lot. -->
                  <th class="text-start d-none d-sm-table-cell">{{ i18n.t('Left') }}</th>
                </tr>
              </thead>
              <tbody>
                @for (b of d.stock.expiring; track b.batch_id) {
                  <tr>
                    <!-- The «when» class: the badge sits under the date on a phone instead of
                         holding the column 180px wide and pushing the lot off the
                         screen; one line again from md up (styles.css). -->
                    <td class="text-start when">
                      {{ b.expiry_date }}
                      <span class="badge" [class]="b.days_left < 0 ? 'text-bg-danger' : b.days_left <= 30 ? 'text-bg-warning' : 'text-bg-secondary'">
                        {{ b.days_left < 0 ? i18n.t('expired') : b.days_left === 0 ? i18n.t('today') : i18n.t('in %d days', b.days_left) }}
                      </span>
                    </td>
                    <!-- The lot number is read as one thing (the Registry's nowrap, which
                         a list of batches takes too): squeezed, the cell was breaking
                         «RH0098» into «RH009» and «8». -->
                    <td class="nowrap"><a [routerLink]="['/records/stock_batches', b.batch_id]" [queryParams]="returnParams()">{{ b.lot_number }}</a></td>
                    <td><a [routerLink]="['/records/products', b.product_id]" [queryParams]="returnParams()">{{ b.name }}</a></td>
                    <td class="text-start text-nowrap d-none d-sm-table-cell">{{ b.quantity }}@if (b.unit) { <span class="muted small"> {{ b.unit }}</span> }</td>
                  </tr>
                } @empty {
                  <tr><td colspan="4" class="muted">{{ i18n.t('Nothing expires in the next %d days.', expiryDays) }}</td></tr>
                }
              </tbody>
            </table>
          </div>
        </section>
      </div>
      </div>
    }
  `,
})
export class DashboardPage {
  protected i18n = inject(I18n);
  protected meta = inject(Meta);
  /** Only for the greeting's name [228]. */
  protected auth = inject(Auth);
  private api = inject(Api);
  private dialog = inject(Dialog);
  private flash = inject(Flash);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  /** The menu's badges, given this page's own counts rather than asking again. */
  private counts = inject(NavCounts);
  private query = toSignal(this.route.queryParamMap, { requireSync: true });

  protected data = signal<Dashboard | null>(null);
  /** The answer as a list of one (or none), for the keyed block that fades in on another day. */
  protected shown = computed(() => {
    const d = this.data();

    return d ? [d] : [];
  });
  /** Whether a new day fades in: only when the answer is another day's, never the first (the page's own arrival) nor a vet change. */
  protected fade = signal(false);
  /**
   * Whether the clinic has rooms to tell apart at all: with one — which is
   * every clinic that never adds a second — the appointments below say nothing
   * about where they are. Read for the column alone; the dashboard's one filter
   * is the vet.
   */
  protected manyRooms = computed(() => this.rooms().length > 1);
  private rooms = signal<Option[]>([]);
  /** The vets to choose between (the dropdown's own list; «All vets» is no vet at all). */
  protected vets = signal<Option[]>([]);
  /** Also write the other way to the owners one channel can't reach: off until asked for. */
  protected fallback = signal(false);
  /** The channel being sent, while it is: both buttons wait for it. */
  protected busy = signal<Channel | null>(null);
  /** The request being answered, while it is, so a second press does nothing. */
  protected answering = signal('');

  /**
   * How an owner's ask is named: `shared/request-words.ts`, which is the one
   * place these are written, so the dashboard, an appointment's card and the
   * portal all say a part of the day identically [203].
   */
  protected readonly PART_WORDS = PART_WORDS;

  protected readonly URGENCY_WORDS = URGENCY_WORDS;

  protected readonly wordFor = wordFor;
  /** The card counting one category of materials, which has no table of its own. */
  private static readonly CONTROLLED = 'controlled';
  /**
   * The card that doesn't open its own list: the controlled drugs are read as
   * their register of what came in and went out.
   */
  private static readonly ELSEWHERE: Record<string, string[]> = {
    controlled: ['/stock/register'],
  };
  /**
   * The counter cards, in the order they are read in: the clinic's day first
   * (whose animal, which animal, when it is coming, what it is due), then
   * what an animal is, and last the two the clinic is answerable for — its
   * books and the controlled drugs it keeps.
   *
   * Named one by one rather than taken from the metadata, because this is a
   * choice of what is worth a glance and not a list of tables: a clinic's
   * visits, its home treatments and its rooms are all read from the animal's
   * own card or from the menu, and a counter of them on the way in says
   * nothing a clinic acts on. So a new table gets a card by being added here,
   * and nowhere else.
   *
   * **The vets are not among them** [325]: how many vets a practice has is a
   * number it already knows — three, and the same three next year — so the
   * card answered a question nobody opens the dashboard with, and the page's
   * top row is the one place in the app where a card that says nothing costs
   * every other card room. They are a click away on the rail, and the
   * dropdown above filters this very page by them.
   *
   * `controlled` is the one card that is not a table: it is the materials of
   * that category, counted by the server under the enum's code, and it opens
   * the register rather than a list (cardLink).
   *
   * **And neither are species, breeds, the books, the appointments or the
   * reminders any more**, by the same test: «46 breeds» is true every
   * morning, how many rows the books hold is not money, and the appointments
   * and reminders worth reading are the day's figure above and the lists
   * below, where a lifetime total said nothing either did not. Three cards
   * remain, the ones a clinic uses as a way in; the server counts only these
   * (DashboardService::CARDS), which was most of what the payload cost.
   */
  protected tables = [
    'owners',
    'patients',
    'controlled',
  ].filter(t => t === DashboardPage.CONTROLLED || !!this.meta.table(t));
  /**
   * The «+ New …» buttons in the heading: an owner and a patient, each
   * labelled with its new card's own heading (`New {singular}`, a key every
   * table carries in all three dictionaries) — a template literal, as
   * list-page's newLabel is, since the dictionary test reads quoted strings.
   */
  protected newLinks = computed(() => ['owners', 'patients']
    .map(table => ({ table, singular: this.meta.table(table)?.singular }))
    .filter(n => !!n.singular)
    .map(n => ({ table: n.table, label: this.i18n.t(`New ${n.singular}`) })));
  protected readonly today = ymd(new Date());
  /**
   * Whether the page is showing today. Three things read it [228]: the
   * greeting, the sentence under it, and (as before) the «Today» button
   * beside the picker. Until the first answer is in there is no date to
   * compare, and the page opens on today unless the address says otherwise —
   * so the unanswered state is «today» and the heading never flickers from
   * one wording to the other while it loads.
   */
  protected onToday = computed(() => (this.data()?.date ?? this.today) === this.today);
  /**
   * The day being read, written out: «Tuesday, 17 November». Intl and not a
   * dictionary — a weekday and a month name in four languages are 48 strings
   * that every browser already has, and the Greek genitive («17 Νοεμβρίου»)
   * comes out right only because the browser is formatting a whole date
   * rather than being handed a month to paste a number beside.
   *
   * No year, on purpose: the dashboard is read about this week, and a year on
   * the line would be four characters that are the same every morning. A day
   * far enough away for the year to matter was typed into the picker by
   * somebody who knows which year they typed.
   */
  protected longDate = computed(() => {
    const date = this.data()?.date ?? this.today;
    const [y, m, d] = date.split('-').map(Number);
    if (!y || !m || !d) return '';

    return new Intl.DateTimeFormat(this.i18n.lang(), { weekday: 'long', day: 'numeric', month: 'long' })
      .format(new Date(y, m - 1, d));
  });
  /**
   * What the page is headed. On today it greets the reader by name, which is
   * the design's own opening and the one line on the page that is about the
   * reader rather than about the practice; on any other day it is called what
   * it is. «Good morning» over last Tuesday's figures would be the kind of
   * wording that makes a reader doubt the figures (SKILLS §4: wording has to
   * match behaviour), and this page can show any day.
   *
   * **Which** name is the reader's own answer [236]: `nickname`, the «what
   * should we call you?» on their profile, is what they are greeted by, and
   * every colleague in the clinic has their own. Empty — which is the normal
   * state of it — falls back to `name`, and then to the **whole** of it and
   * never its first word: an account's name is as often a practice's as a
   * person's («Δοκιμαστική Κλινική»), and the first word of one of those is a
   * name cut in half rather than a first name. Which is the whole reason the
   * box exists.
   *
   * The three parts of the day are the clock's, not the clinic's: whoever
   * opens VetPal at seven is being greeted, not told when the practice opens.
   */
  protected greeting = computed(() => {
    if (!this.onToday()) return this.i18n.t('Dashboard');

    const user = this.auth.user();
    const name = (user?.nickname ?? '').trim() || (user?.name ?? '').trim();
    if (!name) return this.i18n.t('Dashboard');

    const hour = new Date().getHours();
    const word = hour < 12 ? 'Good morning, %s' : hour < 18 ? 'Good afternoon, %s' : 'Good evening, %s';

    return this.i18n.t(word, name);
  });
  /** The books' tile's month, in words and with its year: «November 2026» — Intl, as longDate is. */
  protected monthName = computed(() => {
    const [y, m] = (this.data()?.month.from ?? '').split('-').map(Number);
    if (!y || !m) return '';

    return new Intl.DateTimeFormat(this.i18n.lang(), { month: 'long', year: 'numeric' }).format(new Date(y, m - 1, 1));
  });
  /** For the space warning. */
  protected size = fileSize;
  /** The day's two money figures, in the separators of the language being read. */
  protected euro = (eur: number): string => money(eur, this.i18n.lang());
  /** How far ahead expiring batches show (the backend's StockService::EXPIRY_DAYS). */
  protected readonly expiryDays = 60;
  private date = computed(() => this.query().get('date') ?? '');
  /** The vet both lists are filtered to; empty: the whole clinic's. */
  private vet = computed(() => this.query().get('vet') ?? '');
  /** The vet by name, for the sentence over the two buttons; empty when all are shown. */
  protected vetName = computed(() => this.vets().find(v => v.id === this.data()?.vet)?.label ?? '');
  /**
   * How long an animal has been in, under the hour it came in. Counted in the
   * browser and in the reader's own clock (shared/nights-text.ts), which is
   * also what the stay's own printed report counts — one copy of the rule, so
   * the board and the paper can never disagree about how long a dog has been
   * in a cage.
   *
   * The words for a stay with no midnight in it yet are this page's own: an
   * animal that is still in came in today.
   */
  protected nights(admittedAt: string): string {
    return nightsText(this.i18n, admittedAt) || this.i18n.t('Came in today');
  }

  /** Editing an appointment or reminder returns to this dashboard: its date and its vet. */
  protected returnParams = computed(() => {
    const q = new URLSearchParams();
    if (this.date()) q.set('date', this.date());
    if (this.vet()) q.set('vet', this.vet());

    return { return: q.toString() ? `/?${q}` : '/' };
  });
  /** What the appointments card and Open calendar carry over: the week shown, and the same vet. */
  protected calendarParams = computed(() => ({ week: this.data()?.date ?? this.today, vet: this.data()?.vet ?? null }));
  /**
   * The day's own appointments open the calendar on **that day** (?view=day),
   * not the week around it: the figure beside the link counted one day, and a
   * week of columns would not add up to it.
   */
  protected dayParams = computed(() => ({ ...this.calendarParams(), view: 'day' }));
  /**
   * The ward figure opens the calendar's **ward** tab on that same day [242]:
   * the tab is where a stay is read as a span, and the day is the one the
   * figure counted — a week of bars would not add up to it, exactly as a week
   * of columns would not add up to the appointments beside it.
   */
  protected wardParams = computed(() => ({ ...this.dayParams(), tab: 'ward' }));
  /**
   * And the day's visits and money open their list and their report narrowed
   * to the same single day, which is «από … έως …» with both ends on it.
   */
  protected periodParams = computed(() => {
    const day = this.data()?.date ?? this.today;

    return { from: day, to: day };
  });

  /** What the two buttons would do, and what each says it will send. */
  protected sms = computed(() => this.plan('sms'));
  protected email = computed(() => this.plan('email'));
  /**
   * Whether there is anybody left to write to at all, which is what makes the
   * card a row of buttons or a single line. Counted **including** what the
   * other channel would add, since the box is what adds it: a card saying
   * nothing was pending and then growing two buttons when the box was ticked
   * would have been lying. One channel answers for both — `messages +
   * fallback` is the rows reachable either way, which NotifyService::pending
   * counts the same for each.
   */
  protected pending = computed(() => {
    const counts = this.data()?.notify.sms;

    return (counts?.messages ?? 0) + (counts?.fallback ?? 0);
  });
  /** The same sentence over the buttons and in the question they ask. */
  protected caption = computed(() => {
    const said = this.i18n.t(
      'One message per owner who hasn’t been told yet: the appointments from %s to %s, and the reminders due up to %s.',
      this.data()?.notify.date ?? '', this.data()?.notify.appointments_until ?? '', this.data()?.notify.until ?? '');

    // Filtered to one doctor, the buttons send only theirs: say so, since they say how many.
    return this.vetName() ? `${said} ${this.i18n.t('Only for %s.', this.vetName())}` : said;
  });

  constructor() {
    this.meta.optionsFor('veterinarians').then(v => this.vets.set(v));
    this.meta.optionsFor('rooms').then(r => this.rooms.set(r));
    effect(() => {
      const [date, vet] = [this.date(), this.vet()];
      untracked(() => this.load(date, vet));
    });
    pollWhileVisible(() => this.recheckEmail(), SLOW_POLL_MS);
    // And whenever anybody here tells an owner anything [333] — this page is
    // where a whole day goes out at once, so it is the likeliest page in the
    // app to be out of date on somebody else's sending.
    watchTold(() => void this.retold());
  }

  /**
   * Tell every owner at once through one channel. Asked once more first: it
   * writes to people and spends the clinic's SMS, and a message is not taken
   * back. Afterwards the dashboard is read again in the background, so the
   * ticks, the times and the two numbers all come from one answer — and change
   * where they stand, without the page being loaded over again.
   */
  protected async sendAll(channel: Channel): Promise<void> {
    const plan = channel === 'sms' ? this.sms() : this.email();
    const ok = await this.dialog.confirm({
      title: this.i18n.t('Send %d messages?', plan.total),
      message: this.caption(),
      confirm: this.i18n.t('Send them'),
    });
    if (!ok) {
      return;
    }
    this.busy.set(channel);
    try {
      const sent = await this.api.post<{ message: string }>(`notify/all/${channel}`,
        { date: this.data()?.notify.date, fallback: this.fallback(), vet: this.vet() });
      this.flash.next(sent.message);
      // The page's own numbers again — which hands the space meter its
      // summary too (tellTheBadges) — and the SMS counter, which is on no
      // page of ours and so is asked for [326].
      await this.recount();
      if (channel === 'sms') {
        this.counts.sent();
      }
    } catch (e) {
      this.flash.next(apiErrors(e)[0], 'danger');
    } finally {
      this.busy.set(null);
    }
  }

  /** How soon the owner asked for it, on the badges' own scale (SKILLS §4). */
  protected readonly urgencyCss = urgencyCss;

  /**
   * Booking an ask. There is no second booking path: it opens the **calendar**
   * on the day the owner asked for, in the day view, with the pet and the
   * reason carried over and the request's own code with them — and
   * `shared/quick-appointment.ts`, opened on the slot the clinic clicks, is
   * what saves it and stamps the request. So the hour is chosen where a clinic
   * chooses hours, against the week it can actually see.
   *
   * A request whose pet has been deleted cannot be booked at all (the button
   * is disabled), there being no animal left to book for.
   */
  protected book(request: Dashboard['requests']['rows'][number]): void {
    if (!request.patient_id) {
      return;
    }
    void this.router.navigate(['/calendar'], {
      queryParams: {
        week: request.preferred_date,
        view: 'day',
        request: request.id,
        patient_id: request.patient_id,
        reason: request.reason || null,
      },
    });
  }

  /**
   * Declining one. Asked first, because it is an answer to a person — and
   * said plainly in the question that nothing is sent: VetPal has no way to
   * write «no» for a clinic, and a dialog that implied it did would be the
   * wording not matching the behaviour.
   */
  protected async decline(request: Dashboard['requests']['rows'][number]): Promise<void> {
    if (this.answering()) {
      return;
    }
    const ok = await this.dialog.confirm({
      // The record by name and the day it is about, never its code (SKILLS §4).
      title: this.i18n.t('Decline this request?'),
      message: `${request.patient} — ${request.preferred_date}. `
        + this.i18n.t('The owner is not told: answer them in your own way.'),
      confirm: this.i18n.t('Decline'),
      danger: true,
    });
    if (!ok) {
      return;
    }
    this.answering.set(request.id);
    try {
      const answer = await this.api.post<{ message: string }>(`appointment-requests/${request.id}/declined`);
      this.flash.next(answer.message);
      await this.recount();
    } catch (e) {
      this.flash.next(apiErrors(e)[0], 'danger');
      // Somebody else may have answered it meanwhile: read again, so the row
      // says what it really is rather than staying as it was.
      await this.recount();
    } finally {
      this.answering.set('');
    }
  }

  /**
   * What a channel's button would send: its own messages as the server
   * counted them, and the other channel's on top when the box is ticked —
   * which is what makes the number change with it.
   */
  private plan(channel: Channel): { total: number; label: string } {
    const counts = this.data()?.notify[channel] ?? { messages: 0, fallback: 0 };
    const other = this.fallback() ? counts.fallback : 0;
    const label = channel === 'sms'
      ? (other ? this.i18n.t('Send %d SMS and %d emails', counts.messages, other) : this.i18n.t('Send %d SMS', counts.messages))
      : (other ? this.i18n.t('Send %d emails and %d SMS', counts.messages, other) : this.i18n.t('Send %d emails', counts.messages));

    return { total: counts.messages + other, label };
  }

  private async load(date: string, vet: string): Promise<void> {
    // Begun beside the sign-in check where this is the page a login landed on (core/early.ts).
    const answer = await (takeEarly<Dashboard>(dashboardKey(date, vet)) ?? this.api.get<Dashboard>('dashboard', { date, vet }));
    // Only another day: the class going on an element kept for a vet change
    // would start the fade there too.
    const before = this.data();
    this.fade.set(before !== null && before.date !== answer.date);
    this.data.set(answer);
    this.tellTheBadges();
  }

  /**
   * The menu's badges count the same two things this page has just been
   * handed — the asks it has not answered and the animals in the ward — so
   * they are given the numbers rather than asking for them again
   * (core/nav-counts.ts): a clinic sitting on the dashboard never pays for
   * those counts twice, and no badge can disagree with the list under it.
   *
   * The bar's space meter [326] is the same bargain and the same five
   * figures: this page is already handed the summary for its own alert, so
   * the meter is given it rather than the SUM being asked for again — and
   * the bar can then never say something other than the alert right under it.
   *
   * Each is handed over on its own, and only if it came: a half-read answer
   * must leave the other badge the number it had rather than blank it.
   */
  private tellTheBadges(): void {
    const data = this.data();
    if (data?.requests.count !== undefined) {
      this.counts.set('appointment_requests', data.requests.count);
    }
    if (data?.hospital.count !== undefined) {
      this.counts.set('hospitalizations', data.hospital.count);
    }
    if (data?.storage) {
      this.counts.setSpace(data.storage);
    }
  }

  /**
   * One message sent changes what the two buttons would still send, so the
   * dashboard is read again — the server counts those numbers by the very
   * rules that send them, and nothing else may. In the background: no loading
   * screen, so the lists stay where they are and only the numbers and ticks
   * move.
   */
  protected async recount(): Promise<void> {
    this.data.set(await this.api.get<Dashboard>('dashboard', { date: this.date(), vet: this.vet() }, true));
    // A request answered on this page changes the badge too, and this answer
    // already carries the new number.
    this.tellTheBadges();
  }

  /**
   * The same question the calendar asks (see there): an owner who has just
   * confirmed their email address can be written to, and the greyed-out email
   * button on their row is what says so. Read again only while a row on the
   * page is greyed out for that reason — both lists are looked through, since
   * either can hold one — so a dashboard with none makes no request.
   *
   * On a timer as well as on coming back, like the calendar's — and this was
   * tried the other way round first, on `askOnReturn` alone, because the
   * payload is the most expensive read in the app: seventeen COUNT(*)s, one per
   * Registry table, plus the stock, the space and what the two «tell everyone»
   * buttons would send, some twenty-five queries in all. It was the wrong
   * trade. Neither of the events behind `askOnReturn` fires for a window that
   * is **seen but not clicked** — a second screen, two browsers side by side,
   * the mail read in another application — so the one page with no interval
   * behind it was the one page that stayed wrong, and a feature that works
   * only for a reader who happens to click back into the window is not working.
   *
   * The cost is a real problem and not answered here: the answer is to make the
   * **question** cheap rather than to stop asking it — one count of the
   * clinic's unconfirmed addresses, with this payload re-read only when that
   * number moves. Until then the gate keeps it rare: a dashboard with every
   * address confirmed, which is nearly all of them nearly all the time, makes
   * no request at all.
   */
  private async recheckEmail(): Promise<void> {
    const shown = this.data();
    if (!shown || ![...shown.upcoming, ...shown.notifications].some(r => r.email_unconfirmed)) return;
    const [date, vet] = [this.date(), this.vet()];
    try {
      const read = await this.api.get<Dashboard>('dashboard', { date, vet }, true);
      // The date or the vet may have been changed while the answer was coming.
      if (date === this.date() && vet === this.vet()) {
        this.data.set(read);
      }
    } catch {
      // A question nobody asked for: the page is still right, so it says nothing.
    }
  }

  /**
   * The page again, because **somebody else here** has told an owner
   * something [333]: the ticks and times beside both lists, and the two
   * figures on the «tell everybody» buttons, are the clinic's doing and not
   * this browser's. One read covers all of them, the same one the page makes
   * for its own sending.
   *
   * Nobody asked for it, so a failure says nothing — the page on screen is
   * still what the clinic last knew, and `core/told-watch.ts` will call again
   * at the next move.
   */
  private async retold(): Promise<void> {
    try {
      await this.recount();
    } catch {
      // A question nobody asked: the page keeps what it has.
    }
  }

  /** Where a card opens: its own list, unless it is read elsewhere. */
  protected cardLink(table: string): string[] {
    return DashboardPage.ELSEWHERE[table] ?? ['/records', table];
  }

  /** The table's own label, or the category's for the one card that has no table. */
  protected cardLabel(table: string): string {
    return table === DashboardPage.CONTROLLED ? this.i18n.t('Controlled drugs') : this.meta.tableLabel(table);
  }

  /** The day read, into the address and not onto the history [292]. */
  protected setDate(date: string): void {
    if (!date) return; // cleared or half-typed
    samePage(this.router, this.route, { date: date === this.today ? null : date });
  }

  /** Both lists to one vet, or back to the whole clinic's («All vets»: no vet at all). */
  protected setVet(id: string): void {
    samePage(this.router, this.route, { vet: id || null });
  }
}

function ymd(d: Date): string {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

