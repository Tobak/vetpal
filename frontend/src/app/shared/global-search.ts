import { Component, ElementRef, HostListener, computed, inject, signal, viewChild } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { Api } from '../core/api';
import { I18n } from '../core/i18n';
import { editing } from '../core/key-nav';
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
 * **It is the box itself, and the answers hang under it** [234]. It was a
 * button that opened a panel over the page, which is what [221] built when the
 * trigger was a bare icon in a navbar with no room in it: there was nowhere to
 * type, so the typing had to happen somewhere else. [228] made the trigger the
 * design's wide field — and a field that looks exactly like a search box and
 * answers a click by dimming the page and opening a second search box is the
 * one thing it must not do. The reader aims at the box they can see. So the
 * box they can see is the box: `/` and Ctrl-K focus it, the answers drop
 * under it as the form's own comboboxes do (`shared/combobox.ts`, whose
 * manners this copies down to the `mousedown` that keeps a click from being
 * eaten by the blur), and nothing is drawn over the page at all. The old
 * worry — that a box here would have to hand its first letter on to a real
 * one — is answered by there being only one box now.
 *
 * On a phone it is still the bare icon, there being no room beside a ☰ for
 * anything else; it widens to the bar on focus and gives the row back when it
 * is left (`:focus-within` in styles.css, no JavaScript in it).
 *
 * What it is not is a list: a few of each table, in the tables' own order, with
 * every list still there — with its sorting, its filters and its paging — for
 * the questions this is too small for.
 */
@Component({
  selector: 'app-global-search',
  imports: [RouterLink, Icon],
  template: `
    <!-- The magnifier and the slash key are drawn inside the box rather than being
         parts of it: the box is an input, so what sits on it has to sit over
         it (.search-box in styles.css). The words are the placeholder, and the
         aria-label carries them whatever the width. -->
    <div class="search-box">
      <app-icon name="search" [size]="17" />
      <input #box class="search-input" type="search" role="combobox" autocomplete="off" spellcheck="false"
             aria-controls="search-hits" [attr.aria-expanded]="open()"
             [placeholder]="i18n.t('Search everything…')" [attr.aria-label]="i18n.t('Search everything…')"
             [value]="text()" (focus)="onFocus()" (input)="onType($any($event.target).value)"
             (keydown)="onKey($event)" (blur)="open.set(false)">
      <kbd aria-hidden="true">/</kbd>
    </div>
    @if (open()) {
      <!-- Under the box and the width of it, over whatever the page has there:
           a list of a few records is not a thing to dim a clinic's screen for. -->
      <ul class="search-hits" id="search-hits" role="listbox">
        @if (text().trim().length >= MIN_LENGTH) {
          @for (h of hits(); track h.table + h.id; let i = $index) {
            <li role="option" [attr.aria-selected]="i === active()">
              <!-- mousedown is where a click on a hit is lost: the box blurs
                   first, the list goes, and the click lands on the page behind
                   it. Preventing the default keeps the focus where it is and
                   leaves the click — and a middle click, and Ctrl-click —
                   exactly as they were. -->
              <a class="search-hit" [class.active]="i === active()" [routerLink]="['/records', h.table, h.id]"
                 [queryParams]="{ return: from() }" (mousedown)="$event.preventDefault()" (click)="done()">
                <span class="search-hit-label">{{ h.label }}</span>
                <small class="muted">{{ kind(h.table) }}</small>
              </a>
            </li>
          } @empty {
            <li class="search-none muted">{{ searching() ? i18n.t('Loading…') : i18n.t('Nothing found') }}</li>
          }
        } @else {
          <li class="search-none muted">{{ i18n.t('Type a name, a phone number or a code.') }}</li>
        }
      </ul>
    }
  `,
})
export class GlobalSearch {
  protected i18n = inject(I18n);
  private meta = inject(Meta);
  private api = inject(Api);
  private router = inject(Router);

  protected readonly MIN_LENGTH = MIN_LENGTH;
  /** Whether the answers are drawn: the box has the reader's cursor in it. */
  protected open = signal(false);
  protected text = signal('');
  protected hits = signal<Hit[]>([]);
  protected searching = signal(false);
  protected active = signal(0);
  /** Where the reader was when they typed, for the card's own Cancel to come back to. */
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

  protected onFocus(): void {
    this.from.set(this.router.url);
    this.open.set(true);
    this.active.set(0);
  }

  protected onType(text: string): void {
    this.text.set(text);
    this.open.set(true);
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

  /** A hit was taken: the bar goes back to what it says when nobody is searching. */
  protected done(): void {
    clearTimeout(this.timer);
    this.generation++; // nothing still on its way may land in a box that has been left
    this.text.set('');
    this.hits.set([]);
    this.searching.set(false);
    this.open.set(false);
    this.box()?.nativeElement.blur();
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
      this.open.set(true);
      if (n) this.active.set((this.active() + (e.key === 'ArrowDown' ? 1 : -1) + n) % n);
    } else if (e.key === 'Enter') {
      e.preventDefault();
      const hit = this.hits()[this.active()];
      if (hit) {
        const to = ['/records', hit.table, hit.id];
        const from = this.from();
        this.done();
        this.router.navigate(to, { queryParams: { return: from } });
      }
    } else if (e.key === 'Escape') {
      // The first Escape empties the box, the second gives the page the
      // keyboard back — a reader who mistyped wants the box, not the page.
      e.preventDefault();
      if (this.text()) {
        this.onType('');
      } else {
        this.done();
      }
    }
  }

  /**
   * `/` puts the cursor in the box from anywhere, as it does on every page
   * that has a search — but never while something is being **typed into**, or
   * a pet called «Λ/2» could not be named. That is `editing()` in
   * `core/key-nav.ts` [263], shared with Backspace-goes-back because the two
   * keys ask the same question, and no longer a list of tags here: a `select`
   * and a readonly date field (a filter's two boxes) are boxes nothing is
   * written into, so `/` used to do nothing at all from them — the key a
   * clinic reaches for most, dead on the toolbar it was reached for from.
   *
   * Ctrl-K as well, for whoever reaches for that first — and that one works
   * **while** typing, deliberately, a modifier being nobody's character.
   * Without moving the page [221]: the bar is sticky and already on the
   * screen, so there is nothing to scroll to.
   */
  @HostListener('document:keydown', ['$event'])
  protected onShortcut(e: KeyboardEvent): void {
    const slash = e.key === '/' && !e.ctrlKey && !e.metaKey && !editing(e.target);
    if (slash || (e.key.toLowerCase() === 'k' && (e.ctrlKey || e.metaKey))) {
      e.preventDefault();
      const box = this.box()?.nativeElement;
      box?.focus({ preventScroll: true });
      box?.select();
    }
  }
}
