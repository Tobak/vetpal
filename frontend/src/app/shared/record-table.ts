import { Component, DestroyRef, ElementRef, HostListener, Injector, afterNextRender, computed, effect, inject, input, output, signal, untracked } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { Flash } from '../core/flash';
import { RecordDelete } from '../core/record-delete';
import { I18n, onLanguageChange } from '../core/i18n';
import { covered, editing } from '../core/key-nav';
import { ComputedMeta, FieldMeta, Meta } from '../core/meta';
import { CONFIRM_POLL_MS, pollWhileVisible } from '../core/poll';
import { InView, TopScroll } from './directives';
import { Icon } from './icons';
import { money } from './money';
import { repeatText } from './repeat-text';

type Row = Record<string, string | null>;

/** A column of the table: a field of the record, or one the browser works out. */
interface Column {
  name: string;
  f: FieldMeta;
  computed?: ComputedMeta;
  /** The column saying what is in the record now (the metadata's `occupant`). */
  occupant?: boolean;
}

/** The name a column of that kind is kept under, which no field can have. */
const OCCUPANT_COL = '@occupant';

/** What the keyboard can stand on inside a row: a link, or a button that is not refusing. */
const STOP = 'a[href], button:not([disabled])';

/**
 * What writes a computed column (Registry: a table's 'computed', by its 'kind').
 * One so far — a reminder's interval — and a second is a function and a line.
 */
const COMPUTED: Record<string, (row: Row, i18n: I18n) => string> = {
  repeat: repeatText,
};

/**
 * Where a «Related» link goes when those records are not read on a list at
 * all: a room's appointments are read on the **calendar**, which narrows to
 * one room (`?room=W001`) exactly as it narrows to one vet — so «Ραντεβού 57»
 * beside a room, or beside the vet whose week it is, opens that week rather
 * than a list of rows. Keyed «parent.child»; everything else goes to the
 * child's own list, filtered by the column that links it — an owner's animals,
 * a material's lots, a lot's uses, which are read as lists on purpose.
 */
const READ_AT: Record<string, { link: string; param: string }> = {
  'rooms.appointments': { link: '/calendar', param: 'room' },
  // A vet's appointments are read the same way a room's are: a day's work is a
  // calendar, not a list of rows — and it is the one way from a vet to their own
  // week, the card having no such button.
  'veterinarians.appointments': { link: '/calendar', param: 'vet' },
};

/**
 * Rows that can be turned into an appointment, and what the calendar needs to
 * open prefilled from one [206] — keyed by table, as READ_AT above is.
 *
 * Today that is an owner's appointment request and nothing else. The list is
 * where a clinic reads the ones it has not answered, so it is where giving one
 * an hour belongs; before this the only «book» was the dashboard's queue, and
 * a request opened from a list or the search box sent the clinic back there to
 * find the row again.
 *
 * `while` is what makes a row still bookable — an ask already answered has
 * nothing to book — and `patient` has to be filled, since a request keeps the
 * pet's **name** and not the link once the animal is deleted, and there is
 * then no animal left to book for.
 */
const BOOKS_AN_APPOINTMENT: Record<string, { day: string; patient: string; reason: string; while: [string, string] }> = {
  appointment_requests: {
    day: 'preferred_date', patient: 'patient_id', reason: 'reason', while: ['status', 'pending'],
  },
};

/** How many rows with a link still out one list watches at a time. */
const WATCH_MOST = 5;

/** Rows a request asks for when the header box loads the rest: the most `RecordService::list` gives. */
const ALL_AT_ONCE = 100;

interface Page {
  data: Row[];
  total: number;
  labels: Record<string, Record<string, string>>;
  counts: Record<string, Record<string, number>>;
  /** What is in each row **now**, by the row's id: the animals in a cage. */
  occupants: Record<string, string[]>;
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
  /** This table's own element: the rows the keyboard stands in are read off it. */
  private host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  /** For `afterNextRender` outside the constructor: where the keyboard lands after a row has gone. */
  private injector = inject(Injector);
  /**
   * Where the keyboard is to land once the row it is standing in has gone
   * [280]: its place in the table and the column the hand was in, written by
   * the press that asked for the delete (`deleteOnKey`) and read by `remove`.
   * Null for a delete asked for with the mouse, which moved no focus of ours.
   */
  private landAfter: { row: number; cell: number } | null = null;

