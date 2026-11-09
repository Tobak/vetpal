import { Component, computed, inject, input } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { I18n } from '../core/i18n';
import { Lightbox } from '../core/lightbox';
import { SaveFiles, savedFileName } from '../core/save-files';
import { FileRow, fileRows } from '../shared/file-rows';
import { Icon } from '../shared/icons';
import { SavingFiles } from '../shared/saving-files';
import { fileSize } from '../shared/sizes';
import { PortalFile, fileUrl } from './portal-data';
import { PortalWhen } from './portal-when';

/**
 * The files a vet has shared, read the way the clinic reads its own
 * (shared/attachments.ts): a picture opens in the lightbox over the page, a
 * DICOM study opens in the viewer, and anything else opens in a new tab —
 * with the same thumbnails, the same badges and the same table.
 *
 * It is the same list in both places, so it is one component: on the first
 * page it carries the animal's name (the files of several are together
 * there) and on an animal's page it does not.
 *
 * The rows themselves are built by shared/file-rows.ts, so a study that is
 * one line for the vet is one line for the owner, with its images in the
 * order the viewer steps through them.
 */
@Component({
  selector: 'app-portal-files',
  imports: [Icon, PortalWhen, RouterLink, SavingFiles],
  template: `
    @if (rows().length) {
      <!-- A study's images being written into the chosen folder, one by one. -->
      <app-saving-files />
      <div class="data-table table-responsive">
        <table class="table table-sm table-hover align-middle">
          <thead>
            <tr>
              <th class="text-start">{{ i18n.t('Title') }}</th>
              @if (withPatient()) { <th>{{ i18n.t('Animal') }}</th> }
              <th class="d-none d-sm-table-cell">{{ i18n.t('Type') }}</th>
              <th>{{ i18n.t('Date') }}</th>
              <th class="d-none d-md-table-cell">{{ i18n.t('Size') }}</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            @for (r of rows(); track r.first.id) {
              @let f = r.first;
              <tr>
                <!-- Left, as in the clinic's own list: the thumbnails line up and the
                     names start at one edge, which centring free text cannot do. -->
                <td class="text-start">
                  @if (r.study) {
                    <!-- A DICOM study: its images in the viewer, which comes back here. -->
                    <a class="attach-title" [routerLink]="['/portal/viewer']" [queryParams]="viewerParams(r)"
                       [title]="i18n.t('Open in the viewer')">
                      <span class="attach-type dicom">DICOM</span>
                      <span>{{ f.title }}</span>
                      @if (r.files.length > 1) { <small class="muted">{{ i18n.t('%d images', r.files.length) }}</small> }
                    </a>
                  } @else {
                    <!-- Pictures open in the lightbox; PDFs in a new tab. -->
                    <a class="attach-title" [href]="url(f)" target="_blank" rel="noopener"
                       [title]="(f.mime.startsWith('image/') ? '' : i18n.t('Open in a new tab') + ' · ') + f.original_name"
                       (click)="view(f, $event)">
                      @if (f.mime.startsWith('image/')) {
                        <img class="attach-thumb" [src]="url(f)" alt="" width="36" height="36">
                      } @else {
                        <span class="attach-type">PDF</span>
                      }
                      <span>{{ f.title || f.original_name }}</span>
                    </a>
                  }
                </td>
                @if (withPatient()) { <td>{{ f.patient }}</td> }
                <td class="d-none d-sm-table-cell">{{ kindLabel(f.kind) }}</td>
                <td class="text-nowrap"><app-portal-when [at]="dayOf(f)" /></td>
                <td class="d-none d-md-table-cell text-nowrap">{{ size(r.size) }}</td>
                <td class="row-actions">
                  @if (r.files.length === 1) {
                    <!-- Saved under its original name (the title opens it instead). -->
                    <a class="icon-btn" [href]="url(f) + '?download=1'" [attr.download]="f.original_name"
                       [title]="i18n.t('Download') + ' · ' + f.original_name"
                       [attr.aria-label]="i18n.t('Download') + ' ' + f.title"><app-icon name="download" /></a>
                  } @else {
                    <!-- A study is many images: they go into a folder the reader
                         chooses, exactly as the clinic saves its own. -->
                    <button type="button" class="icon-btn" [disabled]="!!save.what()"
                            [title]="i18n.t('Save the %d images in a folder', r.files.length)"
                            [attr.aria-label]="i18n.t('Save the %d images in a folder', r.files.length) + ' · ' + f.title"
                            (click)="download(r)"><app-icon name="download-folder" /></button>
                  }
                </td>
              </tr>
            }
          </tbody>
        </table>
      </div>
    } @else {
      <p class="muted mb-0">{{ empty() }}</p>
    }
  `,
})
export class PortalFiles {
  protected i18n = inject(I18n);
  private lightbox = inject(Lightbox);
  private router = inject(Router);
  /** Saving a study's images into a folder the reader chooses. */
  protected save = inject(SaveFiles);

  readonly files = input.required<PortalFile[]>();
  /** The names of the kinds, in English as the server hands them; translated here. */
  readonly kinds = input<Record<string, string>>({});
  /** The first page shows several animals' files together, so each says whose it is. */
  readonly withPatient = input(false);
  /** What to say when the vet has shared nothing. */
  readonly empty = input('');

  protected rows = computed(() => fileRows(this.files()));
  protected readonly size = fileSize;

  protected kindLabel(kind: string): string {
    return this.kinds()[kind] ? this.i18n.t(this.kinds()[kind]) : kind;
  }

  /** The date on the document if it has one, else the day it was shared. */
  protected dayOf(file: PortalFile): string {
    return file.document_date ?? file.shared_at;
  }

  /** The file, through the portal's own logged-in route (never a public address). */
  protected url(file: PortalFile): string {
    return fileUrl(file.id);
  }

  /**
   * A study's images, saved into a folder the reader chooses — the same button
   * the clinic has on its own list (core/save-files.ts), reading the bytes
   * through the portal's own address.
   */
  protected async download(row: FileRow<PortalFile>): Promise<void> {
    await this.save.save(row.files.map(f => ({ url: this.url(f), name: savedFileName(f.original_name, f.mime) })), row.first.title);
  }

  /** The viewer with the study's images, coming back to this page. */
  protected viewerParams(row: FileRow<PortalFile>): Record<string, string> {
    return { files: row.files.map(f => f.id).join(','), return: this.router.url };
  }

  /** A picture: shown over the page, with this list's other pictures a click away. */
  protected view(file: PortalFile, event: MouseEvent): void {
    if (!file.mime.startsWith('image/') || event.ctrlKey || event.metaKey || event.shiftKey) {
      return;
    }
    event.preventDefault();
    const images = this.files().filter(f => f.mime.startsWith('image/'));
    this.lightbox.show(images.map(f => ({
      src: this.url(f), download: this.url(f) + '?download=1', filename: f.original_name, title: f.title,
    })), images.indexOf(file));
  }
}
