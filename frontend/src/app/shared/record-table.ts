import { Component, computed, effect, inject, input, output, signal, untracked } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { Flash } from '../core/flash';
import { RecordDelete } from '../core/record-delete';
import { I18n } from '../core/i18n';
import { FieldMeta, Meta } from '../core/meta';
import { InView, TopScroll } from './directives';
import { Icon } from './icons';
import { money } from './money';

type Row = Record<string, string | null>;

/**
 * Where a «Related» link goes when those records are not read on a list at
 * all: a room's appointments are read on the **calendar**, which narrows to
 * one room (`?room=W001`) exactly as it narrows to one vet — so «Ραντεβού 57»
 * beside a room opens its week rather than a list of rows. Keyed
 * «parent.child»; everything else goes to the child's own list, filtered by
 * the column that links it (a patient's appointments among them, which are
 * read as a list on purpose).
 */
const READ_AT: Record<string, { link: string; param: string }> = {
  'rooms.appointments': { link: '/calendar', param: 'room' },
};

interface Page {
  data: Row[];
  total: number;
  labels: Record<string, Record<string, string>>;
  counts: Record<string, Record<string, number>>;
}

export interface SortState {
  sort: string;
  dir: 'asc' | 'desc';
}

/**
 * A table of records: sort arrows in the headers (when `sortable`), more rows
 * loaded as you scroll, linked records shown by name, related-record counts,
 * and edit / delete actions. Columns marked 'show' in the metadata are hidden
 * on small screens; text wraps to fit the page.
 */
@Component({
  selector: 'app-record-table',
  imports: [RouterLink, Icon, TopScroll, InView],
  templateUrl: './record-table.html',
})
export class RecordTable {
  protected meta = inject(Meta);
  protected i18n = inject(I18n);
  private api = inject(Api);
  private router = inject(Router);
  private deleter = inject(RecordDelete);
  private flash = inject(Flash);

  readonly table = input.required<string>();
  /** Fixed filters, e.g. {patient_id: 'P001'}; their columns are hidden. */
  readonly filters = input<Record<string, string>>({});
  readonly q = input('');
  readonly sort = input<SortState | null>(null);
  readonly sortable = input(true);
  readonly lazy = input(true);
  readonly sortChange = output<SortState>();
  readonly totalChange = output<{ shown: number; total: number }>();

  protected rows = signal<Row[]>([]);
  protected total = signal(0);
  protected labels = signal<Page['labels']>({});
  protected counts = signal<Page['counts']>({});
  protected loading = signal(false);
  protected loadFailed = signal(false);
  protected errors = signal<string[]>([]);
  /** The record whose confirmation link is going out, so the icons wait for it rather than pile up. */
  protected resending = signal('');
  private generation = 0;

  protected m = computed(() => this.meta.table(this.table())!);
  protected columns = computed(() =>
    Object.entries(this.m().fields).filter(([c, f]) => !(c in this.filters()) && f.list !== false).map(([name, f]) => ({ name, f })),
  );
  /** The «Related» links per row — none where the table says its list has no such column. */
  protected children = computed(() => (this.m().related === false
    ? [] : Object.entries(this.m().children).map(([table, fk]) => {
      const at = READ_AT[`${this.table()}.${table}`];
      return { table, fk: at?.param ?? fk, link: at?.link ?? `/records/${table}` };
    })));
  protected activeSort = computed<SortState>(() => this.sort() ?? { sort: this.m().pk, dir: this.sortable() ? 'asc' : 'desc' });
  protected hasMore = computed(() => this.rows().length < this.total());

  /** What is being listed; a string, so equal queries (even from new objects) don't reload. */
  private queryKey = computed(() => JSON.stringify([this.table(), this.filters(), this.q(), this.activeSort()]));
  /** Which records (table + filters) the rows shown belong to. */
  private dataKey = computed(() => JSON.stringify([this.table(), this.filters()]));
  private shownKey = signal<string | null>(null);
  /**
   * The table (with its column titles) is shown only once rows for the
   * current table and filters have arrived. A new sort or search keeps the
   * current rows on screen until the new ones replace them in one go.
   */
  protected ready = computed(() => this.shownKey() === this.dataKey());

  constructor() {
    // Reload from the first page whenever the table, filters, search or sort change.
    effect(() => {
      this.queryKey();
      untracked(() => this.reload());
    });
  }

  private async reload(): Promise<void> {
    const gen = ++this.generation;
    this.errors.set([]);
    await this.loadPage(gen, true);
  }

  protected loadMore(): void {
    if (this.loadFailed() && !this.rows().length && !this.loading()) {
      this.reload(); // the first page failed: retry from the start
    } else if (this.lazy() && this.hasMore() && !this.loading()) {
      this.loadPage(this.generation, false);
    }
  }