  readonly table = input.required<string>();
  /** Fixed filters, e.g. {patient_id: 'P001'}; their columns are hidden. */
  readonly filters = input<Record<string, string>>({});
  /**
   * The days the list is narrowed to, where the table is read by a date
   * (Registry `order` on a date column): either bound on its own is a
   * half-open period, and both empty is no period at all. It narrows the same
   * rows rather than changing which records are being listed, so it behaves
   * like a search — the rows on screen stay until the new ones replace them.
   */
  readonly period = input<{ from: string | null; to: string | null }>({ from: null, to: null });
  readonly q = input('');
  readonly sort = input<SortState | null>(null);
  readonly sortable = input(true);
  readonly lazy = input(true);
  /**
   * **Nothing of this list's loading is drawn** [293]: no loading screen over
   * the page for its first rows and no mark over its own head. For a list in a
   * part of a card, where the part itself is what says it is coming — it stays
   * shut until its rows are here (`shared/section.ts`) — and a spinner in the
   * middle of the page while a headline waits is the same news told twice.
   */
  readonly quiet = input(false);
  /**
   * **A box on every row, to delete several at once**: a list page's own
   * table, not a card's child list, where a few rows of one record are
   * deleted one at a time. Only a row the table lets go of has a box
   * (`meta.canDelete`), and the selection is of rows on screen: a new search,
   * sort or period starts it again.
   */
  readonly selectable = input(false);
  readonly sortChange = output<SortState>();
  readonly totalChange = output<{ shown: number; total: number }>();
  /**
   * A row of this list is gone, by its code. The list looks after itself (the
   * row leaves, the total follows), so this is for whatever **else** on the
   * page was drawn out of the same rows and cannot know — a card beside the
   * list rather than the list itself. `totalChange` is no answer for that: it
   * is emitted by every read as well, so it says how many there are and never
   * that one was deleted.
   */
  readonly deleted = output<string>();

  protected rows = signal<Row[]>([]);
  protected total = signal(0);
  protected labels = signal<Page['labels']>({});
  protected counts = signal<Page['counts']>({});
  protected occupants = signal<Page['occupants']>({});
  protected loading = signal(false);
  /**
   * Whether what is loading is **another page** of rows rather than another
   * question about them [293]. A search, a sort or a period is a question
   * whose answer replaces what is on screen, and it says so over the list's
   * head; the next batch adds to the end of a list the reader is already
   * reading, and the «Load more» button under it is already saying «Loading…»
   * where they are looking. Two spinning arrows in the corner for every batch
   * a long list scrolls through is furniture.
   */
  protected appending = signal(false);
  protected loadFailed = signal(false);
  protected errors = signal<string[]>([]);
  /** The rows ticked for a mass delete, by code. */
  protected picked = signal<ReadonlySet<string>>(new Set());
  /** A mass delete under way: the bar's buttons wait for it. */
  protected deletingMany = signal(false);
  /** The rows on screen that may be ticked: the ones the table lets go of. */
  protected pickable = computed(() => this.rows().filter(r => this.meta.canDelete(this.table(), r)).map(r => this.id(r)));
  /**
   * Every record the list matches is ticked [463]: not merely the rows loaded
   * so far, so a list with more still to come is never «all» yet.
   */
  protected allPicked = computed(() => {
    const ids = this.pickable();
    return !(this.lazy() && this.hasMore()) && ids.length > 0 && ids.every(id => this.picked().has(id));
  });
  /** The record whose confirmation link is going out, so the icons wait for it rather than pile up. */
  protected resending = signal('');
  private generation = 0;
  /** Set once the list has left the page: an answer arriving after that has nobody to tell. */
  private gone = false;

