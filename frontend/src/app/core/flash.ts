import { Injectable, inject, signal } from '@angular/core';
import { NavigationEnd, Router } from '@angular/router';
import { filter } from 'rxjs';

export interface FlashMessage {
  kind: 'success' | 'danger' | 'warning';
  text: string;
}

/** How long the message is read before it goes away by itself. */
const SHOWN_FOR_MS = 6000;

/** The fade at the end of that (keep in step with .flash-leaving in styles.css). */
const FADE_MS = 400;

/**
 * A one-time message shown after a navigation ("Record P035 created."). It
 * fades out by itself after SHOWN_FOR_MS on the page it was meant for, and
 * the close button or a page change that isn't the one it was waiting for
 * takes it away sooner.
 */
@Injectable({ providedIn: 'root' })
export class Flash {
  readonly message = signal<FlashMessage | null>(null);

  /** The last moments, while the box is fading out. */
  readonly leaving = signal(false);

  private keepForNext = false;
  private timers: ReturnType<typeof setTimeout>[] = [];

  constructor() {
    inject(Router).events.pipe(filter(e => e instanceof NavigationEnd)).subscribe(() => {
      if (this.keepForNext) {
        // The page it was meant for: it is read from here, so time it from here.
        this.keepForNext = false;
        this.countDown();
      } else {
        this.close();
      }
    });
  }

  /** Show `text` on the page the app is about to navigate to. */
  next(text: string, kind: FlashMessage['kind'] = 'success'): void {
    this.stopCountDown();
    this.leaving.set(false);
    this.message.set({ kind, text });
    this.keepForNext = true;
    // Nothing follows when the message is about something done in place
    // (an upload, an SMS, a dragged appointment), so it is already counting.
    this.countDown();
  }

  /** Take it away now: the close button, or a page change that doesn't carry it. */
  close(): void {
    this.stopCountDown();
    this.leaving.set(false);
    this.message.set(null);
  }

  private countDown(): void {
    this.stopCountDown();
    this.timers = [
      setTimeout(() => this.leaving.set(true), SHOWN_FOR_MS),
      setTimeout(() => this.close(), SHOWN_FOR_MS + FADE_MS),
    ];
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
