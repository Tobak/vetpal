import { Component, computed, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Api, apiErrors, BACKEND } from '../core/api';
import { I18n } from '../core/i18n';
import { Icon } from '../shared/icons';

interface Target {
  key: string;
  label: string;
  required: boolean;
}

interface Analysis {
  token: string;
  file: string;
  rows: number;
  columns: { name: string; samples: string[] }[];
  tables: { name: string; label: string; targets: Target[] }[];
  suggestion: { table: string; mapping: Record<string, string>; saved: string | null };
}

interface Result {
  stats: { inserted: number; updated: number; unchanged: number; failed: number };
  errors: string[];
  errors_total: number;
}

/** What can be imported, in the order files are imported: records before the ones that refer to them. */
const TABLES: [string, string][] = [
  ['owners', 'Owners'], ['veterinarians', 'Vets'], ['patients', 'Patients'],
  ['appointments', 'Appointments'], ['clinical_history', 'Clinical History'], ['medications', 'Medications'],
];
const ORDER = TABLES.map(([t]) => t);
const EXTENSIONS = ['csv', 'txt', 'xlsx', 'xls', 'ods', 'zip'];
const MAX_MB = 20;

/** What a target fills: its field (by code or by name, one or the other), or the patient's owner beside it (":with"). */
function slot(key: string): string {
  return key.endsWith(':with') ? key : key.split(':')[0];
}

/** One analysed file: where it goes, its column matching and, once imported, what happened. */
class Item {
  readonly table = signal('');
  readonly mapping = signal<Record<string, string>>({});
  readonly remember = signal(true);
  readonly rememberAs = signal('');
  readonly open = signal(false);
  readonly result = signal<Result | null>(null);
  readonly errors = signal<string[]>([]);

  readonly targets = computed(() => this.a.tables.find(t => t.name === this.table())?.targets ?? []);
  readonly matched = computed(() => Object.values(this.mapping()).filter(Boolean).length);
  /** Required fields no column fills yet (by code or by name). */
  readonly missing = computed(() => {
    const filled = new Set(Object.values(this.mapping()).filter(Boolean).map(k => k.split(':')[0]));
    const seen = new Set<string>();
    return this.targets().filter(t => {
      const field = t.key.split(':')[0];
      if (!t.required || filled.has(field) || seen.has(field)) return false;
      seen.add(field);
      return true;
    }).map(t => t.label.replace(/ \([^)]*\)$/, ''));
  });
  readonly ready = computed(() => this.matched() > 0 && !this.missing().length);

  constructor(readonly a: Analysis) {
    this.table.set(a.suggestion.table);
    this.mapping.set({ ...a.suggestion.mapping });
    this.rememberAs.set(a.suggestion.saved ?? a.file.replace(/\.[^.]+$/, ''));
  }

  /** Another table: keep the matches that still make sense there. */
  chooseTable(table: string): void {
    this.table.set(table);
    const keys = new Set(this.targets().map(t => t.key));
    this.mapping.update(m => Object.fromEntries(Object.entries(m).filter(([, k]) => keys.has(k))));
  }

  /** One column → one field: choosing a field already used elsewhere frees that other column. */
  match(column: string, key: string): void {
    const field = slot(key);
    this.mapping.update(m => {
      const next = Object.fromEntries(Object.entries(m).filter(([c, k]) => c !== column && (!key || slot(k) !== field)));
      return key ? { ...next, [column]: key } : next;
    });
  }
}

/**
 * /import — bring in data exported by another veterinary program:
 * 1. one or more CSV / Excel files, a whole folder of them or a zip (empty
 *    templates to fill in can be downloaded here too);
 * 2. for each file, which VetPal table it fills and which field each column
 *    is (suggested by the server, remembered per program if asked);
 * 3. all files imported in turn (owners before their pets…), and what was
 *    added, updated or failed, line by line.
 * At the bottom, Export: everything importable as a zip of Excel files
 * that import back by themselves (App\Services\ExportService).
 */
