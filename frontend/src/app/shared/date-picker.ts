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
      <input #box class="form-control" [class.form-control-sm]="small()" type="text" autocomplete="off"
             [id]="inputId()" [required]="required()" [attr.aria-label]="ariaLabel() || null" [title]="ariaLabel()"
             [placeholder]="placeholder()" [value]="shown()" aria-haspopup="dialog" [attr.aria-expanded]="open()"
             (click)="toggle()" (keydown)="onBoxKey($event)" (change)="onTyped(box.value)">
      @if (open()) {
        <div class="datepicker-popup" role="dialog" [attr.aria-label]="heading().title" (keydown)="onGridKey($event)">
          <div class="datepicker-head">
            <button type="button" class="btn btn-sm btn-light" (click)="page(-1)" [attr.aria-label]="heading().prev" [title]="heading().prev">‹</button>
            @if (view() === 'years') {
              <strong>{{ heading().title }}</strong>
            } @else {
              <!-- Days → choose the month; months → choose the year. -->
              <button type="button" class="btn btn-sm btn-link datepicker-title" (click)="zoomOut()" [title]="heading().zoom">{{ heading().title }}</button>
            }
            <button type="button" class="btn btn-sm btn-light" (click)="page(1)" [attr.aria-label]="heading().next" [title]="heading().next">›</button>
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
              <button type="button" class="btn btn-sm btn-link" (click)="pick(today)">{{ i18n.t('Today') }}</button>
            }
            @if (!required() && value()) {
              <button type="button" class="btn btn-sm btn-link text-danger" (click)="pick(null)">{{ i18n.t('Clear') }}</button>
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
    this.view.update(v => (v === 'days' ? 'months' : 'years'));
  }

  protected chooseYear(year: number): void {
    this.shiftMonth((year - this.cursorYear()) * 12);
    this.view.set('months');
  }

  protected chooseMonth(month: number): void {
    this.shiftMonth(month - this.cursorMonth());
    this.view.set('days');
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

  /** Typed into the box: accept dd/mm/yyyy, dd.mm.yyyy, dd-mm-yyyy or yyyy-mm-dd. */
  protected onTyped(text: string): void {
    const t = text.trim();
    if (t === this.shown()) return;
    if (t === '') {
      this.value.set(null);
      return;
    }
    const iso = /^(\d{4})-(\d{1,2})-(\d{1,2})$/.exec(t);
    const dmy = /^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$/.exec(t);
    const [y, m, d] = iso ? [+iso[1], +iso[2], +iso[3]] : dmy ? [+dmy[3], +dmy[2], +dmy[1]] : [0, 0, 0];
    const date = new Date(y, m - 1, d);
    const valid = y > 0 && date.getFullYear() === y && date.getMonth() === m - 1 && date.getDate() === d;
    const box = this.box().nativeElement;
    if (!valid) {
      box.setCustomValidity(this.i18n.t('Invalid date'));
    } else if (this.min() && ymd(date) < this.min()!) {
      box.setCustomValidity(this.i18n.t('Not before %s', this.min()!));
    } else if (this.max() && ymd(date) > this.max()!) {
      box.setCustomValidity(this.i18n.t('Not after %s', this.max()!));
    } else {
      this.value.set(ymd(date));
      box.setCustomValidity('');
      return;
    }
    box.reportValidity();
  }

  protected onBoxKey(e: KeyboardEvent): void {
    if ((e.key === 'ArrowDown' || e.key === 'Enter' && !this.open()) && !e.altKey) {
      if (e.key === 'ArrowDown' || !this.box().nativeElement.value) {
        e.preventDefault();
        this.open.set(true);
      }
    } else if (this.open()) {
      this.onGridKey(e);
    }
  }

  /**
   * Keyboard, per view. Days: arrows ±1 day / ±1 week, PageUp/Down ±1 month
   * (with Shift ±1 year). Months and years (4 per row): arrows ±1 / ±4,
   * PageUp/Down ±1 year / ±12 years. Enter picks (and zooms in); Escape goes
   * back a level, then closes.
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
      if (view === 'years') this.view.set('months');
      else if (view === 'months') this.view.set('days');
      else {
        this.open.set(false);
        this.box().nativeElement.focus();
      }
    }
  }

  /** Clicking anywhere else closes the calendar. */
  @HostListener('document:mousedown', ['$event'])
  protected onDocumentMouseDown(e: MouseEvent): void {
    if (this.open() && !this.host.nativeElement.contains(e.target as Node)) {
      this.open.set(false);
    }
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
