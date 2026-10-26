import { Component, computed, effect, inject, input, signal, untracked } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { Api, BACKEND, apiErrors } from '../core/api';
import { looksLikeDicom } from '../core/dicom-file';
import { Dialog } from '../core/dialog';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { Lightbox } from '../core/lightbox';
import { DatePicker } from './date-picker';
import { Icon } from './icons';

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
  visit_date?: string | null;
  /** DICOM images: the study and series they belong to, their number, modality (DX, US…) and body part. */
  study_uid?: string | null;
  series_uid?: string | null;
  instance_number?: number | null;
  modality?: string | null;
  body_part?: string | null;
}

/** A row of the files list: one file, or all the images of a DICOM study. */
interface FileRow {
  first: Attachment;
  files: Attachment[];
  study: boolean;
  size: number;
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
 */
@Component({
  selector: 'app-attachments',
  imports: [RouterLink, DatePicker, Icon],
  template: `
    @if (errors().length) {
      <div class="alert alert-danger py-2"><ul class="mb-0">
        @for (e of errors(); track $index) { <li>{{ e }}</li> }
      </ul></div>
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
             (drop)="$event.preventDefault(); dragging.set(false); add($event.dataTransfer?.files ?? null)">
        <input type="file" multiple class="visually-hidden" [disabled]="!!busy()"
               accept=".pdf,.jpg,.jpeg,.png,.webp,.dcm,application/pdf,image/jpeg,image/png,image/webp,application/dicom"
               (change)="add($any($event.target).files); $any($event.target).value = ''">
        @if (busy(); as name) {
          <span>{{ i18n.t('Uploading %s…', name) }}</span>
        } @else {
          <strong>{{ i18n.t('Drop files here or click to choose') }}</strong>
          <small class="muted">{{ i18n.t('PDF, JPEG, PNG or WebP up to %d MB · DICOM up to %d MB', maxMb(), dicomMaxMb()) }}</small>
        }
      </label>
      <!-- X-ray / ultrasound exports are folders of files often without an extension: pick the folder. -->
      <label class="btn btn-outline-secondary btn-sm mb-0" [class.disabled]="!!busy()">
        {{ i18n.t('Choose a DICOM folder') }}
        <input type="file" multiple webkitdirectory class="visually-hidden" [disabled]="!!busy()"
               (change)="add($any($event.target).files, true); $any($event.target).value = ''">
      </label>
    </div>
    @if (skipped()) {
      <div class="form-text">{{ i18n.t("Skipped %d files that aren't DICOM images.", skipped()) }}</div>
    }

    @if (loaded()) {
      <div class="data-table table-responsive mt-2">
        <table class="table table-sm table-hover align-middle">
          <thead>
            <tr>
              <th>{{ i18n.t('Title') }}</th>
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
                <td>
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
                  @if (r.files.length === 1) {
                    <!-- Saved under its original name (the title opens it instead). -->
                    <a class="icon-btn" [href]="url(a) + '?download=1'" [attr.download]="a.original_name"
                       [title]="i18n.t('Download') + ' · ' + a.original_name" [attr.aria-label]="i18n.t('Download') + ' ' + a.title"><app-icon name="download" /></a>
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
  private router = inject(Router);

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
  /** One row per file, but one per DICOM study (its images in series and number order). */
  protected rows = computed<FileRow[]>(() => {
    const out: FileRow[] = [];
    const studies = new Map<string, FileRow>();
    for (const a of this.files()) {
      const uid = a.study_uid;
      if (!uid) {
        out.push({ first: a, files: [a], study: false, size: a.size });
      } else if (studies.has(uid)) {
        const row = studies.get(uid)!;
        row.files.push(a);
        row.size += a.size;
      } else {
        const row: FileRow = { first: a, files: [a], study: true, size: a.size };
        studies.set(uid, row);
        out.push(row);
      }
    }
    for (const row of studies.values()) {
      row.files.sort((x, y) => (x.series_uid ?? '').localeCompare(y.series_uid ?? '')
        || (x.instance_number ?? 0) - (y.instance_number ?? 0) || x.id - y.id);
    }
    return out;
  });
  protected kind = signal('lab');
  protected date = signal<string | null>(null);
  protected busy = signal<string | null>(null); // the file being uploaded
  protected dragging = signal(false);
  protected errors = signal<string[]>([]);
  protected loaded = signal(false);

  constructor() {
    effect(() => {
      const [patient, record] = [this.patientId(), this.recordId()];
      untracked(() => this.load(patient, record));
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

  /** Upload files one by one; from a folder ($folder) only its DICOM images. */
  protected async add(list: FileList | null, folder = false): Promise<void> {
    if (!list?.length || this.busy()) return;
    this.errors.set([]);
    this.skipped.set(0);
    for (const file of Array.from(list)) {
      const dicom = await looksLikeDicom(file);
      if (folder && (!dicom || file.name.toUpperCase() === 'DICOMDIR')) {
        this.skipped.update(n => n + 1); // the disc's index, viewer programs, readme files…
        continue;
      }
      const max = dicom ? this.dicomMaxMb() : this.maxMb();
      if (file.size > max * 1024 * 1024) {
        this.errors.update(e => [...e, this.i18n.t('%s: the file is larger than %d MB', file.name, max)]);
        continue;
      }
      const body = new FormData();
      body.append('file', file);
      body.append('kind', this.kind());
      if (this.date()) body.append('document_date', this.date()!);
      if (this.recordId()) body.append('record_id', this.recordId()!);
      this.busy.set(file.name);
      try {
        const r = await this.api.post<{ message: string }>(`patients/${encodeURIComponent(this.patientId())}/attachments`, body);
        this.flash.next(r.message);
      } catch (e) {
        this.errors.update(x => [...x, ...apiErrors(e)]);
      }
    }
    this.busy.set(null);
    await this.load(this.patientId(), this.recordId());
  }

  /** Delete a file — or a DICOM study, all its images. */
  protected async remove(row: FileRow): Promise<void> {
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
      const gone = new Set(row.files.map(f => f.id));
      this.files.update(f => f.filter(x => !gone.has(x.id)));
    } catch (e) {
      this.errors.set(apiErrors(e));
    }
  }

  /** The viewer with the study's images, returning here. */
  protected viewerParams(row: FileRow): Record<string, string> {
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
