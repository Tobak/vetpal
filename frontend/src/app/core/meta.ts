import { Injectable, effect, inject, signal } from '@angular/core';
import { ResolveFn } from '@angular/router';
import { Api } from './api';
import { I18n } from './i18n';

export type FieldType = 'text' | 'textarea' | 'email' | 'date' | 'datetime' | 'enum' | 'fk' | 'integer' | 'decimal' | 'phone' | 'vat';

/** Mirrors App\Support\Registry on the backend (see its doc comment). */
export interface FieldMeta {
  type: FieldType;
  required?: boolean;
  /** Decided by another field: while `by` holds `when`, this one is `value` and can't be changed. */
  forced?: { by: string; when: string; value: string };
  ref?: string;
  options?: Record<string, string>;
  label?: string;
  depends?: string;
  show?: 'md' | 'lg' | 'xl';
  show_parent?: string;
  /** fk: show the chosen record itself under the field — a link to it and its own contact details. */
  show_contact?: boolean;
  /** datetime: times offered — [from, to] hours and minutes between choices. */
  hours?: [number, number];
  step?: number;
  /** datetime: must be later than this other field (an appointment's end after its start). */
  after?: string;
  /** enum: the only options allowed while the `when` time is still ahead. */
  future?: { when: string; options: string[] };
  /**
   * fk: left empty, the server takes the table's first record — an
   * appointment's room, every clinic having one. A new record's form shows
   * which it will be (edit-page), so the box is never just blank.
   */
  default_first?: boolean;
  /** integer, decimal: allowed range, and the value when left empty (an enum's default is its code). */
  min?: number;
  max?: number;
  default?: number | string;
  /** decimal: digits after the point. */
  decimals?: number;
  /** decimal: an amount of money, so a list shows it as the language writes euro (see shared/money.ts). */
  money?: boolean;
  /** A note under the field, in English (translated). */
  hint?: string;
  /** The form puts it under this folding headline (English, translated) instead of the fields a card always shows. */
  section?: string;
  /** date: can't be earlier than this other date field (sterilized after birth). */
  not_before?: string;
  /** false: in the form only, not a column of the list. */
  list?: boolean;
  /** true: its column is never broken across lines, so it is as wide as the value (a microchip). */
  nowrap?: boolean;
  /**
   * true: the clinic reads it and cannot type into it — the card draws the
   * value where the box would be, and the server takes the field out of every
   * save (an entry's paid amount and status, which a payment alone moves).
   */
  readonly?: boolean;
  /** enum: what the list column shows per choice — another field of the row (its value, else the label) or a fixed text. */
  list_shows?: Record<string, { field?: string; text?: string }>;
  /** Only while another field has this value, or one of these ({sterilized: 'yes'}); the server empties it otherwise. */
  only_if?: Record<string, string | string[]>;
  /** date: can't be in the future. */
  past?: boolean;
  /**
   * email: nothing is sent to the address until the owner has confirmed it by
   * following a one-time link. Every row of such a table carries the answer —
   * `<field>_confirmed` — worked out by the server, so the list, the card and
   * the sending can't disagree.
   */
  confirm?: boolean;
}

