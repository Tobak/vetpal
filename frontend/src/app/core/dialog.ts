import { Injectable, signal } from '@angular/core';

export interface ConfirmOptions {
  /** The question, e.g. «Διαγραφή της εγγραφής O034;». */
  title: string;
  /** What it is about (a record's name, a file's name…). */
  message?: string;
  /** What else goes with it, one line each («2 Ασθενείς», «1 αρχείο»). */
  details?: string[];
  /** The heading over the details (default: «This will also delete:»). */
  detailsTitle?: string;
  /** The confirming button's label. */
  confirm: string;
  /** A destructive action: red button and icon. */
  danger?: boolean;
}

interface OpenDialog extends ConfirmOptions {
  resolve: (ok: boolean) => void;
}

/**
 * Confirmations in the app's own dialog (shared/confirm-dialog.ts, placed
 * once in app.html) instead of the browser's confirm(): `await
 * dialog.confirm({...})` is true when confirmed, false when cancelled.
 */
@Injectable({ providedIn: 'root' })
export class Dialog {
  readonly open = signal<OpenDialog | null>(null);

  confirm(options: ConfirmOptions): Promise<boolean> {
    this.open()?.resolve(false); // a newer question replaces an unanswered one
    return new Promise(resolve => this.open.set({ ...options, resolve }));
  }

  close(ok: boolean): void {
    const dialog = this.open();
    this.open.set(null);
    dialog?.resolve(ok);
  }
}
