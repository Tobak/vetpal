import { Injectable, signal } from '@angular/core';

const KEY = 'vetpal.sections';

/**
 * Which parts of a record's card the user has folded away, kept in this
 * browser (`vetpal.sections`: 'patients.Health' → false), so a card opens the
 * way they left it. Only the parts they have folded or unfolded themselves are
 * stored; every other one follows the page's own default (shared/section.ts),
 * so a new section needs no stored value.
 */
@Injectable({ providedIn: 'root' })
export class Sections {
  private state = signal<Record<string, boolean>>(read());

  /** Whether that part is open: as the user left it, else the page's default. */
  open(key: string, fallback: boolean): boolean {
    return this.state()[key] ?? fallback;
  }

  set(key: string, open: boolean): void {
    const next = { ...this.state(), [key]: open };
    this.state.set(next);
    localStorage.setItem(KEY, JSON.stringify(next));
  }
}

/** What was stored, ignoring anything else there (a hand-edited or older value). */
function read(): Record<string, boolean> {
  try {
    const saved: unknown = JSON.parse(localStorage.getItem(KEY) ?? '{}');
    const out: Record<string, boolean> = {};
    for (const [key, open] of Object.entries(saved && typeof saved === 'object' ? saved : {})) {
      if (typeof open === 'boolean') out[key] = open;
    }
    return out;
  } catch {
    return {};
  }
}