  protected m = computed(() => this.meta.table(this.table())!);
  /**
   * The columns drawn: the table's fields, less the ones a filter already fixes
   * and the ones the metadata keeps off a list — and less the **code**, which a
   * list has never been the place for (SKILLS §4: records are shown by name).
   * The name column is the link to the card, the pencil opens it too, and the
   * code is still found by the search box, which reads every field and not only
   * the columns. A table named by its own code (a use of a material) draws no
   * code column either: nameCol() hands the link to the material instead.
   * A computed column (a reminder's interval) follows the field it names, and
   * the column saying what is in the record **now** (the metadata's
   * `occupant`: the animals in a cage) follows the **name**, because «who is
   * in it» is a question about the thing the name has just said.
   *
   * **And the name is the first column of every list** [283], wherever its
   * field happens to sit in the table. The lists of *things* always opened on
   * it, a name being the first field of those tables, but the lists of
   * **events** opened on the pet and said what the row was second — «Λούνα,
   * 17/11 09:26» — so the one cell that opens the record was never in the same
   * place twice, and the column a reader's eye starts at led away from the list
   * it was reading and onto the animal's card. The two companions above travel
   * with it, being about it and not about the place it stood in.
   */
  protected columns = computed<Column[]>(() => {
    const m = this.m();
    const extra = Object.entries(m.computed ?? {});
    const name0 = this.nameCol();
    const head: Column[] = [];
    const rest: Column[] = [];
    for (const [name, f] of Object.entries(m.fields)) {
      if (this.pinned(name) || this.ruledOut(f) || f.list === false || name === m.pk) {
        continue;
      }
      const into = name === name0 ? head : rest;
      into.push({ name, f });
      if (m.occupant && name === name0) {
        into.push({ name: OCCUPANT_COL, f: { type: 'text' }, occupant: true });
      }
      for (const [key, c] of extra.filter(([, c]) => c.after === name)) {
        into.push({ name: key, f: { type: 'text' }, computed: c });
      }
    }
    const out = [...head, ...rest];
    // One whose field is hidden or filtered away still has its say, at the end.
    for (const [key, c] of extra.filter(([, c]) => !out.some(col => col.computed === c))) {
      out.push({ name: key, f: { type: 'text' }, computed: c });
    }
    // …and so does that column, where the name it belongs beside is the one a
    // filter has pinned (a cage's own list of cages, were there ever one).
    if (m.occupant && !out.some(c => c.occupant)) {
      out.push({ name: OCCUPANT_COL, f: { type: 'text' }, occupant: true });
    }

    return out;
  });
  /**
   * Whether a filter has pinned this column to **one** value, which is the
   * whole reason a filtered column is not drawn: every row of the list says
   * the same thing there, and the chip above the list says it once. A filter
   * naming **several** codes pins nothing — a queue's lower half is asked for
   * every status but «pending» (pages/list-page.ts) — so the column stays,
   * which of them a row is being the first thing it has to say.
   */
  private pinned(column: string): boolean {
    const value = this.filters()[column];

    return value !== undefined && !value.includes(',');
  }

  /**
   * Whether a filter has pinned the column a field depends on (Registry
   * `only_if`) to a value the field is never filled for — a stay's
   * «Discharged» on the ward's animals still in hospital, in both of the
   * upper sections of its list. Every row would have it empty, so the column
   * is not drawn at all.
   */
  private ruledOut(f: { only_if?: Record<string, string | string[]> }): boolean {
    return Object.entries(f.only_if ?? {}).some(([column, allowed]) => {
      const value = this.filters()[column];

      return value !== undefined && this.pinned(column) && ![allowed].flat().includes(value);
    });
  }