@Component({
  selector: 'app-import-page',
  imports: [RouterLink, Icon],
  template: `
    <h1 class="h3">{{ i18n.t('Import from other software') }}</h1>

    @if (errors().length) {
      <div class="alert alert-danger"><ul>
        @for (e of errors(); track $index) { <li>{{ e }}</li> }
      </ul></div>
    }
    <!-- Lists with no records in a zip (an export of an empty list): not errors, just nothing to do. -->
    @if (!done() && emptyFiles().length) {
      <p class="muted">{{ i18n.t('Passed over, nothing to import (column titles only): %s', emptyFiles().join(', ')) }}</p>
    }

    @if (done()) {
      <!-- 3. What happened -->
      @for (item of items(); track item.a.token) {
        <div class="card card-body mb-3">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <strong>{{ item.a.file }}</strong>
            <span class="muted">→ {{ tableLabel(item) }}</span>
            @if (item.result()) {
              <a class="ms-auto" [routerLink]="['/records', item.table()]">{{ i18n.t('Show List') }} →</a>
            }
          </div>
          @if (item.result(); as r) {
            <div class="alert alert-success mb-0">
              {{ i18n.t('Added %d, updated %d, unchanged %d, failed %d.', r.stats.inserted, r.stats.updated, r.stats.unchanged, r.stats.failed) }}
            </div>
            @if (r.errors.length) {
              <div class="alert alert-warning mt-2 mb-0">
                <strong>{{ i18n.t('Rows not imported') }}</strong>
                <ul>
                  @for (e of r.errors; track $index) { <li>{{ e }}</li> }
                  @if (r.errors_total > r.errors.length) { <li>{{ i18n.t('…and %d more', r.errors_total - r.errors.length) }}</li> }
                </ul>
              </div>
            }
          }
          @if (item.errors().length) {
            <div class="alert alert-danger mb-0"><ul>
              @for (e of item.errors(); track $index) { <li>{{ e }}</li> }
            </ul></div>
          }
        </div>
      }
      <button type="button" class="btn btn-primary" (click)="reset()">{{ i18n.t('Import more files') }}</button>
    } @else if (items().length) {
      <!-- 2. Matching, file by file -->
      @if (skipped()) {
        <p class="muted">{{ i18n.t('Files skipped (not CSV or Excel): %d', skipped()) }}</p>
      }
      @if (items().length > 1) {
        <p class="muted import-intro">{{ i18n.t('The files are imported in this order, so that owners exist before their pets and pets before their visits.') }}</p>
      }
      @for (item of items(); track item.a.token) {
        @let a = item.a;
        <div class="card card-body mb-3">
          <div class="d-flex flex-wrap align-items-center gap-2">
            <strong>{{ a.file }}</strong>
            <span class="muted">· {{ i18n.t('%d rows', a.rows) }}</span>
            <label class="visually-hidden" [for]="'import-table-' + $index">{{ i18n.t('Import into') }}</label>
            <span class="muted">→</span>
            <select [id]="'import-table-' + $index" class="form-select form-select-sm import-table" [disabled]="running()"
                    (change)="item.chooseTable($any($event.target).value); sort()">
              @for (t of a.tables; track t.name) {
                <option [value]="t.name" [selected]="t.name === item.table()">{{ t.label }}</option>
              }
            </select>
            @if (item.missing().length) {
              <span class="badge text-bg-warning">{{ i18n.t('Matching incomplete') }}</span>
            } @else {
              <span class="muted">{{ i18n.t('%d columns matched', item.matched()) }}</span>
            }
            <div class="ms-auto d-flex gap-2">
              <button type="button" class="btn btn-outline-secondary btn-sm" [attr.aria-expanded]="item.open()" (click)="item.open.set(!item.open())">
                {{ item.open() ? i18n.t('Hide matching') : i18n.t('Matching') }}
              </button>
              <button type="button" class="btn btn-outline-secondary btn-sm" [disabled]="running()" (click)="removeItem(item)">{{ i18n.t('Leave out') }}</button>
            </div>
          </div>

          @if (a.suggestion.saved; as saved) {
            <p class="import-note mt-2 mb-0">{{ i18n.t('Using the matching remembered as «%s».', saved) }}</p>
          }
          @if (item.missing().length) {
            <div class="alert alert-warning mt-2 mb-0">{{ i18n.t('Still to match (required): %s', item.missing().join(', ')) }}</div>
          }
          @for (e of item.errors(); track $index) {
            <div class="alert alert-danger mt-2 mb-0">{{ e }}</div>
          }

          @if (item.open()) {
            <div class="data-table table-responsive mt-3">
              <table class="table table-sm align-middle">
                <thead>
                  <tr>
                    <th>{{ i18n.t('Column in the file') }}</th>
                    <th class="d-none d-md-table-cell">{{ i18n.t('Examples') }}</th>
                    <th>{{ i18n.t('VetPal field') }}</th>
                  </tr>
                </thead>
                <tbody>
                  @for (c of a.columns; track c.name) {
                    <tr>
                      <td><strong>{{ c.name }}</strong></td>
                      <td class="d-none d-md-table-cell muted">{{ c.samples.join(' · ') }}</td>
                      <td>
                        <select class="form-select form-select-sm" [attr.aria-label]="c.name" [disabled]="running()" (change)="item.match(c.name, $any($event.target).value)">
                          <option value="">— {{ i18n.t('Skip') }} —</option>
                          @for (t of item.targets(); track t.key) {
                            <option [value]="t.key" [selected]="item.mapping()[c.name] === t.key">{{ t.label }}{{ t.required ? ' *' : '' }}</option>
                          }
                        </select>
                      </td>
                    </tr>
                  }
                </tbody>
              </table>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
              <div class="form-check mb-0">
                <input class="form-check-input" type="checkbox" [id]="'import-remember-' + $index" [checked]="item.remember()" (change)="item.remember.set($any($event.target).checked)">
                <label class="form-check-label" [for]="'import-remember-' + $index">{{ i18n.t('Remember this matching as') }}</label>
              </div>
              <input class="form-control form-control-sm import-name" [value]="item.rememberAs()" [disabled]="!item.remember()" maxlength="100"
                     [attr.aria-label]="i18n.t('Remember this matching as')" (input)="item.rememberAs.set($any($event.target).value)">
            </div>
          }
        </div>
      }

      <div class="d-flex flex-wrap align-items-center gap-2">
        <button type="button" class="btn btn-outline-secondary" [disabled]="running()" (click)="reset()">{{ i18n.t('Other files') }}</button>
        <button type="button" class="btn btn-primary ms-auto" [disabled]="running() || !allReady()" (click)="run()">
          @if (running(); as label) { {{ label }} }
          @else if (items().length === 1) { {{ i18n.t('Import %d rows', totalRows()) }} }
          @else { {{ i18n.t('Import %d files (%d rows)', items().length, totalRows()) }} }
        </button>
      </div>
    } @else {
      <!-- 1. The files -->
      <p class="muted import-intro">{{ i18n.t('Export your data from your previous program as CSV or Excel (clients first, then their pets, then the rest) and import each file here. VetPal suggests which field each column is; you can change it before importing.') }}</p>
      <label class="drop-zone import-drop" [class.over]="dragging()" [class.busy]="!!reading()"
             (dragover)="$event.preventDefault(); dragging.set(true)" (dragleave)="dragging.set(false)"
             (drop)="$event.preventDefault(); dragging.set(false); dropped($event.dataTransfer)">
        <input type="file" multiple class="visually-hidden" accept=".csv,.txt,.xlsx,.xls,.ods,.zip" [disabled]="!!reading()"
               (change)="add($any($event.target).files); $any($event.target).value = ''">
        @if (reading(); as name) {
          <span>{{ i18n.t('Reading %s…', name) }}</span>
        } @else {
          <strong>{{ i18n.t('Drop CSV, Excel or zip files or a folder here, or click to choose') }}</strong>
          <small class="muted">{{ i18n.t('Up to %d MB', maxMb) }}</small>
        }
      </label>
      <!-- A whole export folder at once: only its CSV / Excel files are read. -->
      <label class="btn btn-outline-secondary btn-sm mt-2" [class.disabled]="!!reading()">
        {{ i18n.t('Choose a folder') }}
        <input type="file" multiple webkitdirectory class="visually-hidden" [disabled]="!!reading()"
               (change)="add($any($event.target).files); $any($event.target).value = ''">
      </label>

      <h2 class="h6 mt-4">{{ i18n.t('Templates') }}</h2>
      <p class="muted import-intro mb-2">{{ i18n.t('Starting from scratch or copying by hand? Download an empty Excel file, fill it in and import it: its columns are matched by themselves.') }}</p>
      <div class="d-flex flex-wrap gap-2">
        @for (t of tables; track t[0]) {
          <!-- A new tab per file (it closes when the download starts): a "download" link would count as the
               page's second, third… download, and browsers block those as multiple automatic downloads. -->
          <a class="btn btn-outline-secondary btn-sm" [href]="templateUrl(t[0])" target="_blank" rel="noopener">{{ i18n.tableName(t[1]) }} (.xlsx)</a>
        }
      </div>

      <h2 class="h6 mt-4">{{ i18n.t('Examples') }}</h2>
      <p class="muted import-intro mb-2">{{ i18n.t("The same files with a few made-up records filled in (owners, their pets, and the pets' appointments, visits and medications), to see how a file should look. Importing them, in this order, adds those records.") }}</p>
      <div class="d-flex flex-wrap gap-2">
        @for (t of tables; track t[0]) {
          <a class="btn btn-outline-secondary btn-sm" [href]="templateUrl(t[0], true)" target="_blank" rel="noopener">{{ i18n.tableName(t[1]) }} (.xlsx)</a>
        }
      </div>

      <h2 class="h6 mt-4">{{ i18n.t('Export') }}</h2>
      <p class="muted import-intro mb-2">{{ i18n.t('Everything that can be imported, in one zip: an Excel file for each list (owners, patients, vets, appointments, visits, medications), numbered in the order they import. Keep it as a backup, open it in Excel, or import it back — into this VetPal or a new one.') }}</p>
      <a class="btn btn-outline-primary btn-sm" [href]="exportUrl()" target="_blank" rel="noopener">
        <app-icon name="download" /> {{ i18n.t('Export everything') }} (.zip)
      </a>
    }
  `,
})
export class ImportPage {
  protected i18n = inject(I18n);
  private api = inject(Api);

