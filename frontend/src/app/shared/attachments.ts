import { Component, DestroyRef, computed, effect, inject, input, signal, untracked } from '@angular/core';
import { Subject } from 'rxjs';
import { Router, RouterLink } from '@angular/router';
import { Api, BACKEND, apiErrors, apiStatus } from '../core/api';
import { looksLikeDicom } from '../core/dicom-file';
import { filesFromDrop } from '../core/dropped-files';
import { Dialog } from '../core/dialog';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { Lightbox } from '../core/lightbox';
import { NavCounts } from '../core/nav-counts';
import { SaveFiles, savedFileName } from '../core/save-files';
import { DatePicker } from './date-picker';
import { FileRow, fileRows } from './file-rows';
import { Icon } from './icons';
import { SavingFiles } from './saving-files';

export interface Attachment {
  id: number;
  record_id: string | null;
  kind: string;
  title: string;
  document_date: string | null;
  original_name: string;
  mime: string;
  size: number;
  created_at: string;
  /**
   * When it was shared with the animal's owner, so they can read it in the
   * owners' portal; null: not shared, which is what every file is until the
   * clinic says otherwise.
   */
  shared_at?: string | null;
  visit_date?: string | null;
  /** DICOM images: the study and series they belong to, their number, modality (DX, US…) and body part. */
  study_uid?: string | null;
  series_uid?: string | null;
  instance_number?: number | null;
  modality?: string | null;
  body_part?: string | null;
}

export interface AttachmentList {
  data: Attachment[];
  photo: number | null;
  /** The photo's credit when it isn't the clinic's own (e.g. Wikimedia Commons). */
  photo_source: { source: string; url: string | null } | null;
  kinds: Record<string, string>;
  max_mb: number;
  /** DICOM files may be bigger. */
  dicom_max_mb: number;
}

/** Types the API accepts by themselves; DICOM is recognised by its content instead. */
const UPLOAD_TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

/**
 * What to keep of a set of files: everything (files picked or dropped one by
 * one — the server says what it won't take), a DICOM export's images only, or
 * anything that can be attached (a dropped folder, which may hold either).
 */
type Keep = 'all' | 'dicom' | 'attachable';

/** A file's address: shown in the browser by the logged-in API (never a public folder). */
export function attachmentUrl(id: number): string {
  return `${BACKEND}/api/attachments/${id}/file`;
}

/**
 * A patient's files — lab results, imaging, letters — or one visit's
 * (with recordId): the list (open, delete) and a drop zone to add more.
 * Each file is uploaded on its own, so one refused file doesn't stop the rest.
 * DICOM images (X-ray, ultrasound…) are recognised by their content, also
 * from a whole export folder (other files in it are skipped); a study's
 * images are one row, opened in the viewer (/viewer) and deleted together.
 *
 * Folders can be dropped as well as picked. A dropped folder is read right
 * through and only what can be attached is sent — an export holds a disc
 * index, viewer programs and readme files beside the images.
 */
