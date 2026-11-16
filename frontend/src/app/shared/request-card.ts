import { Component, computed, effect, inject, input, signal, untracked } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { RequestsWaiting } from '../core/requests-waiting';
import { PART_WORDS, URGENCY_WORDS, urgencyCss, wordFor } from './request-words';

/** One of the owner's asks, as both sides of the app read one. */
export interface AppointmentRequest {
  id: string;
  patient_id: string | null;
  patient: string;
  preferred_date: string;
  second_date: string | null;
  part_of_day: string;
  urgency: string;
  reason: string | null;
  status: string;
  appointment_id: string | null;
  requested_at: string | null;
  answered_at: string | null;
}

/** How one appointment stands with the owners' asks (GET /appointment-requests/for/{id}). */
export interface RequestState {
  /** The ask this appointment was booked as, if it answered one. */
  answered: AppointmentRequest | null;
  /** This animal's asks still waiting, which this appointment could answer. */
  open: AppointmentRequest[];
}

/**
 * On a saved appointment's card: the owner's ask it answers.
 *
 * There have always been two ways these two meet, and until [203] only one of
 * them existed. The dashboard's «Κλείσε ραντεβού» is a **request looking for
 * an hour**: it opens the calendar on the day the owner asked for and the
 * booking made there stamps the ask (`pages/calendar-page.ts`). This is the
 * other way round — an **hour that turns out to answer a request**, which is
 * what happens when the owner rings up, or the clinic books from the calendar
 * as it always does and only then notices the ask waiting. Without it the
 * clinic had to decline the request and re-book it from the dashboard to say
 * the same thing.
 *
 * Connecting is a button and never part of saving the appointment: the
 * appointment is the clinic's record and the ask is the owner's, and pressing
 * Save on an hour should not quietly answer somebody. It is also why there is
 * no field for it on the form — the link is kept on the **request** and
 * nowhere else, so an appointment has no column of its own that could
 * disagree with it.
 *
 * Connecting closes the ask: the request becomes «booked», with this
 * appointment named on it, and leaves the clinic's queue. That is one
 * conditional UPDATE on the server, so two people pressing at once answer it
 * once (App\Services\AppointmentRequestService::answer).
 *
 * Read in the background and quietly: an appointment that answered nothing
 * and whose animal has nothing waiting simply has no such part, exactly as
 * `shared/notify-card.ts` draws none where no message could be sent.
 */
@Component({
  selector: 'app-request-card',
  imports: [RouterLink],
  template: `
    @if (state(); as s) {
      <div class="card card-body mb-3">
        <h2 class="h6">{{ i18n.t('Appointment Request') }}</h2>

        @if (s.answered; as a) {
          <!-- What it already answers. A statement, not a control: the ask is
               the owner's and the appointment is the clinic's answer to it. -->
          <p class="mb-0">
            {{ i18n.t('This appointment answers an appointment request.') }}
            <a [routerLink]="['/records/appointment_requests', a.id]" [queryParams]="returnParams()">{{ line(a) }}</a>
          </p>
        } @else if (s.open.length) {
          <p class="muted mb-2">
            {{ s.open.length === 1
                 ? i18n.t('This animal has an appointment request waiting. Connect it to this appointment?')
                 : i18n.t('This animal has %d appointment requests waiting. Connect one to this appointment?', s.open.length) }}
          </p>
          <div class="d-flex flex-wrap gap-2 align-items-center">
            <select class="form-select w-auto" [disabled]="busy()"
                    [attr.aria-label]="i18n.t('Appointment Request')"
                    (change)="chosen.set($any($event.target).value)">
              @for (r of s.open; track r.id) {
                <option [value]="r.id" [selected]="r.id === chosen()">{{ line(r) }}</option>
              }
            </select>
            <span class="badge" [class]="urgencyCss(urgencyOf(s))">{{ i18n.t(wordFor(URGENCY_WORDS, urgencyOf(s))) }}</span>
            <button type="button" class="btn btn-primary" [disabled]="busy()" (click)="connect()">
              {{ i18n.t('Connect and close the request') }}
            </button>
          </div>
        }
      </div>
    }
  `,
})
export class RequestCard {
  /** The appointment showing the part: a saved one. */
  readonly recordId = input.required<string>();
  /** Where a link back to this card should return to. */
  readonly returnTo = input('');

  protected i18n = inject(I18n);
  private api = inject(Api);
  private flash = inject(Flash);
  private waiting = inject(RequestsWaiting);

  protected state = signal<RequestState | null>(null);
  protected busy = signal(false);
  /** Which of the waiting asks the dropdown is on; the first one until it is touched. */
  protected chosen = signal('');

  protected readonly URGENCY_WORDS = URGENCY_WORDS;
  protected readonly urgencyCss = urgencyCss;
  protected readonly wordFor = wordFor;

  protected returnParams = computed(() => (this.returnTo() ? { return: this.returnTo() } : {}));

  constructor() {
    effect(() => {
      const id = this.recordId();
      untracked(() => this.load(id));
    });
  }

  private async load(id: string): Promise<void> {
    this.state.set(null);
    this.chosen.set('');
    try {
      const r = await this.api.get<{ data: RequestState | null }>(
        `appointment-requests/for/${encodeURIComponent(id)}`, {}, true);
      // The card may have been left while the answer was on its way.
      if (this.recordId() === id) {
        this.state.set(r.data);
        this.chosen.set(r.data?.open[0]?.id ?? '');
      }
    } catch {
      // Nothing the reader asked for: the card is still right without the part.
    }
  }

  /**
   * Connect, which closes the ask. What comes back is put straight into the
   * part — the chosen request becomes the one this appointment `answered` —
   * so the card says the new truth without reading itself again.
   *
   * A failure is said and nothing changes: the commonest one by far is
   * somebody else having answered it a moment ago, and the right thing then
   * is to show that it is gone, which a reload of the part does.
   */
  protected async connect(): Promise<void> {
    const id = this.chosen();
    if (!id || this.busy()) {
      return;
    }
    this.busy.set(true);
    try {
      const answer = await this.api.post<{ message: string; data: AppointmentRequest }>(
        `appointment-requests/${encodeURIComponent(id)}/booked`, { appointment_id: this.recordId() });
      this.state.set({ answered: answer.data, open: [] });
      this.flash.next(answer.message);
      // One fewer waiting: the badge in the bar is above this card and would
      // otherwise carry the old number until its own slow poll came round.
      void this.waiting.refresh();
    } catch (e) {
      this.flash.next(apiErrors(e)[0], 'danger');
      await this.load(this.recordId());
    } finally {
      this.busy.set(false);
    }
  }

  /** The urgency of whichever ask is chosen, for the badge beside the dropdown. */
  protected urgencyOf(s: RequestState): string {
    return s.open.find(r => r.id === this.chosen())?.urgency ?? s.open[0]?.urgency ?? '';
  }

  /**
   * How an ask reads in one line: the day, the part of it, and what it is
   * about. Never a code — a clinic reads «3 Δεκεμβρίου 2026 · πρωί · Εμβόλιο»
   * and not «X001» (SKILLS §4).
   */
  protected line(r: AppointmentRequest): string {
    return [r.preferred_date, this.i18n.t(wordFor(PART_WORDS, r.part_of_day)), r.reason]
      .filter(part => !!part).join(' · ');
  }
}
