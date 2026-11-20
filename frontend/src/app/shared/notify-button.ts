import { Component, computed, effect, inject, input, output, signal, untracked } from '@angular/core';
import { Api, apiErrors } from '../core/api';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { NavCounts } from '../core/nav-counts';
import { Icon } from './icons';

/** What a message is about: an appointment, or one occurrence of a reminder. */
export type NotifyAbout = 'appointment' | 'notification';

/**
 * Telling an animal's owner about an appointment or a reminder's occurrence,
 * by SMS or by email — on the calendar's cards and in both dashboard lists.
 *
 * A channel that can never reach this owner is not drawn at all: no SMS icon
 * where the owner has no Greek or Cypriot mobile number, no email icon where
 * they have no email (`reach`). One that could reach them but not about this —
 * the day has passed, or the owner has not confirmed their address yet — is
 * drawn and disabled, its tooltip saying which of the two it is. The server
 * refuses all of them the same way (App\Support\Notifiable).
 *
 * Not told yet: one small icon button. Already told: a tick with the time in
 * its tooltip and a "Resend" button, so sending the same thing twice is
 * always on purpose. An SMS comes off what the clinic has (the message says
 * what is left); email costs nothing. Nothing actually leaves yet — no
 * provider is connected — so the backend counts the SMS, marks the row with
 * the time, and does nothing else (App\Services\NotifyService).
 */
@Component({
  selector: 'app-notify-button',
  imports: [Icon],
  template: `
    <!-- Nothing at all where this channel can't reach the owner — unless they
         were told this way before (their number may have changed since). -->
    @if (reach() || stamp()) {
      @if (look() === 'row') {
        @if (stamp()) {
          <!-- Told already: when (in the tooltip), and telling them again is its own button. -->
          <span class="notify-sent" [title]="title()"><app-icon name="check" /></span>
          @if (can()) {
            <button type="button" class="btn btn-sm btn-link notify-again" [disabled]="busy()"
                    [title]="title()" [attr.aria-label]="title()" (click)="send()">{{ i18n.t('Resend') }}</button>
          }
        } @else {
          <button type="button" class="btn btn-sm btn-outline-secondary notify-row" [disabled]="busy() || !can()"
                  [title]="title()" [attr.aria-label]="title()" (click)="send()">
            <app-icon [name]="channel()" />
          </button>
        }
      } @else {
        <!-- On a calendar card there is no room for words: the button itself is
             lit once the owner has been told, and its tooltip says when. -->
        <button type="button" class="notify-card" [class.sent]="!!stamp()" [disabled]="busy() || !can()"
                [title]="title()" [attr.aria-label]="title()" (click)="send()">
          <app-icon [name]="channel()" />
        </button>
      }
    }
  `,
})
export class NotifyButton {
  readonly channel = input.required<'sms' | 'email'>();
  readonly about = input.required<NotifyAbout>();
  readonly id = input.required<string | number>();

  /** When the owner was last told this way ('Y-m-d H:i' from the server); null: not yet. */
  readonly sentAt = input<string | null>(null);

  /** Who it is about, so each button's tooltip says which row it belongs to. */
  readonly label = input('');

  /** Where it sits: a small square on a calendar card, or a button in a table row. */
  readonly look = input<'card' | 'row'>('row');

  /**
   * Whether this channel could reach the owner at all — the server works it out
   * per row (`can_sms`, `can_email`): false once the day has passed, or without
   * an email, or without a Greek or Cypriot mobile number. The button is then
   * disabled and says so rather than failing on the click.
   */
  readonly can = input(true);

  /**
   * Whether this channel reaches the owner at all, whatever the time — the
   * server's `reach_sms` / `reach_email`: false without an email, or without a
   * Greek or Cypriot mobile number. Then there is no button to disable: an
   * icon that could never do anything for this owner isn't drawn.
   */
  readonly reach = input(true);

  /**
   * Which of the two reasons a disabled email button has: the owner has an
   * address but has not confirmed it (`email_unconfirmed`), rather than the
   * day having passed. Both are `can` = false, and the tooltip is the only
   * place the clinic can be told which — otherwise the button is simply grey
   * for no visible reason.
   */
  readonly unconfirmed = input(false);

  /**
   * The owner has said no to these messages on their card (`opted_out`, from
   * owners.notify): the button is still drawn, since the channel reaches them,
   * and its tooltip names this reason before either of the others.
   */
  readonly optedOut = input(false);

  /** The stamp the server wrote, for a page that keeps its own copy of the row. */
  readonly sent = output<string>();

  protected i18n = inject(I18n);
  protected busy = signal(false);

  /** What this button has sent itself, else what the page was given. */
  protected stamp = computed(() => this.justSent() ?? this.sentAt());

  protected title = computed(() => {
    const at = this.stamp();
    const sms = this.channel() === 'sms';
    if (at) {
      // Told already: when — and whether telling them again is on offer.
      return [this.i18n.t(sms ? 'SMS sent %s' : 'Email sent %s', at), this.label(),
        this.can() ? this.i18n.t('Send again') : ''].filter(part => !!part).join(' · ');
    }
    if (!this.can()) {
      // Nothing to offer: the one thing worth saying is why — and for an email there
      // are two reasons, one of which the clinic can do something about.
      const why = this.optedOut()
        ? this.i18n.t('The owner does not want notifications')
        : !sms && this.unconfirmed()
          ? this.i18n.t('The owner has not confirmed this email address yet')
          : this.i18n.t(sms ? 'No SMS can be sent for this' : 'No email can be sent for this');

      return [why, this.label()].filter(part => !!part).join(' · ');
    }

    return [this.i18n.t(sms ? 'Send an SMS' : 'Send an email'), this.label()].filter(part => !!part).join(' · ');
  });

  private justSent = signal<string | null>(null);
  private api = inject(Api);
  private flash = inject(Flash);
  private counts = inject(NavCounts);

  constructor() {
    // The row under the button has been told about again, or is no longer the
    // one this button sent about: an appointment moved to another time keeps
    // its card (and so this very button), while the server drops the stamps
    // saying the owner was told — what went out was about the hour it has
    // left behind. So the page's answer takes over from what the button
    // remembers of its own click, and the tick goes with the time it meant.
    effect(() => {
      this.sentAt();
      untracked(() => this.justSent.set(null));
    });
  }

  protected async send(): Promise<void> {
    this.busy.set(true);
    try {
      const r = await this.api.post<{ message: string; sent_at: string }>(`notify/${this.channel()}`,
        { about: this.about(), id: this.id() });
      this.justSent.set(r.sent_at);
      this.sent.emit(r.sent_at);
      this.flash.next(r.message);
      // An SMS has gone, so the bar's counter has moved [326]: it is on every
      // page and must not be the one thing on the screen still saying what the
      // clinic had before this press.
      if (this.channel() === 'sms') {
        this.counts.sent();
      }
    } catch (e) {
      this.flash.next(apiErrors(e)[0], 'danger');
    } finally {
      this.busy.set(false);
    }
  }
}