  protected readonly tables = TABLES;
  protected readonly maxMb = MAX_MB;
  protected items = signal<Item[]>([]);
  protected done = signal(false);
  /** The file being read ("clients.csv (2/5)"), or null. */
  protected reading = signal<string | null>(null);
  /** The button's text while importing ("Importing 2/5…"), or null. */
  protected running = signal<string | null>(null);
  protected dragging = signal(false);
  protected errors = signal<string[]>([]);
  /** Files in a chosen folder that aren't CSV / Excel. */
  protected skipped = signal(0);
  /** Files in a zip with column titles but no rows. */
  protected emptyFiles = signal<string[]>([]);

  protected totalRows = computed(() => this.items().reduce((n, i) => n + i.a.rows, 0));
  protected allReady = computed(() => this.items().length > 0 && this.items().every(i => i.ready()));

  /** Everything importable, one Excel file per list, in a zip. */
  protected exportUrl(): string {
    return `${BACKEND}/api/export?lang=${this.i18n.lang()}`;
  }

  /** An empty template, or with $example the same file with a few made-up rows. */
  protected templateUrl(table: string, example = false): string {
    return `${BACKEND}/api/import/template/${table}?lang=${this.i18n.lang()}${example ? '&example=1' : ''}`;
  }

  protected tableLabel(item: Item): string {
    return item.a.tables.find(t => t.name === item.table())?.label ?? item.table();
  }

