import { ChangeDetectionStrategy, Component, ElementRef, HostListener, computed, effect, inject, input, model, signal, viewChild } from '@angular/core';
import { I18n } from '../core/i18n';

/**
 * Date field with its own mini calendar, in the app's language. (The
 * browser's <input type="date"> calendar always follows the browser/OS
 * language, so it can't be translated.) Weeks start on Monday; month and
 * weekday names come from Intl in the current UI language.
 *
 * `value` is "YYYY-MM-DD" or null. The box also accepts typed dates:
 * 21/10/2026, 21.10.2026 or 2026-10-21. With `min` / `max` (YYYY-MM-DD)
 * the days outside can't be picked or typed (a sterilization date not before birth).
 */
@Component({
  selector: 'app-date-picker',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div class="datepicker">
      <!-- **A date is picked and not typed** [261]. The box is readonly, so it is
           the calendar's way in and its answer, and never a second way of saying
           the same thing in a format that has to be guessed at. It is still
           focused, still tabbed to, still a stop for the arrows and still opened
           by Enter or by a click: readonly takes the typing and nothing else.
           (No backticks in here — the template is one.) -->
      <input #box class="form-control" [class.form-control-sm]="small()" type="text" autocomplete="off" readonly
             [id]="inputId()" [required]="required()" [attr.aria-label]="ariaLabel() || null" [title]="ariaLabel()"
             [placeholder]="placeholder()" [value]="shown()" aria-haspopup="dialog" [attr.aria-expanded]="open()"
             (click)="toggle()" (keydown)="onBoxKey($event)">
      @if (open()) {
        <div class="datepicker-popup" role="dialog" [attr.aria-label]="heading().title" (keydown)="onGridKey($event)">
          <!-- **Nothing in here is a tab stop** [262]. The month is driven by the
               arrows and by nothing else, so Tab is left meaning what it means
               outside: it closes the month and goes on to whatever follows the
               field. Every button in the popup carries tabindex="-1" for that —
               the days and the cells always did, and these five (‹, the title, ›,
               Today, Clear) were the five presses that stood between a date field
               and the next field on the card. The mouse keeps all of them. -->
          <div class="datepicker-head">
            <button type="button" class="btn btn-sm btn-light" tabindex="-1" (click)="page(-1)" [attr.aria-label]="heading().prev" [title]="heading().prev">‹</button>
            @if (view() === 'years') {
              <strong>{{ heading().title }}</strong>
            } @else {
              <!-- Days → choose the month; months → choose the year. -->
              <button type="button" class="btn btn-sm btn-link datepicker-title" tabindex="-1" (click)="zoomOut()" [title]="heading().zoom">{{ heading().title }}</button>
            }
            <button type="button" class="btn btn-sm btn-light" tabindex="-1" (click)="page(1)" [attr.aria-label]="heading().next" [title]="heading().next">›</button>
          </div>
          @if (view() === 'months') {
            <div class="datepicker-cells" role="grid">
              @for (mo of months(); track mo.index) {
                <button type="button" class="datepicker-cell" tabindex="-1" [class.focus]="mo.index === cursorMonth()"
                        [class.selected]="mo.selected" [class.today]="mo.current" (click)="chooseMonth(mo.index)">{{ mo.name }}</button>
              }
            </div>
          } @else if (view() === 'years') {
            <div class="datepicker-cells" role="grid">
              @for (y of years(); track y.year) {
                <button type="button" class="datepicker-cell" tabindex="-1" [class.focus]="y.year === cursorYear()"
                        [class.selected]="y.selected" [class.today]="y.current" (click)="chooseYear(y.year)">{{ y.year }}</button>
              }
            </div>
          } @else {
          <table class="datepicker-grid" role="grid">
            <thead><tr>@for (w of weekdays(); track $index) { <th scope="col" [attr.abbr]="w.long">{{ w.short }}</th> }</tr></thead>
            <tbody>
              @for (week of weeks(); track $index) {
                <tr>
                  @for (d of week; track d.date) {
                    <td>
                      <button type="button" class="datepicker-day" tabindex="-1" [attr.data-date]="d.date"
                              [class.other]="!d.inMonth" [class.today]="d.date === today" [class.selected]="d.date === value()"
                              [class.focus]="d.date === cursor()" [attr.aria-selected]="d.date === value()"
                              [attr.aria-current]="d.date === today ? 'date' : null" [attr.aria-label]="d.label"
                              [disabled]="!allowed(d.date)" (click)="pick(d.date)">{{ d.day }}</button>
                    </td>
                  }
                </tr>
              }
            </tbody>
          </table>
          }
          <div class="datepicker-foot">
            @if (allowed(today)) {
              <button type="button" class="btn btn-sm btn-link" tabindex="-1" (click)="pick(today)">{{ i18n.t('Today') }}</button>
            }
            @if (!required() && value()) {
              <button type="button" class="btn btn-sm btn-link text-danger" tabindex="-1" (click)="pick(null)">{{ i18n.t('Clear') }}</button>
            }
          </div>
        </div>
      }
    </div>
  `,
})
export class DatePicker {
  protected i18n = inject(I18n);
  private host = inject<ElementRef<HTMLElement>>(ElementRef);

  readonly value = model<string | null>(null);
  readonly required = input(false);
  readonly small = input(false);
  readonly inputId = input<string | null>(null);
  readonly ariaLabel = input('');
  /** The earliest and latest day that can be chosen (YYYY-MM-DD), or null for no limit. */
  readonly min = input<string | null>(null);
  readonly max = input<string | null>(null);

  /** Whether a day (YYYY-MM-DD, which compares as text) is within min and max. */
  protected allowed(date: string): boolean {
    return (!this.min() || date >= this.min()!) && (!this.max() || date <= this.max()!);
  }

  private box = viewChild.required<ElementRef<HTMLInputElement>>('box');
  protected open = signal(false);
  /** The highlighted day while the calendar is open (keyboard focus). */
  protected cursor = signal(ymd(new Date()));
  protected readonly today = ymd(new Date());

  private locale = computed(() => ({ en: 'en-GB', el: 'el-GR', es: 'es-ES', it: 'it-IT' })[this.i18n.lang()]);

  /** The value as shown in the box, e.g. "21 Οκτ 2026". */
  protected shown = computed(() => {
    const v = this.value();
    return v ? new Intl.DateTimeFormat(this.locale(), { day: 'numeric', month: 'short', year: 'numeric' }).format(parse(v)) : '';
  });

  protected placeholder = computed(() => ({ en: 'dd/mm/yyyy', el: 'ηη/μμ/εεεε', es: 'dd/mm/aaaa', it: 'gg/mm/aaaa' })[this.i18n.lang()]);

  /** What the calendar shows: the days of a month, the months of a year, or a page of 12 years. */
  protected view = signal<'days' | 'months' | 'years'>('days');
  protected cursorYear = computed(() => parse(this.cursor()).getFullYear());
  protected cursorMonth = computed(() => parse(this.cursor()).getMonth());
  /** First year of the 12-year page containing the cursor, e.g. 2016 for 2016–2027. */
  private yearPageStart = computed(() => Math.floor(this.cursorYear() / YEARS_PER_PAGE) * YEARS_PER_PAGE);

  /** Heading text and the labels of its buttons, per view. */
  protected heading = computed(() => {
    const t = (s: string) => this.i18n.t(s);
    switch (this.view()) {
      case 'years':
        return { title: `${this.yearPageStart()} – ${this.yearPageStart() + YEARS_PER_PAGE - 1}`, prev: t('Previous years'), next: t('Next years'), zoom: '' };
      case 'months':
        return { title: String(this.cursorYear()), prev: t('Previous year'), next: t('Next year'), zoom: t('Choose year') };
      default:
        return {
          title: capitalise(new Intl.DateTimeFormat(this.locale(), { month: 'long', year: 'numeric' }).format(parse(this.cursor()))),
          prev: t('Previous month'), next: t('Next month'), zoom: t('Choose month'),
        };
    }
  });

  /** The 12 months of the cursor's year, named in the UI language. */
  protected months = computed(() => {
    const fmt = new Intl.DateTimeFormat(this.locale(), { month: 'short' });
    const chosen = this.value() ? parse(this.value()!) : null;
    const now = new Date();
    return Array.from({ length: 12 }, (_, index) => ({
      index,
      name: capitalise(fmt.format(new Date(2024, index, 1)).replace('.', '')),
      selected: !!chosen && chosen.getFullYear() === this.cursorYear() && chosen.getMonth() === index,
      current: now.getFullYear() === this.cursorYear() && now.getMonth() === index,
    }));
  });

  /** A page of 12 years around the cursor's year. */
  protected years = computed(() => {
    const chosen = this.value() ? parse(this.value()!).getFullYear() : null;
    const now = new Date().getFullYear();
    return Array.from({ length: YEARS_PER_PAGE }, (_, i) => {
      const year = this.yearPageStart() + i;
      return { year, selected: year === chosen, current: year === now };
    });
  });

  /** Monday … Sunday, short and long names. */
  protected weekdays = computed(() => {
    const short = new Intl.DateTimeFormat(this.locale(), { weekday: 'short' });
    const long = new Intl.DateTimeFormat(this.locale(), { weekday: 'long' });
    return Array.from({ length: 7 }, (_, i) => {
      const d = new Date(2024, 0, 1 + i); // 1 Jan 2024 was a Monday
      return { short: capitalise(short.format(d).replace('.', '')), long: long.format(d) };
    });
  });

  /** Six weeks (Monday-first) covering the cursor's month. */
  protected weeks = computed(() => {
    const c = parse(this.cursor());
    const first = new Date(c.getFullYear(), c.getMonth(), 1);
    const start = addDays(first, -((first.getDay() + 6) % 7));
    const label = new Intl.DateTimeFormat(this.locale(), { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
    return Array.from({ length: 6 }, (_, w) => Array.from({ length: 7 }, (_, i) => {
      const d = addDays(start, w * 7 + i);
      return { date: ymd(d), day: d.getDate(), inMonth: d.getMonth() === c.getMonth(), label: label.format(d) };
    }));
  });

  constructor() {
    // Opening shows the days of the chosen date's month (or today's).
    effect(() => {
      if (this.open()) {
        this.cursor.set(this.value() ?? this.today);
        this.view.set('days');
      }
    });
  }

  /** ‹ / ›: a month, a year or 12 years back or forward, depending on the view. */
  protected page(by: number): void {
    if (this.view() === 'days') this.shiftMonth(by);
    else this.shiftMonth(by * (this.view() === 'months' ? 12 : 12 * YEARS_PER_PAGE));
  }

  /** The heading: from days to months, from months to years. */
  protected zoomOut(): void {
    this.setView(this.view() === 'days' ? 'months' : 'years');
  }

  protected chooseYear(year: number): void {
    this.shiftMonth((year - this.cursorYear()) * 12);
    this.setView('months');
  }

  protected chooseMonth(month: number): void {
    this.shiftMonth(month - this.cursorMonth());
    this.setView('days');
  }

  /**
   * **Changing the view puts the focus back on the box first** [280]. Every
   * view is drawn by an `@if` of its own, so the button that was clicked to
   * leave a view — the heading, a month, a year — is **destroyed** by the
   * change it asked for. A click focuses a button in Chrome (`tabindex="-1"`
   * takes it out of the tab order, not out of the mouse's reach), and the
   * focus of a removed element falls to the body: `onFocusOut` [259] then
   * reads that, rightly, as the reader having left the field, and closes the
   * calendar. So choosing a year closed it instead of showing that year's
   * months, and choosing a month closed it instead of showing that month —
   * the two presses the year view exists for were the two that shut it.
   *
   * The box is where the focus belongs while the calendar is open anyway: it
   * is what the reader opened, it is what `onBoxKey` hands every key to, and
   * it is inside the host, so nothing is read as leaving. `preventScroll`
   * because the calendar hangs off the box and moving the page under it would
   * be a second thing nobody asked for.
   */
  private setView(view: 'days' | 'months' | 'years'): void {
    this.box().nativeElement.focus({ preventScroll: true });
    this.view.set(view);
  }

  protected toggle(): void {
    this.open.update(o => !o);
  }

  protected pick(date: string | null): void {
    if (date !== null && !this.allowed(date)) return; // a day outside min / max (Enter on it)
    this.value.set(date);
    this.open.set(false);
    this.box().nativeElement.setCustomValidity('');
    this.box().nativeElement.focus();
  }

  protected shiftMonth(by: number): void {
    const c = parse(this.cursor());
    const target = new Date(c.getFullYear(), c.getMonth() + by, 1);
    const day = Math.min(c.getDate(), new Date(target.getFullYear(), target.getMonth() + 1, 0).getDate());
    this.cursor.set(ymd(new Date(target.getFullYear(), target.getMonth(), day)));
  }

  /**
   * **Enter opens the month, and nothing else does** [260] — the dropdown's
   * rule (shared/combobox.ts) for the other box a clinic arrows past all day.
   * ↓ used to open it, which made a date field the same trap a dropdown was:
   * stepping down a card sprang a calendar open over the page, and every
   * further ↓ was that calendar's. ↑/↓ are the page's here now.
   *
   * Enter opens it whatever is in the box, where it used to open it only on an
   * empty one — a date already typed is exactly what a reader wants the month
   * drawn around, and «the key does nothing on a field that has an answer» is
   * not a rule anybody could guess. Once it is open the grid has every key
   * (`onGridKey`), the month being the top thing on the screen.
   */
  protected onBoxKey(e: KeyboardEvent): void {
    if (this.open()) this.onGridKey(e);
    else if (e.key === 'Enter' && !e.altKey) {
      e.preventDefault(); // never the form's submit: the field is being answered
      this.open.set(true);
    }
  }

  /**
   * Keyboard, per view. Days: arrows ±1 day / ±1 week, PageUp/Down ±1 month
   * (with Shift ±1 year). Months and years (4 per row): arrows ±1 / ±4,
   * PageUp/Down ±1 year / ±12 years. Enter picks (and zooms in); Escape goes
   * back a level, then closes.
   *
   * **The month is the arrows' and Tab is the way out** [262]: nothing inside
   * it is a tab stop any more, so Tab closes it and the focus goes on to the
   * next field as it would from any box, and Delete or Backspace empties a
   * field that may be empty — the one thing the foot's Clear could do that no
   * arrow can, and Tab was the only way anybody reached it.
   *
   * What a reader loses with those five tab stops is the month and year
   * **views**: the title that zooms out to them is a button and no key opens
   * it. Nothing is out of reach by it — ←/→/↑/↓ walk the days, PageUp/Down the
   * months and Shift+PageUp/Down the years, so any date in any year can be
   * got to — and Escape still steps back out of a view the mouse zoomed into.
   */
  protected onGridKey(e: KeyboardEvent): void {
    const view = this.view();
    const arrows: Record<string, number> = view === 'days'
      ? { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }
      : { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -GRID_COLUMNS, ArrowDown: GRID_COLUMNS };
    const handled = () => e.preventDefault();

    if (e.key in arrows) {
      handled();
      if (view === 'days') this.cursor.set(ymd(addDays(parse(this.cursor()), arrows[e.key])));
      else this.shiftMonth(arrows[e.key] * (view === 'months' ? 1 : 12));
    } else if (e.key === 'PageUp' || e.key === 'PageDown') {
      handled();
      const dir = e.key === 'PageUp' ? -1 : 1;
      if (view === 'days') this.shiftMonth(dir * (e.shiftKey ? 12 : 1));
      else this.page(dir);
    } else if (e.key === 'Enter') {
      handled();
      if (view === 'years') this.chooseYear(this.cursorYear());
      else if (view === 'months') this.chooseMonth(this.cursorMonth());
      else this.pick(this.cursor());
    } else if (e.key === 'Escape') {
      handled();
      if (view === 'years') this.setView('months');
      else if (view === 'months') this.setView('days');
      else {
        this.open.set(false);
        this.box().nativeElement.focus();
      }
    } else if (e.key === 'Tab') {
      // **Tab is the way out** [262]: the month closes and the focus goes on to
      // whatever follows the field. Deliberately **not** `handled()` — the move
      // itself is the browser's, exactly as it is from any other box, and all
      // this does is get the month out of the way first. Shift+Tab leaves
      // backwards by the same rule, nothing here being worth asking about.
      this.open.set(false);
    } else if ((e.key === 'Delete' || e.key === 'Backspace') && !this.required()) {
      // The one thing the foot could do that no arrow can [262]: Clear was
      // reachable only by Tab, and Tab is now the way out, so the key every
      // field is emptied with does it here. A required field has no Clear to
      // offer and keeps the key for nothing.
      handled();
      this.pick(null);
    }
  }

  /** Clicking anywhere else closes the calendar. */
  @HostListener('document:mousedown', ['$event'])
  protected onDocumentMouseDown(e: MouseEvent): void {
    if (this.open() && !this.host.nativeElement.contains(e.target as Node)) {
      this.open.set(false);
    }
  }

  /**
   * **And so does the focus leaving the field** [259]. A click elsewhere closed
   * it and Escape closed it, but Tab or an arrow out of the box left the month
   * hanging over a page the reader had already moved on from — and that cost
   * more than it looks, because `.datepicker-popup` is one of the things the
   * keyboard stands clear of (`core/key-nav.ts`'s `OVER`): a calendar nobody
   * could see went on answering **every arrow in the app** until something was
   * clicked. So the one key that was meant to leave the field was also the one
   * that stopped the arrows working at all.
   *
   * Asked on the frame after, not in the event: `focusout` is dispatched before
   * the focus has landed, so `relatedTarget` is empty for everything that is
   * not a tab stop and only `activeElement` afterwards tells the truth. Picking
   * a day moves the focus **inside** the host (its cells are focusable, with
   * `tabindex="-1"`), so this does nothing on the way through and `pick()` goes
   * on closing it as it always did.
   */
  @HostListener('focusout')
  protected onFocusOut(): void {
    if (!this.open()) return;
    requestAnimationFrame(() => {
      if (this.open() && !this.host.nativeElement.contains(document.activeElement)) this.open.set(false);
    });
  }
}

/** Years per page in the year view, and cells per row in the month/year views. */
const YEARS_PER_PAGE = 12;
const GRID_COLUMNS = 4;

function parse(s: string): Date {
  const [y, m, d] = s.split('-').map(Number);
  return new Date(y, m - 1, d);
}

function ymd(d: Date): string {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function addDays(d: Date, n: number): Date {
  const out = new Date(d);
  out.setDate(out.getDate() + n);
  return out;
}

function capitalise(s: string): string {
  return s.charAt(0).toLocaleUpperCase() + s.slice(1);
}
