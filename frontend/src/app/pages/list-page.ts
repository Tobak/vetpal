import { KeyValuePipe } from '@angular/common';
import { Component, computed, effect, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { I18n } from '../core/i18n';
import { Meta } from '../core/meta';
import { DatePicker } from '../shared/date-picker';
import { RecordTable, SortState } from '../shared/record-table';

/** A day out of the address, or nothing: only a real `Y-m-d` narrows a list. */
function day(value: string | null): string | null {
  return value && /^\d{4}-\d{2}-\d{2}$/.test(value) ? value : null;
}

/**
 * /records/:table — searchable, sortable list. Search, sort, filters
 * (e.g. ?patient_id=P001) and the period a list of events is narrowed to
 * (?from=&to=) all live in the URL, so back/forward and bookmarks work.
 */
@Component({
  selector: 'app-list-page',
  imports: [RecordTable, RouterLink, KeyValuePipe, DatePicker],
  templateUrl: './list-page.html',
})
export class ListPage {
  protected meta = inject(Meta);
  protected i18n = inject(I18n);
  private route = inject(ActivatedRoute);
  private router = inject(Router);

  private params = toSignal(this.route.paramMap, { requireSync: true });
  private query = toSignal(this.route.queryParamMap, { requireSync: true });

  protected table = computed(() => this.params().get('table') ?? '');
  protected m = computed(() => this.meta.table(this.table()));
  protected q = computed(() => this.query().get('q') ?? '');
  /**
   * «+ Νέος ιδιοκτήτης», not «+ Νέα εγγραφή»: the button names the record it
   * writes, which is the heading of the card it opens («New Owner», a key
   * every table already has — RegistryTest). Built with a template literal, as
   * core/record-delete.ts builds its dialog's title, so the test that reads
   * every translated string out of the source (SetLocaleTest, quoted literals
   * only) does not go looking for a key called «New ».
   */
  protected newLabel = computed(() => this.i18n.t(`New ${this.m()?.singular ?? ''}`));
  /**
   * What the list is narrowed to: a linked record by its ID, or one of an
   * enum's own codes — the same rule the server keeps (RecordService::listOptions),
   * so «only the ones still owed» is a question a list can be asked.
   */
  protected filters = computed(() => {
    const out: Record<string, string> = {};
    for (const [c, f] of Object.entries(this.m()?.fields ?? {})) {
      const v = this.query().get(c);
      if (!v) continue;
      if (f.type === 'fk' || (f.type === 'enum' && f.options?.[v])) out[c] = v;
    }
    return out;
  });
  /**
   * The column this list can be narrowed to a period by: its own order, when
   * that is a date (the server keeps the same rule, Registry::periodColumn).
   * Null for a list ordered by a name, which gets no date boxes at all.
   */
  protected periodColumn = computed(() => {
    const m = this.m();
    const column = m?.order?.[0];

    return column && ['date', 'datetime'].includes(m!.fields[column]?.type) ? column : null;
  });
  /** «Από … έως …», out of the URL like everything else a list is asked. */
  protected period = computed(() => (this.periodColumn()
    ? { from: day(this.query().get('from')), to: day(this.query().get('to')) }
    : { from: null, to: null }));
  protected sort = computed<SortState | null>(() => {
    const s = this.query().get('sort');
    return s && this.m()?.fields[s] ? { sort: s, dir: this.query().get('dir') === 'desc' ? 'desc' : 'asc' } : null;
  });
  /** Names of the filtered-on records, for the filter chips. */
  protected filterLabels = signal<Partial<Record<string, string>>>({});
  protected shown = signal<{ shown: number; total: number } | null>(null);
  protected searchText = signal('');
  private searchTimer?: ReturnType<typeof setTimeout>;

  constructor() {
    effect(() => {
      if (this.meta.tables() && Object.keys(this.meta.tables()).length && !this.m()) {
        this.router.navigate(['/']); // unknown table
      }
    });
    effect(() => this.searchText.set(this.q()));
    effect(() => {
      const filters = this.filters();
      const m = this.m();
      // The chip is words: an enum's own label, or a name the server writes in
      // the language it is asked in (the books' entries). So it is written
      // again when the flag changes, as everything else on the page is.
      this.i18n.lang();
      this.filterLabels.set({});
      for (const [c, value] of Object.entries(filters)) {
        const field = m!.fields[c];
        // An enum's label is already known; a linked record's name has to be fetched.
        if (!field.ref) {
          this.filterLabels.update(l => ({ ...l, [c]: this.meta.enumLabel(field, value) }));
          continue;
        }
        this.meta.optionsFor(field.ref).then(opts => {
          this.filterLabels.update(l => ({ ...l, [c]: opts.find(o => o.id === value)?.label ?? value }));
        });
      }
    });
  }

  protected onSearch(text: string): void {
    this.searchText.set(text);
    clearTimeout(this.searchTimer);
    this.searchTimer = setTimeout(() => this.navigate({ q: text.trim() || null }), 300);
  }

  protected onSort(s: SortState): void {
    this.navigate({ sort: s.sort, dir: s.dir });
  }

  /** One end of the period, into the address — emptied, it is simply dropped. */
  protected onPeriod(end: 'from' | 'to', value: string | null): void {
    this.navigate({ [end]: value || null });
  }

  protected newParams(): Record<string, string> {
    return { ...this.filters(), return: this.router.url };
  }

  private navigate(params: Record<string, string | null>): void {
    this.router.navigate([], { relativeTo: this.route, queryParams: params, queryParamsHandling: 'merge', replaceUrl: 'q' in params });
  }
}
