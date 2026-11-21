import { KeyValuePipe } from '@angular/common';
import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { I18n } from '../core/i18n';
import { Meta } from '../core/meta';
import { samePage } from '../core/same-page';
import { BarcodeCamera } from '../shared/barcode-camera';
import { DatePicker } from '../shared/date-picker';
import type { Pack } from '../shared/pack-scan';
import { RecordTable, SortState } from '../shared/record-table';

/** The lists a pack's barcode is a way to search: a material by its GTIN, a batch by its lot. */
const SCANNED = ['products', 'stock_batches'];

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
  imports: [RecordTable, RouterLink, KeyValuePipe, DatePicker, BarcodeCamera],
  templateUrl: './list-page.html',
})
export class ListPage {
  protected meta = inject(Meta);
  protected i18n = inject(I18n);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private api = inject(Api);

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
  /**
   * The list is **in two** where the table says so (Registry `queue`): the
   * rows still waiting above, everything else below. A request from an owner
   * is the one record somebody outside the clinic writes, so its list is a
   * work queue and a record of what was done with it at once, and the two are
   * read differently.
   *
   * Null for every other table — and null as well while the reader has asked
   * for one value of that very column («only the declined ones», a filter
   * chip or a link from somewhere else): they have narrowed the list to one
   * half themselves, and splitting it again would draw an empty queue over
   * what they asked for. Null, too, where the column has no other code to
   * put in the second list, which would otherwise be a filter naming nothing
   * and so no filter at all.
   */
  protected queue = computed(() => {
    const q = this.m()?.queue;

    return q && !(q.column in this.filters()) && this.restCodes().length ? q : null;
  });
  /** The codes of the lower list: every choice of that column but the queue's own. */
  private restCodes = computed(() => {
    const q = this.m()?.queue;

    return Object.keys((q && this.m()?.fields[q.column]?.options) || {}).filter(code => code !== q!.value);
  });
  /** The upper list: the one code the queue keeps above, on top of whatever the URL asks. */
  protected queueFilters = computed(() => ({
    ...this.filters(), [this.queue()!.column]: this.queue()!.value, ...(this.queue()!.overdue ? { overdue: '0' } : {}),
  }));
  /**
   * The upper half's overdue rows, a section of their own under it where the
   * queue names a due day (Registry `queue.overdue` — a stay past its
   * «Expected out»): the server reads `overdue=1` as that day before today.
   */
  protected overdueFilters = computed(() => ({
    ...this.filters(), [this.queue()!.column]: this.queue()!.value, overdue: '1',
  }));
  /**
   * The lower one: all the other codes as a single filter naming several,
   * which the server takes as one (RecordService::listOptions). The status
   * column stays a **column** here, unlike a filter that pins one value —
   * three of them are in this list and which a row is is the first thing it
   * has to say (shared/record-table.ts reads that off the comma).
   */
  protected restFilters = computed(() => ({ ...this.filters(), [this.queue()!.column]: this.restCodes().join(',') }));
  protected sort = computed<SortState | null>(() => {
    const s = this.query().get('sort');
    return s && this.m()?.fields[s] ? { sort: s, dir: this.query().get('dir') === 'desc' ? 'desc' : 'asc' } : null;
  });
  /**
   * What the lower list is read by while the URL asks for no sort: its table's
   * order column, **newest first**. The upper half keeps the table's own order,
   * which is how that list wants to be read as work — the asks soonest first,
   * the ward's animals by their admission — and the lower half is not work but
   * what happened, which every other list in the app reads newest first.
   *
   * It was the order **reversed** until the ward was drawn in two [282], which
   * is the same thing for a queue ordered the other way (the requests, soonest
   * first) and the wrong way round for one ordered as the rest of the app is:
   * the stays that had ended would have come up oldest first, a ward's list
   * opening on an animal discharged two years ago. The column is a date in
   * both — a queue is a list of things with a day to them — so «newest first»
   * is a question that can be asked of it. Asked for a sort, both halves take
   * it: the arrows live in the URL, and two lists of the same records
   * disagreeing about their order would be the page arguing with itself.
   */
  protected restSort = computed<SortState | null>(() => {
    const order = this.m()?.order;

    return this.sort() ?? (order ? { sort: order[0], dir: 'desc' } : null);
  });
  /** Names of the filtered-on records, for the filter chips. */
  protected filterLabels = signal<Partial<Record<string, string>>>({});
  protected shown = signal<{ shown: number; total: number } | null>(null);
  /** The same for the lower list, where there is one. */
  protected restShown = signal<{ shown: number; total: number } | null>(null);
  /** And for the overdue section, where the queue has one. */
  protected overdueShown = signal<{ shown: number; total: number } | null>(null);
  /**
   * What the heading counts: the list, or **both halves together** where it is
   * in two — the figure beside the page's title is about the records the page
   * is showing, however many tables it draws them in. Nothing until both have
   * answered, rather than half a number.
   */
  protected counted = computed(() => {
    const [queue, rest] = [this.shown(), this.restShown()];
    if (!this.queue()) {
      return queue;
    }
    const late = this.queue()!.overdue ? this.overdueShown() : { shown: 0, total: 0 };

    return queue && rest && late
      ? { shown: queue.shown + rest.shown + late.shown, total: queue.total + rest.total + late.total }
      : null;
  });
  protected searchText = signal('');
  private searchTimer?: ReturnType<typeof setTimeout>;
  /** Whether this list's search has the camera beside it. */
  protected scans = computed(() => SCANNED.includes(this.table()));
  /** Why a pack the camera read searched for nothing. */
  protected scanSaid = signal<string | null>(null);