export interface TableMeta {
  label: string;
  singular: string;
  pk: string;
  display: string;
  /** The column a row is named by to an English reader (species, breeds): the server says which. */
  display_en?: string;
  lookup?: boolean;
  /** A duplicate can be merged into another record (the server's `MergeService::TABLES`). */
  mergeable?: boolean;
  /**
   * The fields the card's heading is followed by: «Σκύλος · Λαμπραντόρ ·
   * Θηλυκό · 4 ετών · Μαρία Παπαδοπούλου». Each is drawn as the card draws
   * it — a linked record by name, an option by its label — so nothing here
   * is translated on the wire.
   */
  subtitle?: string[];
  /** false: nobody in the clinic creates one (an owner's portal order); the list draws no «New». */
  insertable?: boolean;
  /** false: left out of the main menu (still reachable from linked records). */
  menu?: boolean;
  /** Its menu group (the clinic itself, materials, the books), apart from the main tables and reference lists. */
  group?: 'clinic' | 'stock' | 'accounting';
  /**
   * Which children a **list row** links to in its «Related» column: all of
   * them by default, `false` for none, or exactly those named. The column is
   * for a list of *things* — an owner's animals, a material's lots — where
   * «how many, and show me» is what the list is read with; a list of *events*
   * (an appointment, a visit, a prescription) has none, every part of such a
   * record being on its own card, which the row's own name opens. The server
   * reads no counts for a child that is not shown.
   */
  related?: boolean | string[];
  /**
   * Its display column is **said by the server**, in the language of whoever
   * asked, out of what the row still links to (the books' entries: «Επίσκεψη
   * 2026-11-03 — Λούνα», «Appointment …», «Appuntamento …»). Everything else
   * a list draws is translated in the browser and follows a change of
   * language by itself; this does not, so a list of such a table reads itself
   * again when the language changes. The Registry's `describer`, which is a
   * class name and stays on the server — this is only the fact of it.
   */
  described?: boolean;
  /** Only records with this status and a `future` time still ahead can be deleted. */
  deletable?: { status: string; future?: string; message: string };
  /**
   * The server never deletes the **first** record of this list — the one a
   * `default_first` field falls back to, so a clinic can't lose the room an
   * appointment is put in when none is chosen. The records after it are
   * deleted as usual and renaming the first is an ordinary edit; `message` is
   * what the refusal says.
   */
  keep_first?: { message: string };
  /**
   * The owner can be told about these records: `about` is what the notify API
   * calls them, `due` the field holding the time they are told of, `off` the
   * field and value that mean one has been called off (an appointment set to
   * Cancelled), and `retell` the fields whose change makes what they were told
   * untrue. Cancelling, deleting and changing `due` each ask whether to write
   * to the owner — see core/notify-off.ts.
   */
  notify?: { about: string; due: string; off: Record<string, string>; retell: string[] };
  /**
   * Its list is **in two** — a work queue above, what has been answered below
   * (`pages/list-page.html`): `column` is the field that says which, and
   * `value` the one code the upper list holds. The lower one is every other
   * code of that column, which the server takes as one filter naming several.
   * Only the owners' appointment requests have it, a request being the one
   * record somebody outside the clinic writes.
   */
  queue?: {
    column: string; value: string; rest: string;
    /** The upper half split again: rows whose day in `column` is past, under the rest of it (`?overdue=1`). */
    overdue?: { column: string; label: string };
  };
  /**
   * How the list is sorted when the URL asks for nothing: [column, direction].
   * A list draws no code column (shared/record-table.ts), so what it is ordered
   * by has to be a column the reader can see — owners by name, money newest
   * first. Without it a list falls back to the pk, as every list used to.
   */
  order?: [string, 'asc' | 'desc'];
  /**
   * What is in a record **now**, drawn in a column of its own beside the name:
   * the animals in a cage. Nothing stored on the record can say it — a cage is
   * not changed by an animal being put in it — so the server works it out on
   * every read of the list and hands it over beside the rows (`occupants`),
   * keyed by the row's own id. Only the label is here, the class that answers
   * it being the server's (the Registry's `occupant`); the names themselves are
   * names, so the column follows a change of language like every other.
   */
  occupant?: { label: string };
  /** List columns the browser works out from the row rather than reads off it. */
  computed?: Record<string, ComputedMeta>;
  fields: Record<string, FieldMeta>;
  children: Record<string, string>; // child table => its column pointing here
}

/**
 * A column of a list that is in no column of the table: the reminders' three
 * «Every (…)» fields said as one «every 3 months». `kind` picks the function
 * that writes it (shared/record-table.ts), `after` the field it follows and
 * `from` the fields it is made of; `label` is its title, in English like every
 * other string of the metadata and translated by the browser.
 */
export interface ComputedMeta {
  label: string;
  kind: string;
  after: string;
  from: string[];
}

/** A dropdown choice; 'parent' for dependent lists, 'info' for a linked record shown under the field. */
export interface Option {
  id: string;
  label: string;
  parent?: string | null;
  info?: { id: string; table: string; label: string; contact: string[] } | null;
}

/** Table definitions from the backend, loaded once after login. */
@Injectable({ providedIn: 'root' })
export class Meta {
  private api = inject(Api);
  private i18n = inject(I18n);
  readonly tables = signal<Record<string, TableMeta>>({});
  pageSize = 25;
  private loading?: Promise<void>;
  private options = new Map<string, Promise<Option[]>>();

  constructor() {
    // A dropdown's labels are not always the clinic's own data: the books' own
    // entries are named by the server in whatever language they are read in
    // («Visit 2026-11-03 — Λούνα», «Ραντεβού …» — the Registry's 'describer'),
    // so a list fetched before the flag was changed is the other language's
    // answer and has to be asked for again.
    let shown = this.i18n.lang();
    effect(() => {
      const lang = this.i18n.lang();
      if (lang !== shown) {
        shown = lang;
        this.options.clear();
      }
    });
  }

  load(): Promise<void> {
    return (this.loading ??= this.api.get<{ tables: Record<string, TableMeta>; pageSize: number }>('meta').then(r => {
      this.tables.set(r.tables);
      this.pageSize = r.pageSize;
    }).catch(e => {
      this.loading = undefined;
      throw e;
    }));
  }

  table(name: string): TableMeta | undefined {
    return this.tables()[name];
  }

  /**
   * The main tables (false), the reference lists (true: species, breeds) or a
   * menu group ('clinic': its vets and rooms, 'stock': materials, 'accounting':
   * the books). A table in a group is in neither of the first two, which is
   * what keeps it out of the main menu — the dashboard counts the clinic's own
   * lists all the same (dashboard-page).
   */
  names(which: boolean | 'clinic' | 'stock' | 'accounting'): string[] {
    return Object.entries(this.tables())
      .filter(([, m]) => typeof which === 'string' ? m.group === which : !m.group && !!m.lookup === which)
      .map(([n]) => n);
  }

