import { Injectable, inject, signal } from '@angular/core';
import { NavigationEnd, Router } from '@angular/router';
import { filter } from 'rxjs';

export interface FlashMessage {
  kind: 'success' | 'danger' | 'warning';
  text: string;
}

/**
 * A one-time message shown after a navigation ("Record P035 created.") and
 * cleared by the navigation after that.
 */
@Injectable({ providedIn: 'root' })
export class Flash {
  readonly message = signal<FlashMessage | null>(null);
  private keepForNext = false;

  constructor() {
    inject(Router).events.pipe(filter(e => e instanceof NavigationEnd)).subscribe(() => {
      if (this.keepForNext) {
        this.keepForNext = false;
      } else {
        this.message.set(null);
      }
    });
  }

  /** Show `text` on the page the app is about to navigate to. */
  next(text: string, kind: FlashMessage['kind'] = 'success'): void {
    this.message.set({ kind, text });
    this.keepForNext = true;
  }
}

/** A "return to" URL from the query string, only if it is a page of this app. */
export function safeReturn(url: string | null | undefined, fallback: string): string {
  return url && url.startsWith('/') && !url.startsWith('//') && !url.includes('\\') ? url : fallback;
}