  /** `first`: the first page, replacing the rows; otherwise the next page, appended. */
  private async loadPage(gen: number, first: boolean): Promise<void> {
    const key = this.dataKey();
    this.loading.set(true);
    this.loadFailed.set(false);
    try {
      // The first page shows the loading screen; "load more" has its own button indicator.
      const page = await this.api.get<Page>(`records/${this.table()}`, {
        ...this.filters(), q: this.q(), ...this.activeSort(), offset: first ? 0 : this.rows().length, limit: this.meta.pageSize,
      }, !first);
      if (gen !== this.generation) return; // a newer reload started meanwhile
      if (first) {
        this.rows.set(page.data);
        this.labels.set(page.labels);
        this.counts.set(page.counts);
      } else {
        this.rows.update(r => [...r, ...page.data]);
        this.labels.update(l => mergeDeep(l, page.labels));
        this.counts.update(c => mergeDeep(c, page.counts));
      }
      this.total.set(page.total);
      this.shownKey.set(key);
      this.totalChange.emit({ shown: this.rows().length, total: page.total });
    } catch {
      if (gen !== this.generation) return;
      this.loadFailed.set(true);
      if (first) {
        this.rows.set([]);
        this.total.set(0);
        this.shownKey.set(key); // show the (empty) table with its retry button
      }
    } finally {
      if (gen === this.generation) this.loading.set(false);
    }
  }

  protected setSort(col: string, dir?: 'asc' | 'desc'): void {
    const current = this.activeSort();
    this.sortChange.emit({ sort: col, dir: dir ?? (current.sort === col && current.dir === 'asc' ? 'desc' : 'asc') });
  }

  protected cell(row: Row, col: string, f: FieldMeta): string {
    const v = row[col];
    if (v == null) return '';
    if (f.type === 'fk') return this.labels()[col]?.[v] ?? v;
    if (f.type === 'enum') {
      // A choice shown as something else in the list ("sterilized": its date, or "–" for No).
      const shows = f.list_shows?.[v];
      if (shows?.text) return shows.text;
      if (shows?.field && row[shows.field]) return row[shows.field]!;
      return this.meta.enumLabel(f, v);
    }
    // An amount of money reads as the language writes euro, the same way it
    // does on the reports and on VetPal's own bills — not as the bare 1250.00
    // the column holds.
    if (f.money) return money(Number(v), this.i18n.lang());

    return v;
  }

  /**
   * A record as people know it, never its ID: its display column as shown
   * (a time without seconds), or for a record named by its ID (a use of a
   * material) the material; plus the patient when it belongs to one
   * («2026-10-20 — Λούνα»).
   */
  private describe(row: Row): string {
    const m = this.m();
    const col = m.display === m.pk && m.fields['product_id'] ? 'product_id' : m.display;
    let name = this.cell(row, col, m.fields[col]);
    if (m.fields[col].type === 'datetime') name = name.slice(0, 16);
    const patient = col !== 'patient_id' && m.fields['patient_id'] ? this.cell(row, 'patient_id', m.fields['patient_id']) : '';
    return patient ? `${name} — ${patient}` : name || this.id(row);
  }

  protected id(row: Row): string {
    return row[this.m().pk] ?? '';
  }

  /** Query params for a link filtered by one column, e.g. {patient_id: 'P001'}. */
  protected param(key: string, value: string): Record<string, string> {
    return { [key]: value };
  }

  /** Where the edit form returns to: this page. */
  protected get returnUrl(): string {
    return this.router.url;
  }

  /**
   * Send the owner the link that confirms their address again, from the list
   * itself: the mark beside the address already says nothing is emailed to it,
   * and this is the action that mark was missing — a clinic working down its
   * owners had to open every card to press the same button. A fresh link, which
   * also stops the one before it (App\Services\OwnerEmailService).
   *
   * Said in the flash bar rather than above the table, both ways, because it is
   * the same action as the button on the owner's own card and should read the
   * same wherever it is done — and because the row the icon belongs to may well
   * have been scrolled past by the time the answer comes.
   *
   * The address to confirm is the Registry's business (`confirm` on a field),
   * but the route is the owners' own, as it is on the card: they are the only
   * table with one, which is also the only table with such a field, so the icon
   * is drawn exactly where it can act.
   */
  protected async resendConfirmation(row: Row): Promise<void> {
    if (this.resending()) return;
    const id = this.id(row);
    this.resending.set(id);
    try {
      const r = await this.api.post<{ message: string }>(`owners/${encodeURIComponent(id)}/email-confirmation`);
      this.flash.next(r.message);
    } catch (e) {
      this.flash.next(apiErrors(e)[0], 'danger');
    } finally {
      this.resending.set('');
    }
  }

  /** Ask (naming it and what goes with it) and delete; the row leaves the list. */
  protected async remove(row: Row): Promise<void> {
    const id = this.id(row);
    this.errors.set([]);
    try {
      if (!(await this.deleter.confirmAndDelete(this.table(), id, this.describe(row)))) return;
      this.rows.update(r => r.filter(x => this.id(x) !== id));
      this.total.update(t => t - 1);
      this.totalChange.emit({ shown: this.rows().length, total: this.total() });
    } catch (e) {
      this.errors.set(apiErrors(e));
    }
  }
}

function mergeDeep<T extends Record<string, Record<string, unknown>>>(a: T, b: T): T {
  const out = { ...a } as Record<string, Record<string, unknown>>;
  for (const [k, v] of Object.entries(b ?? {})) {
    out[k] = { ...(out[k] ?? {}), ...v };
  }
  return out as T;
}
