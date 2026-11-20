import { Component, computed, effect, inject, input, signal, untracked } from '@angular/core';
import { Api } from '../core/api';
import { I18n } from '../core/i18n';
import { watchTold } from '../core/told-watch';
import { NotifyAbout, NotifyButton } from './notify-button';

/**
 * What a record's owner may be told, and what they have been told already —
 * the same answers the calendar and the dashboard get for their own rows
 * (GET /notify/state/{table}/{id}, App\Services\NotifyService::state).
 */
export interface NotifyState {
  /** What a message is about, as POST /notify/{channel} wants it. */
  about: NotifyAbout;
  id: string;
  /** When it is due, to the minute (a reminder's occurrence: the day). */
  due_at: string | null;
  patient: string | null;
  owner: string | null;
  /** The appointment's reason, or the reminder's title. */
  detail: string | null;
  sms_sent_at: string | null;
  email_sent_at: string | null;
  can_sms: boolean;
  can_email: boolean;
  reach_sms: boolean;
  reach_email: boolean;
  email_unconfirmed: boolean;
  /** The owner has said no to these messages on their card. */
  opted_out: boolean;
}

/**
 * On a saved record's own card: telling the animal's owner about it, by SMS or
 * by email — the same two buttons the calendar's cards and both dashboard
 * lists carry (shared/notify-button.ts), so the clinic can write to the owner
 * from the record it is looking at instead of going to find it on the
 * calendar.
 *
 * The part is not drawn at all where neither channel could ever reach this
 * owner (no mobile number and no email) and nothing has been sent either: an
 * empty box saying nothing is worse than no box. A channel that reaches them
 * but can't be pressed about this — the time has gone, or the address is
 * waiting to be confirmed — is drawn and disabled, its tooltip saying which.
 *
 * Read in the background, so a card never waits for it, and quietly: a record
 * nothing is ever sent about simply has no such part.
 */
@Component({
  selector: 'app-notify-card',
  imports: [NotifyButton],
  template: `
    @if (shown(); as s) {
      <div class="card card-body mb-3 tell-owner">
        <h2 class="h6">{{ i18n.t('Tell the owner') }}</h2>
        <p class="muted mb-2">{{ line(s) }}</p>
        <!-- Each button under its channel's name: a lone icon is plain enough in a
             column headed SMS, and cryptic on a card with no such heading. -->
        <div class="d-flex flex-wrap gap-4 align-items-center">
          @if (draws(s, 'sms')) {
            <span class="tell-channel">
              <span class="muted">SMS</span>
              <app-notify-button channel="sms" [about]="s.about" [id]="s.id" [sentAt]="s.sms_sent_at"
                                 [can]="s.can_sms" [reach]="s.reach_sms" [optedOut]="s.opted_out" [label]="label(s)"
                                 (sent)="told('sms_sent_at', $event)" />
            </span>
          }
          @if (draws(s, 'email')) {
            <span class="tell-channel">
              <span class="muted">Email</span>
              <app-notify-button channel="email" [about]="s.about" [id]="s.id" [sentAt]="s.email_sent_at"
                                 [can]="s.can_email" [reach]="s.reach_email" [unconfirmed]="s.email_unconfirmed" [optedOut]="s.opted_out"
                                 [label]="label(s)" (sent)="told('email_sent_at', $event)" />
            </span>
          }
        </div>
      </div>
    }
  `,
})
export class NotifyCard {
  /** The record showing the part: a saved one of a table messages are sent about. */
  readonly table = input.required<string>();
  readonly recordId = input.required<string>();

  protected i18n = inject(I18n);
  private api = inject(Api);
  private state = signal<NotifyState | null>(null);

  /**
   * The part, or nothing: a record no message is ever sent about, or an owner
   * neither channel can reach who has not been told either way (one who was
   * keeps the part, their number may have changed since — the buttons
   * themselves hold to the same rule).
   */
  protected shown = computed(() => {
    const s = this.state();
    if (!s) return null;
    return s.reach_sms || s.reach_email || s.sms_sent_at || s.email_sent_at ? s : null;
  });

  constructor() {
    effect(() => {
      const [table, id] = [this.table(), this.recordId()];
      untracked(() => this.load(table, id));
    });
    // And again whenever anybody here tells an owner anything [333]: this
    // card is read from a record that two people can have open at once, and
    // the part it draws is exactly what the other one has just changed.
    // Quietly — the card is right until the answer says otherwise, and the
    // part must not blink out and back for news of another record entirely.
    watchTold(() => void this.load(this.table(), this.recordId(), true));
  }

  /**
   * What the owner may be told and what they have been told. `quiet` is for a
   * read nobody asked for: the part keeps what it is drawing until the new
   * answer is here, where a load the reader *did* ask for (another record)
   * empties it first, that being a different record's state and not this
   * one's.
   */
  private async load(table: string, id: string, quiet = false): Promise<void> {
    if (!quiet) this.state.set(null);
    try {
      const r = await this.api.get<{ data: NotifyState | null }>(`notify/state/${table}/${encodeURIComponent(id)}`, {}, true);
      // The card may have been left while the answer was on its way.
      if (this.table() === table && this.recordId() === id) this.state.set(r.data);
    } catch {
      // Nothing the reader asked for: the card is still right without the part.
    }
  }

  /**
   * Whether this channel has a button at all, which is also whether its name
   * is worth writing: shared/notify-button.ts draws nothing where the channel
   * can never reach this owner, and the card would otherwise leave the word
   * «SMS» standing on its own beside nothing.
   */
  protected draws(s: NotifyState, channel: 'sms' | 'email'): boolean {
    return channel === 'sms' ? !!(s.reach_sms || s.sms_sent_at) : !!(s.reach_email || s.email_sent_at);
  }

  /** Who it is about and when — and what it is for, where the record says. */
  protected line(s: NotifyState): string {
    return [s.owner, s.patient, s.due_at, s.detail].filter(part => !!part).join(' · ');
  }

  /** What each button's tooltip names, as both dashboard lists name it. */
  protected label(s: NotifyState): string {
    return [s.patient, s.due_at].filter(part => !!part).join(' · ');
  }

  /** Keep what the button has just sent, so the tick is the card's own too. */
  protected told(column: 'sms_sent_at' | 'email_sent_at', at: string): void {
    this.state.update(s => (s ? { ...s, [column]: at } : s));
  }
}