  /** Dropped files and folders (folders read through, as "Choose a folder" does). */
  protected async dropped(data: DataTransfer | null): Promise<void> {
    if (!data) return;
    const entries = [...data.items].map(i => i.webkitGetAsEntry?.()).filter((e): e is FileSystemEntry => !!e);
    this.add(entries.length ? (await Promise.all(entries.map(filesIn))).flat() : [...data.files]);
  }

  /** Read each CSV / Excel file in turn, and each one in a zip; anything else in a folder or a zip is passed over. */
  protected async add(list: FileList | File[] | null): Promise<void> {
    if (!list || this.reading()) return;
    const all = [...list];
    const files = all.filter(f => EXTENSIONS.includes(f.name.split('.').pop()!.toLowerCase()) && !/^(~\$|\.)/.test(f.name));
    const errors: string[] = [];
    this.skipped.set(all.length - files.length);
    if (!files.length) {
      this.errors.set([this.i18n.t('No CSV, Excel or zip files were chosen.')]);
      return;
    }
    const items: Item[] = [];
    let skipped = all.length - files.length;
    const empty: string[] = [];
    for (const [n, file] of files.entries()) {
      if (file.size > MAX_MB * 1024 * 1024) {
        errors.push(this.i18n.t('%s: the file is larger than %d MB', file.name, MAX_MB));
        continue;
      }
      this.reading.set(files.length > 1 ? `${file.name} (${n + 1}/${files.length})` : file.name);
      const body = new FormData();
      body.append('file', file);
      try {
        if (file.name.toLowerCase().endsWith('.zip')) {
          // The server opens it and reads each CSV / Excel file in it, as if dropped one by one.
          const z = await this.api.post<{ files: Analysis[]; errors: string[]; skipped: number; empty: string[] }>('import/analyze-zip', body);
          items.push(...z.files.map(a => new Item(a)));
          errors.push(...z.errors);
          skipped += z.skipped;
          empty.push(...z.empty);
        } else {
          items.push(new Item(await this.api.post<Analysis>('import/analyze', body)));
        }
      } catch (e) {
        errors.push(...apiErrors(e));
      }
    }
    this.reading.set(null);
    this.skipped.set(skipped);
    this.emptyFiles.set(empty);
    items.forEach(i => i.open.set(items.length === 1 || i.missing().length > 0)); // what needs a look
    this.errors.set(errors);
    this.items.set(items);
    this.sort();
  }