  constructor() {
    effect(() => {
      if (this.meta.tables() && Object.keys(this.meta.tables()).length && !this.m()) {
        this.router.navigate(['/']); // unknown table
      }
    });
    effect(() => this.searchText.set(this.q()));
    // Another table: the figures beside the headings belong to the list being
    // left, so they go before the new one's tables have answered — the one
    // beside the title is the two halves added up and would otherwise be a
    // sum of two different lists for as long as the first request takes.
    effect(() => {
      this.table();
      untracked(() => {
        this.shown.set(null);
        this.restShown.set(null);
        this.overdueShown.set(null);
        this.scanSaid.set(null);
      });
    });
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

  /**
   * What the camera read, asked of the server as a scanned pack is
   * (`GET /api/stock/scan`, the GS1 reading of a plain barcode or a 2D code),
   * and searched for at once:
   *
   * - the materials by the **name** of the one carrying that barcode — the
   *   barcode is no list column, and the list searches what it draws [153];
   * - the batches by the **lot** the 2D code carries — or by the code itself,
   *   where it is no pack's code at all: a lot printed as a barcode of its own
   *   is only its letters.
   *
   * A barcode no material has, or a plain one with no lot in it, says so under
   * the box and leaves the search as it was.
   */
  protected async onScan(code: string): Promise<void> {
    this.scanSaid.set(null);
    const lots = this.table() === 'stock_batches';
    let pack: Pack;
    try {
      pack = await this.api.get<Pack>('stock/scan', { code: code.trim() }, true);
    } catch (e) {
      if (lots && code.trim()) {
        this.searchFor(code.trim());
      } else {
        this.scanSaid.set(apiErrors(e).map(m => this.i18n.t(m)).join(' '));
      }
      return;
    }
    if (lots) {
      if (pack.lot) this.searchFor(pack.lot);
      else this.scanSaid.set(this.i18n.t('This barcode carries no lot number.'));
    } else if (pack.product) {
      this.searchFor(pack.product.name);
    } else {
      this.scanSaid.set(this.i18n.t('No material has the barcode %s yet.', pack.gtin.replace(/^0+(?=\d{13})/, '')));
    }
  }

  /** A search written into the box and the address at once: a scan is not typing, so there is nothing to wait for. */
  private searchFor(text: string): void {
    clearTimeout(this.searchTimer);
    this.searchText.set(text);
    this.navigate({ q: text });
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

  /**
   * The search, the sort and the period: how this list is being read, written
   * into its address and not onto the history [292] (`core/same-page.ts`). The
   * search had its own reason for that from the start — a letter at a time is
   * not a trail — and the sort and the days are the same thing said slower:
   * Back from a list sorted and narrowed is the card or the menu it was opened
   * from, not the sort before this one.
   */
  private navigate(params: Record<string, string | null>): void {
    samePage(this.router, this.route, params);
  }
}
