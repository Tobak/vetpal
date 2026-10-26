import { KeyValuePipe } from '@angular/common';
import { Component, computed, effect, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { I18n } from '../core/i18n';
import { Meta } from '../core/meta';
import { RecordTable, SortState } from '../shared/record-table';

/**
 * /records/:table — searchable, sortable list. Search, sort and filters
 * (e.g. ?patient_id=P001) live in the URL, so back/forward and bookmarks work.
 */
@Component({
  selector: 'app-list-page',
  imports: [RecordTable, RouterLink, KeyValuePipe],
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
  protected filters = computed(() => {
    const out: Record<string, string> = {};
    for (const [c, f] of Object.entries(this.m()?.fields ?? {})) {
      const v = this.query().get(c);
      if (f.type === 'fk' && v) out[c] = v;
    }
    return out;
  });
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
      this.filterLabels.set({});
      for (const [c, id] of Object.entries(filters)) {
        this.meta.optionsFor(m!.fields[c].ref!).then(opts => {
          this.filterLabels.update(l => ({ ...l, [c]: opts.find(o => o.id === id)?.label ?? id }));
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

  protected newParams(): Record<string, string> {
    return { ...this.filters(), return: this.router.url };
  }

  private navigate(params: Record<string, string | null>): void {
    this.router.navigate([], { relativeTo: this.route, queryParams: params, queryParamsHandling: 'merge', replaceUrl: 'q' in params });
  }
}