@Component({
  selector: 'app-attachments',
  imports: [RouterLink, DatePicker, Icon, SavingFiles],
  template: `
    @if (errors().length) {
      <div class="alert alert-danger py-2">
        <ul class="mb-0">
          @for (e of errors(); track $index) { <li>{{ e }}</li> }
        </ul>
        @if (full()) {
          <a routerLink="/profile" fragment="space">{{ i18n.t('Ask for more space') }}</a>
        }
      </div>
    }
    <div class="attach-add">
      <select class="form-select form-select-sm" [attr.aria-label]="i18n.t('Type')" (change)="kind.set($any($event.target).value)">
        @for (k of kinds(); track k[0]) {
          <option [value]="k[0]" [selected]="k[0] === kind()">{{ i18n.t(k[1]) }}</option>
        }
      </select>
      <app-date-picker [small]="true" [value]="date()" (valueChange)="date.set($event)" [ariaLabel]="i18n.t('Document date')" />
      <label class="drop-zone" [class.over]="dragging()" [class.busy]="!!busy()"
             (dragover)="$event.preventDefault(); dragging.set(true)" (dragleave)="dragging.set(false)"
             (drop)="drop($event)">
        <input type="file" multiple class="visually-hidden" [disabled]="!!busy()"
               accept=".pdf,.jpg,.jpeg,.png,.webp,.dcm,application/pdf,image/jpeg,image/png,image/webp,application/dicom"
               (change)="add($any($event.target).files); $any($event.target).value = ''">
        @if (busy(); as name) {
          <span>{{ i18n.t('Uploading %s…', name) }}</span>
        } @else {
          <strong>{{ i18n.t('Drop files or a folder here, or click to choose') }}</strong>
          <small class="muted">{{ i18n.t('PDF, JPEG, PNG or WebP up to %d MB · DICOM up to %d MB', maxMb(), dicomMaxMb()) }}</small>
        }
      </label>
      <!-- X-ray / ultrasound exports are folders of files often without an extension: pick the folder. -->
      <label class="btn btn-outline-secondary btn-sm mb-0" [class.disabled]="!!busy()">
        {{ i18n.t('Choose a DICOM folder') }}
        <input type="file" multiple webkitdirectory class="visually-hidden" [disabled]="!!busy()"
               (change)="add($any($event.target).files, 'dicom'); $any($event.target).value = ''">
      </label>
    </div>
    @if (busy()) {
      <div class="attach-progress">
        <div class="progress" role="progressbar" [attr.aria-valuenow]="percent()" aria-valuemin="0" aria-valuemax="100"
             [attr.aria-label]="i18n.t('Uploading')">
          <div class="progress-bar" [style.width.%]="percent()"></div>
        </div>
        <small class="muted text-nowrap">{{ i18n.t('%d of %d files', done(), total()) }}</small>
        <button type="button" class="btn btn-sm btn-outline-secondary" (click)="cancel()" [disabled]="cancelling()">
          {{ i18n.t('Cancel') }}
        </button>
      </div>
    }
    @if (stopped(); as n) {
      <div class="form-text">{{ i18n.t('Upload stopped: %d of %d files were attached.', n.done, n.total) }}</div>
    }
    @if (skipped()) {
      <div class="form-text">
        {{ kept() === 'dicom' ? i18n.t("Skipped %d files that aren't DICOM images.", skipped())
                              : i18n.t("Skipped %d files that can't be attached.", skipped()) }}
      </div>
    }

    <!-- A study's images being written into the chosen folder, one by one. -->
    <app-saving-files />

    @if (loaded()) {
      <div class="data-table table-responsive mt-2">
        <table class="table table-sm table-hover align-middle">
          <thead>
            <tr>
              <th class="text-start">{{ i18n.t('Title') }}</th>
              <th class="d-none d-sm-table-cell">{{ i18n.t('Type') }}</th>
              <th>{{ i18n.t('Date') }}</th>
              @if (!recordId()) { <th class="d-none d-md-table-cell">{{ i18n.t('Visit') }}</th> }
              <th class="d-none d-md-table-cell">{{ i18n.t('Size') }}</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            @for (r of rows(); track r.first.id) {
              @let a = r.first;
              <tr>
                <!-- The title reads down the column: the thumbnails line up and the names
                     start at one edge, which centring a column of free text cannot do. -->
                <td class="text-start">
                  @if (r.study) {
                    <!-- A DICOM study: its images in the viewer. -->
                    <a class="attach-title" [routerLink]="['/viewer']" [queryParams]="viewerParams(r)" [title]="i18n.t('Open in the viewer')">
                      <span class="attach-type dicom">DICOM</span>
                      <span>{{ a.title }}</span>
                      @if (r.files.length > 1) { <small class="muted">{{ i18n.t('%d images', r.files.length) }}</small> }
                    </a>
                  } @else {
                    <!-- Pictures open in the lightbox; PDFs in a new tab. -->
                    <a class="attach-title" [href]="url(a)" target="_blank" rel="noopener" [title]="(a.mime.startsWith('image/') ? '' : i18n.t('Open in a new tab') + ' · ') + a.original_name"
                       (click)="view(a, $event)">
                      @if (a.mime.startsWith('image/')) {
                        <img class="attach-thumb" [src]="url(a)" alt="" width="36" height="36">
                      } @else {
                        <span class="attach-type">PDF</span>
                      }
                      <span>{{ a.title }}</span>
                    </a>
                  }
                </td>
                <td class="d-none d-sm-table-cell">{{ kindLabel(a.kind) }}</td>
                <td class="text-nowrap">{{ a.document_date ?? a.created_at.slice(0, 10) }}</td>
                @if (!recordId()) {
                  <td class="d-none d-md-table-cell">
                    @if (a.record_id) {
                      <a [routerLink]="['/records/clinical_history', a.record_id]">{{ a.visit_date ?? a.record_id }}</a>
                    }
                  </td>
                }
                <td class="d-none d-md-table-cell text-nowrap">{{ size(r.size) }}</td>
                <td class="row-actions">
                  <!-- Share it with the animal's owner, or stop: the tick is the only
                       thing that puts a file in the owners' portal, and a whole DICOM
                       study (one row, many images) goes in one request. -->
                  <button type="button" class="icon-btn" [class.shared]="!!a.shared_at" [disabled]="sharing() === a.id"
                          [title]="a.shared_at ? i18n.t('The owner can read this in the portal — click to stop sharing it') : i18n.t('Share with the owner')"
                          [attr.aria-pressed]="!!a.shared_at"
                          [attr.aria-label]="(a.shared_at ? i18n.t('Stop sharing with the owner') : i18n.t('Share with the owner')) + ' · ' + a.title"
                          (click)="share(r, !a.shared_at)"><app-icon [name]="a.shared_at ? 'shared' : 'share'" /></button>
                  @if (r.files.length === 1) {
                    <!-- Saved under its original name (the title opens it instead). -->
                    <a class="icon-btn" [href]="url(a) + '?download=1'" [attr.download]="a.original_name"
                       [title]="i18n.t('Download') + ' · ' + a.original_name" [attr.aria-label]="i18n.t('Download') + ' ' + a.title"><app-icon name="download" /></a>
                  } @else {
                    <!-- A study is many images: they go into a folder the reader
                         chooses, each under its own name (core/save-files.ts). -->
                    <button type="button" class="icon-btn" [disabled]="!!save.what()"
                            [title]="i18n.t('Save the %d images in a folder', r.files.length)"
                            [attr.aria-label]="i18n.t('Save the %d images in a folder', r.files.length) + ' · ' + a.title"
                            (click)="download(r)"><app-icon name="download-folder" /></button>
                  }
                  <button type="button" class="icon-btn danger" [title]="i18n.t('Delete')" [attr.aria-label]="i18n.t('Delete') + ' ' + a.title"
                          (click)="remove(r)"><app-icon name="delete" /></button>
                </td>
              </tr>
            } @empty {
              <tr><td colspan="6" class="muted">{{ i18n.t('No files yet.') }}</td></tr>
            }
          </tbody>
        </table>
      </div>
    }
  `,
})
export class Attachments {
  protected i18n = inject(I18n);
  private api = inject(Api);
  private flash = inject(Flash);
  private dialog = inject(Dialog);
  private lightbox = inject(Lightbox);
  private counts = inject(NavCounts);
  private router = inject(Router);
  /** Saving a study's images into a folder the reader chooses. */
  protected save = inject(SaveFiles);

