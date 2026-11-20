import { Injectable, inject } from '@angular/core';
import { Api, apiErrors } from './api';
import { ConfirmChoice, Dialog } from './dialog';
import { I18n } from './i18n';

/** The vet's boxes among the owner's in one question: send the invitation, or the cancellation. */
export const VET_INVITE = 'vet';
export const VET_CANCEL = 'vet_cancel';
/** Every key a question may carry for the vet, to keep them apart from the owner's channels. */
export const VET_CHOICES: readonly string[] = [VET_INVITE, VET_CANCEL];

/** As GET /appointments/{id}/vet-invite answers (App\Services\VetInviteService::state). */
interface VetState {
  vet: string | null;
  reach: boolean;
  invited_at: string | null;
  /** Who has the event: the vet it was sent to, who may no longer be the one on it. */
  invited_vet: string | null;
  /** That is still the vet on the appointment. */
  same: boolean;
  /** A cancellation could reach them now. */
  withdraw: boolean;
  /** The vet it is about to be given to, where one was named. */
  other?: { vet: string; reach: boolean } | null;
}

/**
 * Keeping an appointment's vet's calendar right, from the question asked
 * before a change is saved, beside the owner's boxes (core/notify-off.ts):
 *
 * - **changed** (its hour, end, animal or reason): send the vet who has it
 *   the invitation again, which moves the event [419];
 * - **given to another vet**: the cancellation to the vet who has it, the
 *   invitation to the new one where they have an email [421];
 * - **cancelled or deleted**: the cancellation to the vet who has it [421].
 *
 * Only asked where the appointment was sent to a vet before: a vet who never
 * had the event has nothing out of date. The boxes open ticked — the vet's
 * calendar is wrong otherwise — and the clinic can untick them.
 */
@Injectable({ providedIn: 'root' })
export class VetRetell {
  private api = inject(Api);
  private i18n = inject(I18n);
  private dialog = inject(Dialog);

  /**
   * A new appointment, just created with a vet [434]: where that vet has an
   * email and the appointment is still ahead, ask whether to send them the
   * calendar invitation, and send it if told to. Asked **after** the save —
   * there is no appointment to invite anybody to before it — and nothing at
   * all where there is nothing to offer. What it says goes in the save's flash.
   */
  async offerNew(id: string, vetId: string | null | undefined, start: string | null | undefined): Promise<{ said: string[]; failed: boolean }> {
    const none = { said: [], failed: false };
    const vet = id ? await this.reachable(vetId, start) : null;
    if (!vet) return none;
    const answer = await this.dialog.ask({
      title: this.i18n.t('Send %s a calendar invitation?', vet.name ?? ''),
      message: this.i18n.t('The appointment goes into their calendar, and moves with it when it changes.'),
      icon: 'calendar',
      confirm: this.i18n.t('Send'),
      cancel: this.i18n.t('Not now'),
    });
    if (!answer.ok) return none;
    const sent = await this.send(id, [VET_INVITE]);
    return { said: sent.said, failed: sent.failed };
  }

  /**
   * An appointment given a vet for the first time [435]: the box offering to
   * invite them, in the question before the save, where they have an email
   * and the appointment is still ahead. Ticked, as the vet's boxes are.
   */
  async firstChoices(vetId: string, start: string | null | undefined): Promise<ConfirmChoice[]> {
    const vet = await this.reachable(vetId, start);
    return vet ? [{
      key: VET_INVITE, checked: true,
      heading: this.i18n.t('Send %s a calendar invitation?', vet.name ?? ''),
      label: this.i18n.t('Send the invitation to %s', vet.name ?? ''),
    }] : [];
  }

  /**
   * The vet, where an invitation could reach them about an appointment at
   * `start`: one chosen, with an email on their card, and the hour still
   * ahead. Null otherwise, and where the card can't be read.
   */
  private async reachable(vetId: string | null | undefined, start: string | null | undefined): Promise<{ name?: string | null } | null> {
    // The form holds "YYYY-MM-DDTHH:mm", the clinic's own clock, as the browser reads a local time.
    const at = start ? new Date(String(start).slice(0, 16).replace(' ', 'T')) : null;
    if (!vetId || !at || isNaN(at.getTime()) || at.getTime() <= Date.now()) return null;
    try {
      const vet = (await this.api.get<{ data: { name?: string | null; email?: string | null } }>(
        `records/veterinarians/${encodeURIComponent(vetId)}`, {}, true)).data;
      return vet?.email?.trim() ? vet : null;
    } catch {
      return null; // no answer: nothing is asked
    }
  }

  private async state(id: string, otherVet?: string): Promise<VetState | null> {
    try {
      const r = await this.api.get<{ data: VetState | null }>(`appointments/${encodeURIComponent(id)}/vet-invite`,
        otherVet ? { vet: otherVet } : {}, true);
      return r.data;
    } catch {
      return null; // no answer: the question simply doesn't ask
    }
  }

  /** Cancelled or deleted: the cancellation to the vet who has it. */
  async cancelChoices(id: string): Promise<ConfirmChoice[]> {
    const s = await this.state(id);
    if (!s?.withdraw) return [];
    return [{
      key: VET_CANCEL, checked: true,
      heading: this.i18n.t('The vet has this appointment in their calendar. Take it off?'),
      label: this.i18n.t('Send the cancellation to %s', s.invited_vet ?? ''),
    }];
  }

  /**
   * Changed. `newVet` is the vet it is being given to when that is part of
   * the change ('' for none at all); undefined when the vet stays.
   */
  async changeChoices(id: string, newVet?: string): Promise<ConfirmChoice[]> {
    const s = await this.state(id, newVet || undefined);
    if (!s?.invited_at) return [];
    if (newVet === undefined) {
      return s.same && s.reach ? [{
        key: VET_INVITE, checked: true,
        heading: this.i18n.t('The vet has this appointment in their calendar. Send them the change?'),
        label: this.i18n.t('Update %s’s calendar', s.vet ?? ''),
      }] : [];
    }
    const choices: ConfirmChoice[] = [];
    if (s.withdraw) {
      choices.push({ key: VET_CANCEL, checked: true, label: this.i18n.t('Send the cancellation to %s', s.invited_vet ?? '') });
    }
    if (s.other?.reach) {
      choices.push({ key: VET_INVITE, checked: true, label: this.i18n.t('Send the invitation to %s', s.other.vet) });
    }
    if (choices.length) choices[0].heading = this.i18n.t('The vet has changed. Update their calendars?');
    return choices;
  }

  /**
   * Send what was ticked, once the appointment itself is saved: the
   * cancellation first, so a vet change reads in order in both calendars.
   * `at` is the new invitation's time, or null.
   */
  async send(id: string, picked: string[]): Promise<{ said: string[]; failed: boolean; at: string | null; sent: boolean }> {
    const said: string[] = [];
    let failed = false;
    let at: string | null = null;
    let sent = false;
    for (const [key, path] of [[VET_CANCEL, 'vet-invite/withdraw'], [VET_INVITE, 'vet-invite']] as const) {
      if (!picked.includes(key)) continue;
      try {
        // An update is the updated invitation alone [428]: the same event, so the
        // vet's calendar moves it — no cancellation goes before it.
        const r = await this.api.post<{ message: string; invited_at: string | null }>(`appointments/${encodeURIComponent(id)}/${path}`);
        said.push(r.message);
        at = r.invited_at ?? at;
        sent = true;
      } catch (e) {
        said.push(apiErrors(e)[0]);
        failed = true;
      }
    }
    return { said, failed, at, sent };
  }
}
