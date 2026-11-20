import { Component, computed, effect, inject, input, output, signal, untracked } from '@angular/core';
import { Api, apiErrors } from '../core/api';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { Icon } from './icons';

/**
 * What an appointment's card draws the vet's button from
 * (GET /appointments/{id}/vet-invite, App\Services\VetInviteService::state).
 */
export interface VetInviteState {
  vet: string | null;
  /** The vet has an email on their card: without one there is no button at all. */
  reach: boolean;
  /** It may be sent now: still ahead, and scheduled — or cancelled after the vet was sent it. */
  can: boolean;
  /** Cancelled: what goes is the cancellation, which takes the event off the vet's calendar. */
  cancel: boolean;
  /** When the vet was last sent it ('Y-m-d H:i'); null: never. */
  invited_at: string | null;
  /** Who it was sent to, and whether that is still the vet on it [421]. */
  invited_vet: string | null;
  same: boolean;
}

/**
 * Sending an appointment to its vet as a calendar invitation — an email with
 * an `.ics` that Google, Outlook and Apple calendars take in — on the
 * calendar's cards and on the appointment's own card.
 *
 * As the owner's buttons (shared/notify-button.ts): nothing where the vet has
 * no email, disabled with its reason in the tooltip where it can't go now,
 * and lit once sent, pressing it again sending again — which **moves** the
 * event the vet already has rather than adding a second, the invitation
 * keeping one identity per appointment.
 */
@Component({
  selector: 'app-vet-invite-button',
  imports: [Icon],
  template: `
    @if (reach() || stamp()) {
      @if (look() === 'row') {
        <button type="button" class="btn btn-sm" [class.btn-outline-secondary]="!!stamp()" [class.btn-outline-primary]="!stamp()"
                [disabled]="busy() || !can()" [title]="title()" (click)="send()">
          <app-icon name="calendar" />
          {{ i18n.t(stamp() ? 'Resend' : cancel() ? 'Send the cancellation' : 'Invite the vet') }}
        </button>
      } @else {
        <button type="button" class="notify-card" [class.sent]="!!stamp()" [disabled]="busy() || !can()"
                [title]="title()" [attr.aria-label]="title()" (click)="send()">
          <app-icon name="calendar" />
        </button>
      }
    }
  `,
})
export class VetInviteButton {
  readonly id = input.required<string>();
  readonly invitedAt = input<string | null>(null);
  readonly reach = input(true);
  readonly can = input(true);
  readonly cancel = input(false);
  /** Who and when, so each tooltip says which appointment it belongs to. */
  readonly label = input('');
  readonly look = input<'card' | 'row'>('card');

  readonly sent = output<string>();

  protected i18n = inject(I18n);
  protected busy = signal(false);
  private justSent = signal<string | null>(null);
  private api = inject(Api);
  private flash = inject(Flash);

  protected stamp = computed(() => this.justSent() ?? this.invitedAt());

  protected title = computed(() => {
    const at = this.stamp();
    const parts = at
      ? [this.i18n.t('Calendar invitation sent %s', at), this.label(), this.can() ? this.i18n.t('Send again') : '']
      : [this.i18n.t(!this.can() ? 'No invitation can be sent for this'
        : this.cancel() ? 'Send the cancellation to the vet' : 'Send the vet a calendar invitation'), this.label()];
    return parts.filter(part => !!part).join(' · ');
  });

  constructor() {
    // The page's answer takes over from what the button remembers of its own click.
    effect(() => {
      this.invitedAt();
      untracked(() => this.justSent.set(null));
    });
  }

  protected async send(): Promise<void> {
    this.busy.set(true);
    try {
      // Sent again: the updated invitation alone, which moves the event [428].
      const r = await this.api.post<{ message: string; invited_at: string }>(`appointments/${encodeURIComponent(this.id())}/vet-invite`);
      this.justSent.set(r.invited_at);
      this.sent.emit(r.invited_at);
      this.flash.next(r.message);
    } catch (e) {
      this.flash.next(apiErrors(e)[0], 'danger');
    } finally {
      this.busy.set(false);
    }
  }
}

/**
 * On an appointment's own card: the vet's invitation, under the owner's two
 * buttons. Not drawn where the appointment has no vet, or a vet with no
 * email who was never sent it — an empty box saying nothing is worse than
 * no box. Read again whenever what decides it is saved (`stored`: the vet,
 * the hour, the status).
 */
@Component({
  selector: 'app-vet-invite-card',
  imports: [VetInviteButton],
  template: `
    @if (shown(); as s) {
      <div class="card card-body mb-3 tell-owner">
        <h2 class="h6">{{ i18n.t('Tell the vet') }}</h2>
        <p class="muted mb-2">{{ s.vet }}@if (s.invited_at && s.same) { · {{ i18n.t('Calendar invitation sent %s', s.invited_at) }}}</p>
        <div>
          <app-vet-invite-button look="row" [id]="recordId()" [invitedAt]="s.same ? s.invited_at : null" [reach]="s.reach" [can]="s.can"
                                 [cancel]="s.cancel" [label]="s.vet ?? ''" (sent)="told($event)" />
        </div>
      </div>
    }
  `,
})
export class VetInviteCard {
  readonly recordId = input.required<string>();
  /** What the card has saved of the vet, the hour and the status: a change reads the state again. */
  readonly stored = input('');

  protected i18n = inject(I18n);
  private api = inject(Api);
  private state = signal<VetInviteState | null>(null);

  protected shown = computed(() => {
    const s = this.state();
    return s && s.vet && (s.reach || s.invited_at) ? s : null;
  });

  constructor() {
    effect(() => {
      const id = this.recordId();
      this.stored();
      untracked(() => this.load(id));
    });
  }

  private async load(id: string): Promise<void> {
    try {
      const r = await this.api.get<{ data: VetInviteState | null }>(`appointments/${encodeURIComponent(id)}/vet-invite`, {}, true);
      if (this.recordId() === id) this.state.set(r.data);
    } catch {
      // Nothing the reader asked for: the card is still right without the part.
    }
  }

  protected told(at: string): void {
    this.state.update(s => (s ? { ...s, invited_at: at } : s));
  }
}