  readonly patientId = input.required<string>();
  /** Only this visit's files (and new ones are tied to it). */
  readonly recordId = input<string | null>(null);

  protected files = signal<Attachment[]>([]);
  private kindNames = signal<Record<string, string>>({});
  protected kinds = computed(() => Object.entries(this.kindNames()));
  protected maxMb = signal(20);
  protected dicomMaxMb = signal(100);
  /** Files of a chosen folder that weren't DICOM (left out). */
  protected skipped = signal(0);
  /** Files dealt with and files in the run under way, for the progress bar. */
  protected done = signal(0);
  protected total = signal(0);
  /** Of those, the ones actually attached (a skipped or refused file is not). */
  protected attached = signal(0);
  protected percent = computed(() => (this.total() ? Math.round((this.done() / this.total()) * 100) : 0));
  /** Cancel asked for; the file in flight is dropped and the rest are left. */
  protected cancelling = signal(false);
  /** The clinic has filled its space: the error above says so, and where to ask for more. */
  protected full = signal(false);
  /** What a cancelled run managed to attach, shown once it has stopped. */
  protected stopped = signal<{ done: number; total: number } | null>(null);
  private cancelled = new Subject<void>();
  /** The page has been left: don't ask the server for a list nobody will see. */
  private gone = false;
  /** What the last upload kept, so the count below the zone says the right thing. */
  protected kept = signal<Keep>('all');
  /** One row per file, but one per DICOM study (its images in series and number order). */
  // One line per file, except a DICOM study, which is one line and many images
  // — the same rows the owners' portal builds (shared/file-rows.ts).
  protected rows = computed(() => fileRows(this.files()));
  protected kind = signal('lab');
  protected date = signal<string | null>(null);
  protected busy = signal<string | null>(null); // the file being uploaded
  protected sharing = signal<number | null>(null); // the row whose sharing is being changed
  protected dragging = signal(false);
  protected errors = signal<string[]>([]);
  protected loaded = signal(false);

