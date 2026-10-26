import { Injectable, computed, signal } from '@angular/core';

export interface LightboxImage {
  /** Shown full size. */
  src: string;
  /** Saves the file (e.g. the attachment's ?download=1 address). */
  download: string;
  /** The name it is saved under ('' : the server's). */
  filename: string;
  /** The caption under the picture. */
  title: string;
}

/**
 * Pictures opened over the page (shared/lightbox.ts, placed once in app.html)
 * instead of a new tab: `lightbox.show(images, index)`; with several,
 * ‹ › (or the arrow keys) step through them.
 */
@Injectable({ providedIn: 'root' })
export class Lightbox {
  readonly images = signal<LightboxImage[]>([]);
  readonly index = signal(0);
  readonly current = computed(() => this.images()[this.index()] ?? null);

  show(images: LightboxImage[], index = 0): void {
    this.images.set(images);
    this.index.set(index);
  }

  step(by: number): void {
    const n = this.images().length;
    if (n > 1) this.index.update(i => (i + by + n) % n);
  }

  close(): void {
    this.images.set([]);
  }
}
