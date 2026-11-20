import { Injectable, inject } from '@angular/core';
import { Api } from './api';
import { Dialog } from './dialog';
import { Flash } from './flash';
import { I18n } from './i18n';
import { Meta } from './meta';
import { NotifyOff } from './notify-off';
import { VET_CANCEL, VET_CHOICES, VetRetell } from './vet-retell';
import { NavCounts } from './nav-counts';

/**
 * Deleting a record, from a list row or its own card: ask in the app's
 * dialog — naming it, and listing what goes with it, since deletes cascade
 * (an owner's pets, their appointments, files…) — then delete and show the
 * server's reply.
 *
 * The same question offers to tell the owner that it is off, where that is
 * on offer (an appointment they have already been told about: core/notify-off.ts);
 * what is ticked goes with the delete, so the message is sent by the server
 * once the row is really gone.
 */
@Injectable({ providedIn: 'root' })
export class RecordDelete {
  private api = inject(Api);
  private dialog = inject(Dialog);
  private flash = inject(Flash);
  private i18n = inject(I18n);
  private meta = inject(Meta);
  private off = inject(NotifyOff);
  private vetRetell = inject(VetRetell);
  private counts = inject(NavCounts);

  /**
   * True once deleted, false if cancelled; a refusal from the server
   * (e.g. a past appointment) is thrown for the caller to show.
   */
  async confirmAndDelete(table: string, id: string, label: string): Promise<boolean> {
    const url = `records/${table}/${encodeURIComponent(id)}`;
    // What else goes, and whether the owner may be told it is off: the
    // question waits for both anyway, so they are asked for together.
    const [also, offer, vet] = await Promise.all([
      this.api.get<{ counts: Record<string, number>; files: number }>(`${url}/delete-preview`, {}, true)
        .catch(() => ({ counts: {}, files: 0 })), // no preview: the question without the list
      this.off.offer(table, id, this.meta.table(table)?.notify?.about),
      // An appointment's vet who has it in their calendar [421]: the cancellation goes with the delete.
      table === 'appointments' ? this.vetRetell.cancelChoices(id) : Promise.resolve([]),
    ]);
    const parts = Object.entries(also.counts).map(([t, n]) => `${n} ${n === 1 ? this.meta.singular(t) : this.meta.tableLabel(t)}`);
    if (also.files) parts.push(also.files === 1 ? this.i18n.t('1 file') : this.i18n.t('%d files', also.files));
    const owner = this.off.choices(offer);
    const choices = [...owner, ...vet];
    const answer = await this.dialog.ask({
      // What it is and which one: «Delete the patient «Λούνα»?» — by name, never
      // by code (`describe()` reads the name column, and the name a row kept of a
      // record since deleted). A row with no name to go by is asked about without
      // one rather than by its ID, which says nothing to the clinic: the ID is the
      // app's own bookkeeping and is drawn nowhere a clinic reads.
      title: label
        ? this.i18n.t(`Delete the ${(this.meta.table(table)?.singular ?? table).toLowerCase()} «%s»?`, label)
        : this.i18n.t('Delete this record?'),
      details: parts,
      choices,
      choicesTitle: owner.length ? this.off.title() : undefined,
      confirm: this.i18n.t('Delete'),
      danger: true,
    });
    if (!answer.ok) return false;
    const channels = answer.picked.filter(c => !VET_CHOICES.includes(c));
    const r = await this.api.delete<{ message: string }>(url, {
      ...(channels.length ? { notify: channels.join(',') } : {}),
      ...(answer.picked.includes(VET_CANCEL) ? { vet: '1' } : {}),
    });
    this.flash.next(r.message);
    // Every table this went through: its dropdown choices are stale, and a
    // badge on the menu may have been counting one of the rows just deleted —
    // a pending ask or an open stay, or the owner or the pet whose asks and
    // stays went with them.
    for (const t of [table, ...Object.keys(also.counts)]) {
      this.meta.invalidate(t);
      this.counts.changed(t);
    }
    return true;
  }
}