  constructor() {
    effect(() => {
      const [patient, record] = [this.patientId(), this.recordId()];
      untracked(() => this.load(patient, record));
    });
    // Leaving the page stops the upload: the file in flight is dropped and
    // the rest are left, exactly as Cancel does.
    inject(DestroyRef).onDestroy(() => {
      this.gone = true;
      this.cancel();
    });
  }

  private async load(patient: string, record: string | null): Promise<void> {
    const r = await this.api.get<AttachmentList>(`patients/${encodeURIComponent(patient)}/attachments`, record ? { record_id: record } : {}, true);
    this.files.set(r.data);
    this.kindNames.set(r.kinds);
    this.maxMb.set(r.max_mb);
    this.dicomMaxMb.set(r.dicom_max_mb);
    this.loaded.set(true);
  }

  /**
   * Everything dropped on the zone: loose files as they are, and a folder read
   * right through, keeping only what can be attached.
   */
  protected async drop(event: DragEvent): Promise<void> {
    event.preventDefault();
    this.dragging.set(false);
    if (!event.dataTransfer || this.busy()) return;
    // Straight away, with nothing awaited before it: see core/dropped-files.
    const dropped = await filesFromDrop(event.dataTransfer);
    await this.add(dropped.files, dropped.folder ? 'attachable' : 'all');
  }

  /** Stop the run: the file in flight is dropped and the rest are left alone. */
  protected cancel(): void {
    if (!this.busy()) return;
    this.cancelling.set(true);
    this.cancelled.next();
  }

  /** Upload files one by one, keeping what $keep asks for. */
  protected async add(list: File[] | FileList | null, keep: Keep = 'all'): Promise<void> {
    if (!list || this.busy()) return;
    const files = Array.from(list);
    if (!files.length) return;
    this.errors.set([]);
    this.skipped.set(0);
    this.kept.set(keep);
    this.stopped.set(null);
    this.full.set(false);
    this.cancelling.set(false);
    this.done.set(0);
    this.attached.set(0);
    this.total.set(files.length);
    let room = true;
    for (const file of files) {
      if (this.cancelling()) break;
      room = await this.send(file, keep, files.length === 1);
      this.done.update(n => n + 1); // every file counts towards the bar, sent or not
      if (!room) break; // the space is full: the rest would be refused the same way
    }
    if (this.cancelling() || !room) this.stopped.set({ done: this.attached(), total: this.total() });
    // The bar's space meter has moved [326] — once for the whole batch, and
    // only if something was actually attached: a folder of 300 files is one
    // change of the figure, not 300.
    if (this.attached() > 0) this.counts.filesMoved();
    this.busy.set(null);
    this.cancelling.set(false);
    this.total.set(0);
    if (!this.gone) await this.load(this.patientId(), this.recordId());
  }

  /**
   * One file: skipped, refused for its size, or uploaded. Only a single file
   * announces itself — a folder of 300 would be 300 messages, and the
   * progress bar already says how it is going.
   *
   * False means stop: the clinic has filled its space (413), so every file
   * after this one would be refused for the same reason. The server's own
   * message says how much room there is.
   */
  private async send(file: File, keep: Keep, announce: boolean): Promise<boolean> {
    const dicom = await looksLikeDicom(file);
    if (!this.keeps(file, keep, dicom)) {
      this.skipped.update(n => n + 1); // the disc's index, viewer programs, readme files…

      return true;
    }
    const max = dicom ? this.dicomMaxMb() : this.maxMb();
    if (file.size > max * 1024 * 1024) {
      this.errors.update(e => [...e, this.i18n.t('%s: the file is larger than %d MB', file.name, max)]);

      return true;
    }
    const body = new FormData();
    body.append('file', file);
    body.append('kind', this.kind());
    if (this.date()) body.append('document_date', this.date()!);
    if (this.recordId()) body.append('record_id', this.recordId()!);
    this.busy.set(file.name);
    try {
      const r = await this.api.post<{ message: string }>(`patients/${encodeURIComponent(this.patientId())}/attachments`,
        body, this.cancelled, true);
      if (announce) this.flash.next(r.message);
      this.attached.update(n => n + 1);
    } catch (e) {
      // A cancelled request rejects too: that isn't something to report.
      if (this.cancelling()) return true;
      this.errors.update(x => [...x, ...apiErrors(e)]);
      if (apiStatus(e) === 413) {
        this.full.set(true);

        return false;
      }
    }

    return true;
  }

