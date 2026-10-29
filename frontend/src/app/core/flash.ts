import { Injectable, signal } from '@angular/core';

export interface FlashMessage {
  kind: 'success' | 'danger' | 'warning';
  text: string;
}

/** How long the message is read before it goes away by itself. */
const SHOWN_FOR_MS = 6000;

/** The fade at the end of that (keep in step with .flash-leaving in styles.css). */
const FADE_MS = 400;

/**
 * A message about what the app has just done ("Record P035 created."), shown
 * in the bar under the header.
 *
 * It lives SHOWN_FOR_MS from the moment it is set and then fades out, and that
 * is the whole of its life: the navigation a save makes right after setting it
 * carries it onto the page it lands on, as it always did, but nothing restarts
 * the clock, so a message can never be older than its few seconds wherever the
 * reader has gone meanwhile. The close button takes it away sooner.
 */
@Injectable({ providedIn: 'root' })
export class Flash {
  readonly message = signal<FlashMessage | null>(null);

  /** The last moments, while the box is fading out. */
  readonly leaving = signal(false);

  private timers: ReturnType<typeof setTimeout>[] = [];

  /**
   * Show `text`: on the page the app is about to navigate to after a save, or
   * where it stands for something done in place (an upload, an SMS, a dragged
   * appointment).
   */
  next(text: string, kind: FlashMessage['kind'] = 'success'): void {
    this.stopCountDown();
    this.leaving.set(false);
    this.message.set({ kind, text });
    this.timers = [
      setTimeout(() => this.leaving.set(true), SHOWN_FOR_MS),
      setTimeout(() => this.close(), SHOWN_FOR_MS + FADE_MS),
    ];
  }

  /** Take it away now (the close button). */
  close(): void {
    this.stopCountDown();
    this.leaving.set(false);
    this.message.set(null);
  }

  private stopCountDown(): void {
    this.timers.forEach(clearTimeout);
    this.timers = [];
  }
}

/** A "return to" URL from the query string, only if it is a page of this app. */
export function safeReturn(url: string | null | undefined, fallback: string): string {
  return url && url.startsWith('/') && !url.startsWith('//') && !url.includes('\\') ? url : fallback;
}