  /** Owners before pets, pets before their visits… (as listed in TABLES); otherwise by file name. */
  protected sort(): void {
    this.items.update(list => [...list].sort((x, y) =>
      ORDER.indexOf(x.table()) - ORDER.indexOf(y.table()) || x.a.file.localeCompare(y.a.file)));
  }

  protected removeItem(item: Item): void {
    this.items.update(list => list.filter(i => i !== item));
  }

  /** Every file in turn; one that fails doesn't stop the others. */
  protected async run(): Promise<void> {
    if (this.running() || !this.allReady()) return;
    this.sort();
    this.errors.set([]);
    const items = this.items();
    for (const [n, item] of items.entries()) {
      this.running.set(items.length > 1 ? this.i18n.t('Importing %d/%d…', n + 1, items.length) : this.i18n.t('Importing…'));
      item.errors.set([]);
      try {
        item.result.set(await this.api.post<Result>('import/run', {
          token: item.a.token, table: item.table(), mapping: item.mapping(), remember_as: item.remember() ? item.rememberAs() : '',
        }));
      } catch (e) {
        item.errors.set(apiErrors(e));
      }
    }
    this.running.set(null);
    this.done.set(true);
  }

  protected reset(): void {
    this.items.set([]);
    this.emptyFiles.set([]);
    this.done.set(false);
    this.errors.set([]);
  }
}

/** The files of a dropped file or folder, folders read through. */
async function filesIn(entry: FileSystemEntry): Promise<File[]> {
  if (entry.isFile) {
    return [await new Promise<File>((ok, fail) => (entry as FileSystemFileEntry).file(ok, fail))];
  }
  const reader = (entry as FileSystemDirectoryEntry).createReader();
  const children: FileSystemEntry[] = [];
  for (;;) { // readEntries gives at most 100 at a time
    const batch = await new Promise<FileSystemEntry[]>((ok, fail) => reader.readEntries(ok, fail));
    if (!batch.length) break;
    children.push(...batch);
  }
  return (await Promise.all(children.map(filesIn))).flat();
}