  /**
   * Whether a file out of a folder is worth sending. Files picked one by one
   * are all sent, so the server can say what is wrong with one.
   */
  private keeps(file: File, keep: Keep, dicom: boolean): boolean {
    if (keep === 'all') return true;
    if (file.name.toUpperCase() === 'DICOMDIR') return false; // the disc's index, not an image
    return keep === 'dicom' ? dicom : dicom || UPLOAD_TYPES.includes(file.type);
  }

  /** Delete a file — or a DICOM study, all its images. */
  protected async remove(row: FileRow<Attachment>): Promise<void> {
    const a = row.first;
    const many = row.study && row.files.length > 1;
    const ok = await this.dialog.confirm({
      title: many ? this.i18n.t('Delete the study «%s» (%d images)?', a.title, row.files.length) : this.i18n.t('Delete the file «%s»?', a.title),
      message: many ? undefined : a.original_name, confirm: this.i18n.t('Delete'), danger: true,
    });
    if (!ok) return;
    try {
      const r = row.study
        ? await this.api.delete<{ message: string }>(`patients/${encodeURIComponent(this.patientId())}/studies/${encodeURIComponent(a.study_uid!)}`)
        : await this.api.delete<{ message: string }>(`attachments/${a.id}`);
      this.flash.next(r.message);
      this.counts.filesMoved(); // the space has been given back [326]
      const gone = new Set(row.files.map(f => f.id));
      this.files.update(f => f.filter(x => !gone.has(x.id)));
    } catch (e) {
      this.errors.set(apiErrors(e));
    }
  }

  /**
   * Share a file with the animal's owner, or stop: the tick is the only thing
   * that puts a file in the owners' portal, so it says plainly what it has
   * done rather than only changing colour.
   *
   * A DICOM study is one row and many images, and goes in one request — the
   * reader shares the study they are looking at.
   */
  protected async share(row: FileRow<Attachment>, shared: boolean): Promise<void> {
    this.sharing.set(row.first.id);
    this.errors.set([]);
    try {
      const r = await this.api.post<{ message: string; shared: boolean }>(
        `patients/${encodeURIComponent(this.patientId())}/attachments/share`,
        { ids: row.files.map(f => f.id), shared });
      this.flash.next(r.message);
      const touched = new Set(row.files.map(f => f.id));
      const at = new Date().toISOString().slice(0, 19).replace('T', ' ');
      this.files.update(files => files.map(f => touched.has(f.id) ? { ...f, shared_at: shared ? at : null } : f));
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.sharing.set(null);
    }
  }

  /**
   * A study's images, saved into a folder the reader chooses — the download
   * button of a row that is many files. They keep their own names, with .dcm
   * added where an export folder left it off (core/save-files.ts).
   */
  protected async download(row: FileRow<Attachment>): Promise<void> {
    await this.save.save(row.files.map(f => ({ url: this.url(f), name: savedFileName(f.original_name, f.mime) })), row.first.title);
  }

  /** The viewer with the study's images, returning here. */
  protected viewerParams(row: FileRow<Attachment>): Record<string, string> {
    return { files: row.files.map(f => f.id).join(','), return: this.router.url };
  }

  /** A picture: shown in the lightbox, with this list's other pictures a click away. */
  protected view(a: Attachment, event: MouseEvent): void {
    if (!a.mime.startsWith('image/') || event.ctrlKey || event.metaKey || event.shiftKey) return;
    event.preventDefault();
    const images = this.files().filter(f => f.mime.startsWith('image/'));
    this.lightbox.show(images.map(f => ({ src: this.url(f), download: this.url(f) + '?download=1', filename: f.original_name, title: f.title })), images.indexOf(a));
  }

  protected url(a: Attachment): string {
    return attachmentUrl(a.id);
  }

  protected kindLabel(kind: string): string {
    return this.i18n.t(this.kindNames()[kind] ?? kind);
  }

  protected size(bytes: number): string {
    return bytes >= 1024 * 1024 ? `${(bytes / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`;
  }
}
