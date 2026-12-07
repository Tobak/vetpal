import { Injectable, inject } from '@angular/core';
import { Api, apiErrors } from './api';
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

  /**
   * **Several rows at once**, from a list's ticked boxes: one question naming
   * them and adding up everything that goes with them, then each deleted by
   * its own `DELETE` — the very route a single delete takes, so every rule the
   * server has (a past appointment, an animal in hospital, the first room) is
   * asked of each row, and a refused one is said by name while the rest go.
   *
   * Nobody is told anything: the single delete's «tell the owner» and the
   * vet's cancellation are a question about **one** appointment, and the
   * dialog says so where the table has them, so a clinic that wants a message
   * sent deletes that one by itself.
   *
   * Answers which went and what was refused; nothing at all when cancelled.
   */
  async confirmAndDeleteMany(table: string, items: { id: string; label: string }[]):
    Promise<{ deleted: string[]; errors: string[] } | null> {
    const url = (id: string) => `records/${table}/${encodeURIComponent(id)}`;
    // What goes with them, added up — asked a few at a time, so a long
    // selection is not a burst of requests at once.
    const counts: Record<string, number> = {};
    let files = 0;
    for (let i = 0; i < items.length; i += PREVIEW_AT_ONCE) {
      const previews = await Promise.all(items.slice(i, i + PREVIEW_AT_ONCE).map(it =>
        this.api.get<{ counts: Record<string, number>; files: number }>(`${url(it.id)}/delete-preview`, {}, true)
          .catch(() => ({ counts: {}, files: 0 }))));
      for (const p of previews) {
        for (const [t, n] of Object.entries(p.counts)) counts[t] = (counts[t] ?? 0) + n;
        files += p.files;
      }
    }
    const parts = Object.entries(counts).map(([t, n]) => `${n} ${n === 1 ? this.meta.singular(t) : this.meta.tableLabel(t)}`);
    if (files) parts.push(files === 1 ? this.i18n.t('1 file') : this.i18n.t('%d files', files));

    const named = items.map(it => it.label).filter(Boolean);
    let message = named.slice(0, NAMED_MOST).join(', ');
    if (named.length > NAMED_MOST) message += ' ' + this.i18n.t('and %d more', named.length - NAMED_MOST);
    if (this.meta.table(table)?.notify || table === 'appointments') {
      message += (message ? '\n' : '') + this.i18n.t('Nobody is told. To tell an owner or a vet, delete that one on its own.');
    }
    const ok = await this.dialog.confirm({
      title: this.i18n.t('Delete %d records from «%s»?', items.length, this.meta.tableLabel(table)),
      message: message || undefined,
      details: parts,
      confirm: this.i18n.t('Delete'),
      danger: true,
    });
    if (!ok) return null;

    const deleted: string[] = [];
    const errors: string[] = [];
    // One after another: a cascade from one row may take another of the
    // selection with it (an owner and their pet), which is then simply gone.
    for (const it of items) {
      try {
        await this.api.delete(url(it.id));
        deleted.push(it.id);
      } catch (e) {
        if ((e as { status?: number })?.status === 404) {
          deleted.push(it.id); // went with an earlier one
        } else {
          errors.push(`${it.label || this.meta.singular(table)}: ${apiErrors(e)[0] ?? ''}`);
        }
      }
    }
    if (deleted.length) this.flash.next(this.i18n.t('%d deleted.', deleted.length));
    for (const t of [table, ...Object.keys(counts)]) {
      this.meta.invalidate(t);
      this.counts.changed(t);
    }

    return { deleted, errors };
  }
}

/** How many delete previews a mass delete asks for at once. */
const PREVIEW_AT_ONCE = 6;

/** How many of the selected rows the question names before «and N more». */
const NAMED_MOST = 8;
