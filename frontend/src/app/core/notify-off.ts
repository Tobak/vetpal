import { Injectable, inject } from '@angular/core';
import { Api, apiErrors } from './api';
import { ConfirmChoice } from './dialog';
import { I18n } from './i18n';

/** Which channels may be offered for telling an owner that something is off. */
export interface NotifyOffer {
  sms: boolean;
  email: boolean;
}

const CHANNELS = ['sms', 'email'] as const;

/**
 * Telling an animal's owner that something is off — an appointment being
 * cancelled or deleted.
 *
 * Only an owner who has already been told about it is asked about at all
 * (there is no point telling them it is off if they never heard it was on),
 * and only through a channel that can still reach them. The server works both
 * out (GET /notify/offer/{table}/{id}) and holds whatever is sent to the same
 * rules (App\Services\NotifyService), so a box is never offered that would
 * then be refused.
 *
 * The boxes go in the question itself (core/dialog.ts: `choices`), and the
 * words live here, so they read the same wherever something is called off:
 * the calendar's cards, a list's rows, a record's own page, and the form that
 * cancels one.
 */
@Injectable({ providedIn: 'root' })
export class NotifyOff {
  private api = inject(Api);
  private i18n = inject(I18n);

  /** Nothing on offer: for a record no message is ever sent about. */
  static readonly NONE: NotifyOffer = { sms: false, email: false };

  /**
   * What the server would allow for this record. `about` comes from the
   * table's own metadata (TableMeta.notify): without it nothing is asked and
   * nothing is requested.
   */
  async offer(table: string, id: string, about: string | undefined): Promise<NotifyOffer> {
    if (!about) return NotifyOff.NONE;
    try {
      return await this.api.get<NotifyOffer>(`notify/offer/${table}/${encodeURIComponent(id)}`, {}, true);
    } catch {
      return NotifyOff.NONE; // no answer: the question simply doesn't ask
    }
  }

  /** The boxes to put in the question; empty when there is nothing to offer. */
  choices(offer: NotifyOffer): ConfirmChoice[] {
    return CHANNELS.filter(channel => offer[channel])
      .map(channel => ({ key: channel, label: this.i18n.t(channel === 'sms' ? 'By SMS' : 'By email') }));
  }

  /** The heading over them, which is also why it is being asked. */
  title(): string {
    return this.i18n.t('The owner has been told about this. Tell them it is off?');
  }

  /**
   * Tell the owner through each channel ticked, once the record itself has
   * been saved — what a *cancelled* appointment does. A deleted one is told
   * about by the delete itself (DELETE …?notify=), the last moment its owner
   * can still be found.
   *
   * Each channel is its own message, and the server's own words are given
   * back for the flash; `failed` is true if any of them was refused, so the
   * message can be shown as the warning it is.
   */
  async tell(about: string | undefined, id: string, channels: string[]): Promise<{ said: string[]; failed: boolean }> {
    const said: string[] = [];
    let failed = false;
    if (!about) return { said, failed }; // a table nothing is ever sent about
    for (const channel of channels) {
      try {
        said.push((await this.api.post<{ message: string }>(`notify/${channel}`, { about, id })).message);
      } catch (e) {
        said.push(apiErrors(e)[0]);
        failed = true;
      }
    }
    return { said, failed };
  }
}
