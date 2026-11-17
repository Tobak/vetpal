import { Component, computed, effect, inject, input, signal, untracked } from '@angular/core';
import { Api, BACKEND, apiErrors } from '../core/api';
import { Dialog } from '../core/dialog';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { Lightbox } from '../core/lightbox';
import { AttachmentList, attachmentUrl } from './attachments';
import { Icon } from './icons';

/**
 * The patient's photo on their card: shown (click: full size in the lightbox),
 * added, changed or removed. The server shrinks it to 800 px.
 */
@Component({
  selector: 'app-patient-photo',
  imports: [Icon],
  template: `
    <figure class="patient-photo">
      @if (src(); as src) {
        <a [href]="src" target="_blank" rel="noopener" [title]="i18n.t('Photo')" (click)="view(src, $event)">
          <img [src]="src" [alt]="i18n.t('Photo')" width="180" height="180">
        </a>
      } @else {
        <!-- No photo yet: the brand's own paw, faint, where the animal's face will be.
             Drawn by the icon component and not by favicon.svg [231] — the mark in
             that file is now a paw **in a mint tile**, and a tile at .45 opacity is a
             green square in a dashed box rather than the watermark this wants. -->
        <div class="patient-photo-empty" [class.loading]="!loaded()"><app-icon name="paw" [size]="64" /></div>
      }
      @if (credit(); as c) {
        <!-- Freely licensed photos (CC BY / BY-SA) must name their author and licence. -->
        <small class="photo-credit">
          {{ i18n.t('Photo:') }}
          @if (c.url) {
            <a [href]="c.url" target="_blank" rel="noopener noreferrer">{{ c.source }}</a>
          } @else {
            {{ c.source }}
          }
        </small>
      }
      <figcaption>
        <label class="btn btn-outline-secondary btn-sm mb-0" [class.disabled]="busy()">
          {{ photoId() ? i18n.t('Change photo') : i18n.t('Add photo') }}
          <input type="file" class="visually-hidden" accept="image/jpeg,image/png,image/webp" [disabled]="busy()"
                 (change)="upload($any($event.target))">
        </label>
        @if (photoId()) {
          <button type="button" class="btn btn-outline-danger btn-sm" [disabled]="busy()" (click)="remove()">{{ i18n.t('Remove') }}</button>
        }
      </figcaption>
    </figure>
  `,
})
export class PatientPhoto {
  protected i18n = inject(I18n);
  private api = inject(Api);
  private flash = inject(Flash);
  private dialog = inject(Dialog);
  private lightbox = inject(Lightbox);

  readonly patientId = input.required<string>();
  protected photoId = signal<number | null>(null);
  protected credit = signal<{ source: string; url: string | null } | null>(null);
  protected loaded = signal(false);
  protected busy = signal(false);
  private maxMb = 20;
  /** The photo's address; its ID in the query makes a replaced photo load anew. */
  protected src = computed(() => {
    const id = this.photoId();
    return id ? `${BACKEND}/api/patients/${encodeURIComponent(this.patientId())}/photo?v=${id}` : null;
  });

  constructor() {
    effect(() => {
      const patient = this.patientId();
      untracked(async () => {
        // `only=photo`: the photo, where it came from and the upload limits,
        // without the patient's files — this block needs none of them, and on
        // an animal with a few X-rays behind it the list it used to read was
        // 165 rows and 101 kB, every time the card opened, for a thumbnail.
        const r = await this.api.get<AttachmentList>(`patients/${encodeURIComponent(patient)}/attachments`,
          { only: 'photo' }, true);
        this.photoId.set(r.photo);
        this.credit.set(r.photo_source);
        this.maxMb = r.max_mb;
        this.loaded.set(true);
      });
    });
  }

  protected view(src: string, event: MouseEvent): void {
    if (event.ctrlKey || event.metaKey || event.shiftKey) return; // still a new tab
    event.preventDefault();
    const title = this.i18n.t('Photo');
    this.lightbox.show([{ src, download: attachmentUrl(this.photoId()!) + '?download=1', filename: '', title }]);
  }

  protected async upload(input: HTMLInputElement): Promise<void> {
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    if (file.size > this.maxMb * 1024 * 1024) {
      this.flash.next(this.i18n.t('%s: the file is larger than %d MB', file.name, this.maxMb), 'danger');
      return;
    }
    const body = new FormData();
    body.append('file', file);
    this.busy.set(true);
    try {
      const r = await this.api.post<{ message: string; data: { id: number } }>(`patients/${encodeURIComponent(this.patientId())}/photo`, body);
      this.photoId.set(r.data.id);
      this.credit.set(null); // the clinic's own photo now
      this.flash.next(r.message);
    } catch (e) {
      this.flash.next(apiErrors(e)[0], 'danger');
    } finally {
      this.busy.set(false);
    }
  }

  protected async remove(): Promise<void> {
    if (!(await this.dialog.confirm({ title: this.i18n.t('Remove the photo?'), confirm: this.i18n.t('Remove'), danger: true }))) return;
    try {
      const r = await this.api.delete<{ message: string }>(`patients/${encodeURIComponent(this.patientId())}/photo`);
      this.photoId.set(null);
      this.credit.set(null);
      this.flash.next(r.message);
    } catch (e) {
      this.flash.next(apiErrors(e)[0], 'danger');
    }
  }
}