  /**
   * The «Related» links per row: the children the table says are worth the jump
   * (all of them by default, none for `false`, exactly those it names for a
   * list) — and each to where those records are really read, which for a room's
   * and a vet's appointments is the calendar and not a list (READ_AT).
   */
  protected children = computed(() => {
    const related = this.m().related ?? true;
    if (related === false) return [];
    const shown = Array.isArray(related) ? related : null;

    return Object.entries(this.m().children)
      .filter(([table]) => !shown || shown.includes(table))
      .map(([table, fk]) => {
        const at = READ_AT[`${this.table()}.${table}`];
        return { table, fk: at?.param ?? fk, link: at?.link ?? `/records/${table}` };
      });
  });
  /**
   * What the list is sorted by: what the page asks for, else the table's own
   * order (Registry 'order') — by name, or newest first — since the code column
   * that used to explain the order is no longer drawn. A child list on a card
   * keeps what it always had: its records newest first, by code.
   */
  protected activeSort = computed<SortState>(() => {
    if (this.sort()) return this.sort()!;
    const [column, dir] = this.m().order ?? [this.m().pk, 'asc'];

    return this.sortable() ? { sort: column, dir } : { sort: this.m().pk, dir: 'desc' };
  });
  protected hasMore = computed(() => this.rows().length < this.total());
  /**
   * Whether an empty list is empty because the **table** is, and so is worth
   * offering the way to start it — the «+ Νέα εγγραφή» button, on its own where
   * the rows would be. Narrowed by a search or a filter it is not: a button
   * offering to start a table that has records in it answers a question nobody
   * asked, so that case keeps the bare «No records.». A card's child list keeps
   * it too — it has its own «+ Add» in the headline beside it.
   */
  protected nothingYet = computed(() => this.sortable() && !this.q() && !Object.keys(this.filters()).length);

  /** What is being listed; a string, so equal queries (even from new objects) don't reload. */
  private queryKey = computed(() => JSON.stringify([this.table(), this.filters(), this.period(), this.q(), this.activeSort()]));
  /** Which records (table + filters) the rows shown belong to. */
  private dataKey = computed(() => JSON.stringify([this.table(), this.filters()]));
  private shownKey = signal<string | null>(null);
  /**
   * The table (with its column titles) is shown only once rows for the
   * current table and filters have arrived. A new sort or search keeps the
   * current rows on screen until the new ones replace them in one go.
   */
  protected ready = computed(() => this.shownKey() === this.dataKey());

  /** The field whose address the owner confirms (Registry `confirm`), where the table has one. */
  private confirmField = computed(() => Object.entries(this.m().fields).find(([, f]) => f.confirm)?.[0] ?? null);
  /**
   * The rows worth asking about: an address the owner hasn't confirmed **and**
   * a link still out for that very address. So a file of five hundred imported
   * owners — unconfirmed, no link ever sent (RecordSaved::$bulk) — is not
   * watched at all: what is watched is what we are waiting for. Capped, this
   * being a courtesy and not a promise; the rest turn on the next read of the
   * list, as they always did.
   */
  private watched = computed<string[]>(() => {
    const field = this.confirmField();
    if (!field) return [];

    return this.rows()
      .filter(row => this.meta.unconfirmed(this.table(), field, row) && row[`${field}_token_for`] === row[field])
      .slice(0, WATCH_MOST)
      .map(row => this.id(row));
  });

  constructor() {
    // A list taken off the page mid-fetch (a card's child lists, as the card
    // moves to another record) must not emit what the fetch brought: Angular
    // warns (NG0953) of an output emitted from a destroyed component. A new
    // generation makes every answer still on its way a stale one.
    inject(DestroyRef).onDestroy(() => {
      this.gone = true;
      this.generation++;
    });
    // Reload from the first page whenever the table, filters, search or sort change.
    effect(() => {
      this.queryKey();
      untracked(() => this.reload());
    });
    // Nearly everything a list draws is translated in the browser — the column
    // titles, the enum pills, «Σχετικά» — so a change of language follows by
    // itself. One thing does not: a `described` table's display column is said
    // by the **server**, in the language of whoever asked, out of what the row
    // still links to (the books' entries: «Επίσκεψη 2026-11-03 — Λούνα»,
    // «Appointment …», «Appuntamento …»). Those rows are the other language's
    // answer and have to be asked for again, or an English reader goes on
    // reading Greek until the page is loaded over. The same shape as the open
    // card's and the dropdown caches' (core/meta.ts, pages/edit-page.ts), and
    // in the background, since the rows are on screen: a list already drawn is
    // never covered by the loading screen. The same holds for a **link** to a
    // table that keeps an English name — a patient's species and breed are
    // «Dog · Labrador» to an English reader and «Σκύλος · Λαμπραντόρ» to a
    // Greek one, both said by the server (Registry::nameSql).
    onLanguageChange(() => {
      const m = this.meta.table(this.table());
      if (m?.described || Object.values(m?.fields ?? {}).some(f => f.ref && this.meta.table(f.ref)?.display_en)) {
        this.reload();
      }
    });
    this.watchConfirmation();
  }

