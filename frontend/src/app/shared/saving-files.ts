import { Component, inject } from '@angular/core';
import { I18n } from '../core/i18n';
import { SaveFiles } from '../core/save-files';

/**
 * How a set of files being saved is going — a DICOM study's images, written
 * one by one into the folder the reader chose (core/save-files.ts).
 *
 * It is drawn above both file lists, the clinic's (shared/attachments.ts) and
 * the owners' portal's (portal/portal-files.ts), so the two can't come to say
 * it differently; it draws nothing at all while nothing is being saved.
 */
@Component({
  selector: 'app-saving-files',
  template: `
    @if (save.what(); as what) {
      <div class="attach-progress">
        <div class="progress" role="progressbar" [attr.aria-valuenow]="save.percent()" aria-valuemin="0" aria-valuemax="100"
             [attr.aria-label]="i18n.t('Saving %s…', what)">
          <div class="progress-bar" [style.width.%]="save.percent()"></div>
        </div>
        <small class="muted text-nowrap">{{ i18n.t('%d of %d files', save.done(), save.total()) }}</small>
        <button type="button" class="btn btn-sm btn-outline-secondary" (click)="save.cancel()" [disabled]="save.cancelling()">
          {{ i18n.t('Cancel') }}
        </button>
      </div>
    }
  `,
})
export class SavingFiles {
  protected i18n = inject(I18n);
  protected save = inject(SaveFiles);
}
