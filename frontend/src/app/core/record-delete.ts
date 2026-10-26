import { Injectable, inject } from '@angular/core';
import { Api } from './api';
import { Dialog } from './dialog';
import { Flash } from './flash';
import { I18n } from './i18n';
import { Meta } from './meta';

/**
 * Deleting a record, from a list row or its own card: ask in the app's
 * dialog — naming it, and listing what goes with it, since deletes cascade
 * (an owner's pets, their appointments, files…) — then delete and show the
 * server's reply.
 */
@Injectable({ providedIn: 'root' })
export class RecordDelete {
  private api = inject(Api);
  private dialog = inject(Dialog);
  private flash = inject(Flash);
  private i18n = inject(I18n);
  private meta = inject(Meta);

  /**
   * True once deleted, false if cancelled; a refusal from the server
   * (e.g. a past appointment) is thrown for the caller to show.
   */
  async confirmAndDelete(table: string, id: string, label: string): Promise<boolean> {
    const url = `records/${table}/${encodeURIComponent(id)}`;
    let also: { counts: Record<string, number>; files: number } = { counts: {}, files: 0 };
    try {
      also = await this.api.get(`${url}/delete-preview`, {}, true);
    } catch {
      // no preview: the question without the list
    }
    const parts = Object.entries(also.counts).map(([t, n]) => `${n} ${n === 1 ? this.meta.singular(t) : this.meta.tableLabel(t)}`);
    if (also.files) parts.push(also.files === 1 ? this.i18n.t('1 file') : this.i18n.t('%d files', also.files));
    const ok = await this.dialog.confirm({
      // What it is and which one: «Delete the patient «Λούνα»?»
      title: this.i18n.t(`Delete the ${(this.meta.table(table)?.singular ?? table).toLowerCase()} «%s»?`, label || id),
      details: parts,
      confirm: this.i18n.t('Delete'),
      danger: true,
    });
    if (!ok) return false;
    const r = await this.api.delete<{ message: string }>(url);
    this.flash.next(r.message);
    for (const t of [table, ...Object.keys(also.counts)]) this.meta.invalidate(t);
    return true;
  }
}
