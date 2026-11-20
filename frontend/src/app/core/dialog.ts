import { Injectable, signal } from '@angular/core';
import type { IconName } from '../shared/icons';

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
  /** The other answer's label, where «Cancel» is not what it is (default: «Cancel»). */
  cancel?: string;
  /**
   * The round mark's icon (default: the bin, which is what a confirmation here
   * has always been about). A question that is **not** about undoing something
   * says so with its own: the portal's «shall we tell you» wears the bell.
   */
  icon?: IconName;
  /** A destructive action: red button and icon. */
  danger?: boolean;
  /** Boxes to tick along with the answer (telling the owner an appointment is off). */
  choices?: ConfirmChoice[];
  /** The heading over them. */
  choicesTitle?: string;
}

/** One box in the question; `checked` opens it ticked. */
export interface ConfirmChoice {
  key: string;
  label: string;
  checked?: boolean;
  /**
   * A heading of its own over this box, for a question asking about two
   * people at once — the owner (under `choicesTitle`) and the vet.
   */
  heading?: string;
}

/** Confirmed or not, and which boxes were ticked (none when it was cancelled). */
export interface ConfirmAnswer {
  ok: boolean;
  picked: string[];
}

interface OpenDialog extends ConfirmOptions {
  resolve: (answer: ConfirmAnswer) => void;
}

/**
 * Confirmations in the app's own dialog (shared/confirm-dialog.ts, placed
 * once in app.html) instead of the browser's confirm(): `await
 * dialog.confirm({...})` is true when confirmed, false when cancelled.
 *
 * A question can carry boxes to tick as well (`choices`): `await
 * dialog.ask({...})` then says both what was answered and what was ticked —
 * whether the owner is to be told that their appointment is off.
 */
@Injectable({ providedIn: 'root' })
export class Dialog {
  readonly open = signal<OpenDialog | null>(null);
  /** The keys ticked in the question on screen. */
  readonly picked = signal<string[]>([]);

  confirm(options: ConfirmOptions): Promise<boolean> {
    return this.ask(options).then(answer => answer.ok);
  }

  ask(options: ConfirmOptions): Promise<ConfirmAnswer> {
    this.open()?.resolve({ ok: false, picked: [] }); // a newer question replaces an unanswered one
    this.picked.set((options.choices ?? []).filter(c => c.checked).map(c => c.key));
    return new Promise(resolve => this.open.set({ ...options, resolve }));
  }

  /** Tick or untick one of the boxes. */
  toggle(key: string): void {
    this.picked.update(picked => (picked.includes(key) ? picked.filter(k => k !== key) : [...picked, key]));
  }

  close(ok: boolean): void {
    const dialog = this.open();
    this.open.set(null);
    dialog?.resolve({ ok, picked: ok ? this.picked() : [] });
  }
}