  /**
   * Which of the three worlds the table belongs to — the clinical records, the
   * materials or the books — as a word a page heading's marker class is built
   * from. The menu group, never the table itself: the heading already names
   * the table, while this answers «am I in the books or in the animal's
   * folder», which a card's own fields look the same in either way.
   */
  groupOf(table: string): 'clinic' | 'stock' | 'accounting' {
    return this.table(table)?.group ?? 'clinic';
  }

  tableLabel(table: string): string {
    return this.i18n.tableName(this.table(table)?.label ?? table);
  }

  singular(table: string): string {
    return this.i18n.t(this.table(table)?.singular ?? table);
  }

  /** Column title, e.g. 'patient_id' → 'Patient' (a linked column shows the linked record's name). */
  fieldLabel(table: string, col: string): string {
    const f = this.table(table)?.fields[col];
    const name = f?.type === 'fk' ? col.replace(/_id$/, '') : col;
    return this.i18n.t(f?.label ?? name.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase()));
  }

  enumLabel(f: FieldMeta, code: string | null | undefined): string {
    return code != null && f.options?.[code] ? this.i18n.t(f.options[code]) : (code ?? '');
  }

  /** Bootstrap classes hiding a list column below its 'show' screen size. */
  /** Mirrors the backend's 'deletable' rule (the server checks it again). */
  canDelete(table: string, row: Record<string, unknown>): boolean {
    const rule = this.table(table)?.deletable;
    if (!rule) return true;
    // The time half is optional [249]: an appointment is deletable while it is
    // merely scheduled, whenever it was.
    return row['status'] === rule.status && (!rule.future || isFuture(row[rule.future]));
  }

  /** An option field's codes, in order; with a 'future' rule only those allowed while its time is ahead (plus the current value). */
  enumCodes(f: FieldMeta, values: Record<string, unknown>, current: string | null | undefined): string[] {
    const codes = Object.keys(f.options ?? {});
    return f.future && isFuture(values[f.future.when]) ? codes.filter(c => f.future!.options.includes(c) || c === current) : codes;
  }

  /** A list column's classes: the screen it appears on, and whether it may be broken. */
  /**
   * A column's classes: which screens it shows on, and whether its value is
   * kept whole. **A money column always is**: «€180,00» broken after the comma
   * reads as two numbers, and the figure is short enough to be given its own
   * width (which is the whole of the `nowrap` rule, SKILLS §4). It only became
   * visible when the app was given a typeface of its own — Inter is a few per
   * cent wider than the face this borrowed, and the books' eleven columns had
   * no few per cent to give.
   */
  colClass(f: FieldMeta): string {
    return [f.show ? `d-none d-${f.show}-table-cell` : '', f.nowrap || f.money ? 'nowrap' : ''].filter(Boolean).join(' ');
  }

  /**
   * An address in this row that the owner has not confirmed: there is one, and
   * it is not the one they said was theirs (the server works that out and sends
   * it as `<field>_confirmed`). Nothing is emailed to it until they do, so the
   * list and the card both mark it — and a row with no address at all is not
   * marked, there being nothing to confirm.
   */
  unconfirmed(table: string, field: string, row: Record<string, unknown>): boolean {
    return !!this.table(table)?.fields[field]?.confirm && !!row[field] && row[`${field}_confirmed`] === false;
  }

  /** Dropdown choices for fields linking to `table` (cached until that table changes). */
  optionsFor(table: string): Promise<Option[]> {
    let p = this.options.get(table);
    if (!p) {
      p = this.api.get<{ data: Option[] }>(`records/${table}/options`).then(r => r.data);
      p.catch(() => this.options.delete(table));
      this.options.set(table, p);
    }
    return p;
  }

  /** Another user signed in (or out): nothing of the previous one's records may be shown. */
  forgetAll(): void {
    this.options.clear();
  }

  /** After a change to `table`, its dropdown choices (and those that show its records) must reload. */
  invalidate(table: string): void {
    this.options.delete(table);
    for (const [name, m] of Object.entries(this.tables())) {
      if (Object.values(m.fields).some(f => f.ref === table)) {
        this.options.delete(name); // e.g. patient options carry owner details
      }
    }
  }
}

export const metaResolver: ResolveFn<boolean> = async () => {
  await inject(Meta).load();
  return true;
};

/** A local "Y-m-d H:i(:s)" or datetime-local value later than now (the backend compares the same way). */
function isFuture(value: unknown): boolean {
  if (!value) return false;
  const d = new Date();
  const p = (n: number) => String(n).padStart(2, '0');
  const now = `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}:${p(d.getSeconds())}`;
  const v = String(value).replace('T', ' ');
  return (v.length === 16 ? v + ':00' : v) > now;
}
