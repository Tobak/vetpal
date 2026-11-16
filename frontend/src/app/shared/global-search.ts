import { Component, ElementRef, HostListener, computed, inject, signal, viewChild } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { Api } from '../core/api';
import { I18n } from '../core/i18n';
import { Meta } from '../core/meta';
import { Icon } from './icons';

/** One record found: the table it is in, its code, and the name a list shows it by. */
interface Hit {
  table: string;
  id: string;
  label: string;
}

/** Below this nothing is asked: the server's own floor (App\Services\SearchService). */
const MIN_LENGTH = 2;

/** Long enough that a name is not four questions, short enough to feel like none. */
const WAIT_MS = 250;

/**
 * One box for the whole clinic: the pets, their owners, the appointments and
 * the materials matching what is typed, each opening its own card. Until now
 * finding a record began with choosing its list, which is two clicks before
 * the first letter — and a clinic with the phone in its hand is the commonest
 * reader of all.
 *
 * It is a **button that opens a panel** rather than a box sitting in the
 * navbar: that bar is already full enough that between 1200 and 1400px it
 * tightens its links and drops the user's name to stay on one row ([139]), and
 * a box wide enough to read a pet and its owner in would have pushed the Greek
 * menu onto a third row. An icon costs nothing, the panel gets the width of
 * the screen, and `/` opens it from anywhere without the mouse.
 *
 * What it is not is a list: a few of each table, in the tables' own order, with
 * every list still there — with its sorting, its filters and its paging — for
 * the questions this is too small for.
 */
@Component({
  selector: 'app-global-search',
  imports: [RouterLink, Icon],
  template: `
    <button type="button" class="btn btn-outline-secondary btn-sm search-open" [attr.aria-expanded]="open()"
            [attr.aria-label]="i18n.t('Search everything…')" [title]="i18n.t('Search everything…') + ' (/)'"
            (click)="$event.stopPropagation(); show()">
      <app-icon name="search" />
    </button>
    @if (open()) {
      <!-- Over the page, near the top: it is a way in, so it stands where a
           reader is already looking rather than in the middle of the screen. -->
      <div class="dialog-backdrop search-backdrop" (click)="close()">
        <div class="search-palette" role="dialog" [attr.aria-label]="i18n.t('Search everything…')" (click)="$event.stopPropagation()">
          <input #box class="form-control" type="search" role="combobox" autocomplete="off"
                 aria-controls="search-hits" [attr.aria-expanded]="hits().length > 0"
                 [placeholder]="i18n.t('Search everything…')" [attr.aria-label]="i18n.t('Search everything…')"
                 [value]="text()" (input)="onType($any($event.target).value)" (keydown)="onKey($event)">
          @if (text().length >= MIN_LENGTH) {
            <ul class="search-hits" id="search-hits" role="listbox">
              @for (h of hits(); track h.table + h.id; let i = $index) {
                <li role="option" [attr.aria-selected]="i === active()">
                  <a class="search-hit" [class.active]="i === active()" [routerLink]="['/records', h.table, h.id]"
                     [queryParams]="{ return: from() }" (click)="close()">
                    <span class="search-hit-label">{{ h.label }}</span>
                    <small class="muted">{{ kind(h.table) }}</small>
                  </a>
                </li>
              } @empty {
                <li class="search-none muted">{{ searching() ? i18n.t('Loading…') : i18n.t('Nothing found') }}</li>
              }
            </ul>
          } @else {
            <p class="search-none muted mb-0">{{ i18n.t('Type a name, a phone number or a code.') }}</p>
          }
        </div>
      </div>
    }
  `,
})
export class GlobalSearch {
  protected i18n = inject(I18n);
  private meta = inject(Meta);
  private api = inject(Api);
  private router = inject(Router);

  protected readonly MIN_LENGTH = MIN_LENGTH;
  protected open = signal(false);
  protected text = signal('');
  protected hits = signal<Hit[]>([]);
  protected searching = signal(false);
  protected active = signal(0);
  /** Where the reader was when they opened it, for the card's own Cancel to come back to. */
  protected from = signal('');

  private box = viewChild<ElementRef<HTMLInputElement>>('box');
  /** Which question the answers on screen belong to: a slower one can't overwrite a newer. */
  private generation = 0;
  private timer?: ReturnType<typeof setTimeout>;

  /** The word for the kind of record a hit is, out of the table's own metadata. */
  protected kind = (table: string): string => {
    const singular = this.meta.table(table)?.singular;

    return singular ? this.i18n.t(singular) : table;
  };

  protected show(): void {
    this.from.set(this.router.url);
    this.open.set(true);
    this.text.set('');
    this.hits.set([]);
    this.active.set(0);
    // After the panel is in the page, and without moving it [221]: the panel
    // is over the page and the page under it stays where the reader left it.
    setTimeout(() => this.box()?.nativeElement.focus({ preventScroll: true }));
  }

  protected close(): void {
    clearTimeout(this.timer);
    this.generation++; // nothing still on its way may land in a closed panel
    this.open.set(false);
    this.searching.set(false);
  }

  protected onType(text: string): void {
    this.text.set(text);
    this.active.set(0);
    clearTimeout(this.timer);
    if (text.trim().length < MIN_LENGTH) {
      this.generation++;
      this.hits.set([]);
      this.searching.set(false);

      return;
    }
    this.searching.set(true);
    this.timer = setTimeout(() => this.ask(text.trim()), WAIT_MS);
  }

  private async ask(q: string): Promise<void> {
    const gen = ++this.generation;
    try {
      // In the background: a question asked letter by letter must never raise
      // the loading screen over the page behind it.
      const r = await this.api.get<{ hits: Hit[] }>('search', { q }, true);
      if (gen !== this.generation) return;
      this.hits.set(r.hits);
      this.active.set(0);
    } catch {
      if (gen === this.generation) this.hits.set([]);
    } finally {
      if (gen === this.generation) this.searching.set(false);
    }
  }

  protected onKey(e: KeyboardEvent): void {
    const n = this.hits().length;
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      if (n) this.active.set((this.active() + (e.key === 'ArrowDown' ? 1 : -1) + n) % n);
    } else if (e.key === 'Enter') {
      e.preventDefault();
      const hit = this.hits()[this.active()];
      if (hit) {
        this.close();
        this.router.navigate(['/records', hit.table, hit.id], { queryParams: { return: this.from() } });
      }
    }
  }

  /**
   * `/` opens it from anywhere, as it does on every page that has a search —
   * but never while something is being typed into, or a pet called «Λ/2» could
   * not be named. Ctrl-K as well, for whoever reaches for that first.
   */
  @HostListener('document:keydown', ['$event'])
  protected onShortcut(e: KeyboardEvent): void {
    if (this.open()) {
      if (e.key === 'Escape') this.close();

      return;
    }
    const target = e.target as HTMLElement | null;
    const typing = !!target?.closest('input, textarea, select, [contenteditable="true"]');
    if ((e.key === '/' && !typing && !e.ctrlKey && !e.metaKey) || (e.key.toLowerCase() === 'k' && (e.ctrlKey || e.metaKey))) {
      e.preventDefault();
      this.show();
    }
  }
}