  /**
   * While the list shows an address whose link is still out, ask now and then
   * whether the owner has answered it, and flip the mark the moment they do.
   * The owner's own card does exactly this; the list needs it for the reason it
   * was given the «Send the link again» button — a clinic working down its
   * owners is looking at the list and not at one card, and the mark beside the
   * address was then the one thing left saying something no longer true.
   *
   * A list with nothing outstanding on it asks nothing at all, which is every
   * list but the owners' and most of theirs.
   */
  private watchConfirmation(): void {
    pollWhileVisible(() => this.checkConfirmations(), CONFIRM_POLL_MS);
  }

  /**
   * One question per watched row, in the background (no loading screen, and
   * silent if it fails): the **row** is re-read and replaced where it stands,
   * never the list, so the sorting, the paging and every further page already
   * scrolled in are untouched — a re-read of the list could promise none of
   * that, `limit` being 100 while the rows shown may be more. The template
   * needs nothing: the mark, the resend button and the plain address are all
   * read off the row.
   */
  private async checkConfirmations(): Promise<void> {
    const ids = this.watched();
    if (!ids.length || this.loading() || document.visibilityState !== 'visible') return;
    const field = this.confirmField()!;
    const [table, gen] = [this.table(), this.generation];
    const answered: string[] = [];
    await Promise.all(ids.map(async id => {
      try {
        const r = await this.api.get<{ data: Row }>(`records/${table}/${encodeURIComponent(id)}`, {}, true);
        // The list may have moved on — another table, a new search — while the answer was coming.
        if (table !== this.table() || gen !== this.generation) return;
        if (this.meta.unconfirmed(table, field, r.data)) return; // still waiting
        this.rows.update(rows => rows.map(row => (this.id(row) === id ? { ...row, ...r.data } : row)));
        answered.push(this.describe(r.data));
      } catch {
        // A question nobody asked for: the list is still right, so it says nothing.
      }
    }));
    // The flash shows one message, so several answering at once are counted rather than named.
    if (answered.length === 1) {
      this.flash.next(this.i18n.t('%s has just confirmed their email address.', answered[0]));
    } else if (answered.length) {
      this.flash.next(this.i18n.t('%d owners have just confirmed their email address.', answered.length));
    }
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

  /**
   * `first`: the first page, replacing the rows; otherwise the next page, appended.
   * `limit`: how many rows to ask for, a page unless the header box wants the rest.
   */
  private async loadPage(gen: number, first: boolean, limit = this.meta.pageSize): Promise<void> {
    const key = this.dataKey();
    this.loading.set(true);
    this.appending.set(!first);
    this.loadFailed.set(false);
    // Which question this is. A **first** load of this table and these filters
    // draws nothing at all until the rows are here, so it keeps the loading
    // screen: that is what §4's rules are about, a page never seen half-drawn.
    // A search, a sort or another page of a list **already on screen** is a
    // second question about rows the reader is looking at, and the screen is
    // `position: absolute; inset: 0` over the whole page: it would cover those
    // rows and swallow a click on one of them for as long as it is up — every
    // 300 ms, letter by letter, while somebody searches. Those go in the
    // background, with a mark of their own over the table instead.
    const again = this.quiet() || !first || this.shownKey() === key;
    try {
      const { from, to } = this.period();
      const page = await this.api.get<Page>(`records/${this.table()}`, {
        ...this.filters(), ...(from ? { from } : {}), ...(to ? { to } : {}),
        q: this.q(), ...this.activeSort(), offset: first ? 0 : this.rows().length, limit,
      }, again);
      if (gen !== this.generation) return; // a newer reload started meanwhile
      if (first) {
        this.picked.set(new Set()); // another question about the list: what was ticked may not be in the answer
        this.rows.set(page.data);
        this.labels.set(page.labels);
        this.counts.set(page.counts);
        this.occupants.set(page.occupants ?? {});
      } else {
        this.rows.update(r => [...r, ...page.data]);
        this.labels.update(l => mergeDeep(l, page.labels));
        this.counts.update(c => mergeDeep(c, page.counts));
        this.occupants.update(o => ({ ...o, ...(page.occupants ?? {}) }));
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
      if (gen === this.generation) {
        this.loading.set(false);
        this.appending.set(false);
      }
    }
  }

  protected setSort(col: string, dir?: 'asc' | 'desc'): void {
    const current = this.activeSort();
    this.sortChange.emit({ sort: col, dir: dir ?? (current.sort === col && current.dir === 'asc' ? 'desc' : 'asc') });
  }

  /** A column's title: its field's, or a column of the metadata's own (translated here). */
  protected title(c: Column): string {
    if (c.occupant) return this.i18n.t(this.m().occupant!.label);

    return c.computed ? this.i18n.t(c.computed.label) : this.meta.fieldLabel(this.table(), c.name);
  }

  /**
   * What is in this row now, as the cell says it: the animals in the cage, one
   * after another where two kittens share one. A stay whose pet has been
   * deleted without leaving even its name is still an animal in a cage, so it
   * is said to be one rather than dropped — the cage would otherwise read free
   * while something is in it, which is the one thing this column must not do.
   */
  protected occupied(row: Row): string {
    return (this.occupants()[this.id(row)] ?? []).map(n => n || this.i18n.t('An animal')).join(', ');
  }

  /** What a cell says: a computed column is written from the row, the rest read off it. */
  protected text(row: Row, c: Column): string {
    return c.computed ? (COMPUTED[c.computed.kind]?.(row, this.i18n) ?? '') : this.cell(row, c.name, c.f);
  }

  /**
   * The name a row **kept** of a linked record that has since been deleted
   * (the Registry's `keeps_name`, in `patient_id` → `patient_name`): what a
   * charge was charged on, what an appointment was for. Empty while the link
   * itself is set — then the cell is the link, as always — so the two can
   * never both be shown, and empty for every column that keeps no name.
   */
  protected kept(row: Row, col: string): string {
    return row[col] == null ? (row[col.replace(/_id$/, '_name')] ?? '') : '';
  }

  /**
   * Whether this row can still be given an hour, and nothing more: the button
   * is drawn on the answer being true (BOOKS_AN_APPOINTMENT above).
   */
  protected bookable(row: Row): boolean {
    const how = BOOKS_AN_APPOINTMENT[this.table()];
    const [column, value] = how?.while ?? [];

    return !!how && row[column!] === value && !!row[how.patient];
  }

  /**
   * Give it an hour. There is **no second booking path**: it opens the
   * calendar on the day the row names, in the day view, with the pet and the
   * reason carried and the row's own code with them — and
   * `shared/quick-appointment.ts`, opened on the slot the clinic clicks, is
   * what saves the appointment and stamps the request. So the hour is chosen
   * where a clinic chooses hours, against the week it can actually see, and
   * this button is a way **in** to that and not a second way of doing it.
   */
  protected book(row: Row): void {
    const how = BOOKS_AN_APPOINTMENT[this.table()];
    if (!how || !this.bookable(row)) {
      return;
    }
    void this.router.navigate(['/calendar'], {
      queryParams: {
        week: (row[how.day] ?? '').slice(0, 10),
        view: 'day',
        request: this.id(row),
        patient_id: row[how.patient],
        reason: row[how.reason] || null,
      },
    });
  }

  protected cell(row: Row, col: string, f: FieldMeta): string {
    const v = row[col];
    if (v == null) return '';
    if (f.type === 'fk') return this.labels()[col]?.[v] ?? v;
    // A time reads to the minute: the seconds of an appointment are always 00.
    if (f.type === 'datetime') return v.slice(0, 16);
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
   * The column that names a record of this table, and so carries the link to
   * its card: the display one — or, for a record named by its own code (a use
   * of a material), the material, the code being drawn nowhere.
   */
  protected nameCol = computed(() => {
    const m = this.m();

    return m.display === m.pk && m.fields['product_id'] ? 'product_id' : m.display;
  });

  /**
   * A record as people know it, never its ID: the column that names it as
   * shown (a time without seconds), plus the patient when it belongs to one
   * («2026-10-20 — Λούνα»).
   */
  protected describe(row: Row): string {
    const m = this.m();
    const col = this.nameCol();
    // …and where the record that named this one has been deleted, the name it
    // kept of it, so the question is still «Να διαγραφεί …«Αμοξικιλλίνη»;» and
    // never the code of the row (`kept`).
    const name = this.cell(row, col, m.fields[col]) || this.kept(row, col); // a datetime already reads to the minute
    // The pet only where the record **belongs** to one, which is a link to it: on
    // the patients' own list `patient_id` is the pet's own code, and «Άρης — P019»
    // was the one place a message still said one out loud.
    const patient = col !== 'patient_id' && m.fields['patient_id']?.type === 'fk'
      ? this.cell(row, 'patient_id', m.fields['patient_id']) || this.kept(row, 'patient_id') : '';

    return patient ? `${name} — ${patient}` : name;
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

  protected togglePick(row: Row): void {
    const id = this.id(row);
    this.picked.update(set => {
      const next = new Set(set);
      if (!next.delete(id)) next.add(id);
      return next;
    });
  }

  protected clearPicked(): void {
    this.picked.set(new Set());
  }

  /**
   * The header's box: **every record the list matches** that may go, or none
   * [463]. Ticking it meant the rows loaded so far, so a clinic that had scrolled
   * two batches in ticked fifty and not the four hundred its search had found.
   * The rest are loaded first, `ALL_AT_ONCE` a request, and drawn: what is
   * ticked is always on screen, and the delete names rows the list has.
   */
  protected async togglePickAll(box: HTMLInputElement): Promise<void> {
    if (this.allPicked()) {
      this.picked.set(new Set());
      return;
    }
    const gen = this.generation;
    while (this.lazy() && this.hasMore() && !this.loadFailed() && gen === this.generation) {
      await this.loadPage(gen, false, ALL_AT_ONCE);
    }
    // A failed batch, or another search meanwhile: nothing is ticked rather
    // than only part of what the box promises.
    if (gen === this.generation && !this.loadFailed()) this.picked.set(new Set(this.pickable()));
    // The click ticked the box itself; where nothing came of it, the binding
    // has not changed and would leave the tick standing.
    box.checked = this.allPicked();
  }

  /**
   * Delete the ticked rows (core/record-delete.ts's `confirmAndDeleteMany`):
   * the ones that went leave the list, the ones refused stay ticked and are
   * said by name over it.
   */
  protected async removePicked(): Promise<void> {
    const items = this.rows().filter(r => this.picked().has(this.id(r)))
      .map(r => ({ id: this.id(r), label: this.describe(r) }));
    if (!items.length) return;
    this.errors.set([]);
    this.deletingMany.set(true);
    try {
      const result = await this.deleter.confirmAndDeleteMany(this.table(), items);
      if (!result || this.gone) return;
      const went = new Set(result.deleted);
      this.rows.update(r => r.filter(x => !went.has(this.id(x))));
      this.total.update(t => t - went.size);
      this.picked.update(set => new Set([...set].filter(id => !went.has(id))));
      this.totalChange.emit({ shown: this.rows().length, total: this.total() });
      for (const id of went) this.deleted.emit(id);
      this.errors.set(result.errors);
    } finally {
      this.deletingMany.set(false);
    }
  }

  /** Ask (naming it and what goes with it) and delete; the row leaves the list. */
  protected async remove(row: Row): Promise<void> {
    const id = this.id(row);
    // Where the keyboard is to land once this row has gone, set by the press
    // that asked (`deleteOnKey`) and read **here**, before the first `await`:
    // a click says nothing, and leaves the mouse's focus alone.
    const land = this.landAfter;
    this.landAfter = null;
    this.errors.set([]);
    try {
      if (!(await this.deleter.confirmAndDelete(this.table(), id, this.describe(row))) || this.gone) return;
      this.rows.update(r => r.filter(x => this.id(x) !== id));
      this.total.update(t => t - 1);
      this.totalChange.emit({ shown: this.rows().length, total: this.total() });
      this.deleted.emit(id);
      if (land) this.land(land);
    } catch (e) {
      this.errors.set(apiErrors(e));
    }
  }

  /**
   * **Delete deletes the row the keyboard is standing on** [314] — the key the
   * thing is named after, on a list where every line is a record. It is the
   * card's own key [310] asked of the other place a record is read from: a
   * clinic clearing a few rows out of a list had to reach for the mouse, or
   * open each card to use the key there.
   *
   * It presses that row's **own** bin (`.row-actions button.danger`, matched
   * `:not([disabled])`) rather than calling `remove()`, exactly as the card's
   * key presses the card's Delete button and Ctrl+Enter presses Save [303]:
   * the question is then the mouse's question — what goes with the record,
   * named, confirmed, and nothing happening at all until it is answered — and
   * a row that may not be deleted refuses the key exactly as its button
   * refuses a click, carrying the reason as its title.
   *
   * The listener is **this component's own** and not the document's, so a
   * press is answered by the table it was made in: a card draws several lists
   * and each hears only its own rows. That is also how the card itself stands
   * aside — `EditPage.deleteOnKey` is on the document and reads
   * `defaultPrevented`, so Delete on a child row deletes that row and not the
   * record the card is about: the innermost thing a key is about owns it.
   *
   * Everything a key must stand clear of is here, as on the card: nothing
   * drawn **over** the page (`covered()`, a dropdown's list, the open drawer),
   * and nothing a box is using — anything being typed into (`editing()`, the
   * one copy of that question) and a date field, where Delete is the date's
   * own [262].
   */
  @HostListener('keydown.delete', ['$event'])
  protected deleteOnKey(event: Event): void {
    const target = event.target as HTMLElement | null;
    if (covered() || document.querySelector('.combo-list, .sidebar-veil')) return;
    if (!target || editing(target) || target.closest('app-date-picker')) return;
    const row = target.closest('tr');
    const bin = row?.querySelector<HTMLButtonElement>('.row-actions button.danger:not([disabled])');
    if (!row?.parentElement || !bin) return;
    event.preventDefault();
    // **Nothing may take the focus away by vanishing** [280], and this press
    // removes the very line the keyboard is standing in: where it is to land
    // is written down before the question is asked — the line that takes this
    // one's place, in the column the hand was reading.
    this.landAfter = {
      row: [...row.parentElement.children].indexOf(row),
      cell: [...row.children].indexOf(target.closest('td') ?? row),
    };
    bin.click();
  }

  /**
   * The keyboard put back on the list a row has just left: the line now at
   * that place — the last one where the deleted row was the last — and in it
   * the same column, or its first stop where that column has nothing to stand
   * on (a date, an amount). Asked **after the render**, as every measuring of
   * a drawn page is (`shared/section.ts`, `core/fold.ts`): a frame earlier the
   * row is still in the table.
   */
  private land(where: { row: number; cell: number }): void {
    afterNextRender(() => {
      const rows = [...(this.host.querySelector('tbody')?.children ?? [])] as HTMLElement[];
      const row = rows[where.row] ?? rows.at(-1);
      const cell = row?.children[where.cell] as HTMLElement | undefined;
      (cell?.querySelector<HTMLElement>(STOP) ?? row?.querySelector<HTMLElement>(STOP))?.focus();
    }, { injector: this.injector });
  }
}

function mergeDeep<T extends Record<string, Record<string, unknown>>>(a: T, b: T): T {
  const out = { ...a } as Record<string, Record<string, unknown>>;
  for (const [k, v] of Object.entries(b ?? {})) {
    out[k] = { ...(out[k] ?? {}), ...v };
  }
  return out as T;
}
