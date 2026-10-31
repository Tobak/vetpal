import { Component, computed, inject, input, signal } from '@angular/core';
import { Api, apiErrors } from '../core/api';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { Section } from './section';

/** As long a subject and a message as the server takes (App\Services\OwnerMessageService). */
const MAX_SUBJECT = 150;
const MAX_MESSAGE = 5000;

/**
 * On an owner's own card: a message the clinic writes itself and sends to
 * them by email (POST /owners/{id}/message).
 *
 * The other buttons that write to an owner — the calendar's, the dashboard's,
 * an appointment's card (shared/notify-button.ts) — send one of VetPal's own
 * three messages about a record, and tick that record off as told. This one
 * is a box to type in: the clinic's subject, the clinic's words, about
 * whatever they are ringing the owner about anyway. So there is no tick, no
 * «Resend», and nothing to count: two messages are two messages.
 *
 * It folds like every other part of a card and starts folded — a compose box
 * is bulky, and the reader opening an owner is usually not writing to them —
 * and it is not drawn at all without an address to write to. An address the
 * owner has not confirmed gets the headline and the reason in place of the
 * box, rather than a box whose button could only be refused: unlike a
 * notify button, which is greyed out because it is about to become worth
 * pressing, there is nothing here to type into meanwhile.
 */
@Component({
  selector: 'app-owner-message-card',
  imports: [Section],
  template: `
    @if (email(); as address) {
      <app-section class="card-section" [heading]="i18n.t('Write to the owner')">
        @if (confirmed()) {
          <p class="muted mb-2">{{ i18n.t('An email to %s, from the clinic. It is sent exactly as you write it; VetPal adds only a line saying why it arrived.', address) }}</p>
          <div class="row g-3">
            <div class="col-12">
              <label class="form-label" for="owner-message-subject">{{ i18n.t('Subject') }}</label>
              <input class="form-control" id="owner-message-subject" type="text" [attr.maxlength]="maxSubject"
                     [disabled]="sending()" [value]="subject()" (input)="subject.set($any($event.target).value)">
            </div>
            <div class="col-12">
              <label class="form-label" for="owner-message-body">{{ i18n.t('Message') }}</label>
              <textarea class="form-control" id="owner-message-body" rows="6" [attr.maxlength]="maxMessage"
                        [disabled]="sending()" [value]="body()"
                        (input)="body.set($any($event.target).value)"></textarea>
            </div>
          </div>
          <div class="mt-3">
            <button type="button" class="btn btn-primary" [disabled]="!ready() || sending()" (click)="send()">
              {{ sending() ? i18n.t('Sending…') : i18n.t('Send email') }}
            </button>
          </div>
        } @else {
          <p class="muted mb-0">{{ i18n.t('Nothing is emailed to an address the owner has not confirmed yet.') }}</p>
        }
      </app-section>
    }
  `,
})
export class OwnerMessageCard {
  /** The saved owner being written to. */
  readonly ownerId = input.required<string>();
  /** The address as it is **stored** — one being typed into the form above is not an address yet. */
  readonly email = input<string | null>(null);
  /** Whether the owner has confirmed that stored address. */
  readonly confirmed = input(false);

  protected i18n = inject(I18n);
  private api = inject(Api);
  private flash = inject(Flash);

  protected readonly maxSubject = MAX_SUBJECT;
  protected readonly maxMessage = MAX_MESSAGE;

  protected subject = signal('');
  protected body = signal('');
  protected sending = signal(false);

  /** Both boxes written in: the server asks for both, so the button says so first. */
  protected ready = computed(() => this.subject().trim() !== '' && this.body().trim() !== '');

  /**
   * Send it, and empty the boxes once it has gone — the next message to this
   * owner is a different message, and leaving the last one in the box invites
   * sending it twice. A refusal leaves what was typed exactly where it is.
   */
  protected async send(): Promise<void> {
    if (!this.ready() || this.sending()) return;
    this.sending.set(true);
    try {
      const r = await this.api.post<{ message: string }>(`owners/${encodeURIComponent(this.ownerId())}/message`,
        { subject: this.subject().trim(), message: this.body() });
      this.subject.set('');
      this.body.set('');
      this.flash.next(r.message);
    } catch (e) {
      this.flash.next(apiErrors(e)[0], 'danger');
    } finally {
      this.sending.set(false);
    }
  }
}
