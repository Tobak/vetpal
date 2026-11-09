import { Directive, ElementRef, OnDestroy, OnInit, afterRenderEffect, inject, input, output } from '@angular/core';

/**
 * Horizontal scrollbar mirrored above a wide table or calendar, so it can be
 * scrolled sideways without first going to the bottom. Shown only while the
 * content is wider than the screen; follows resizes and added rows.
 */
@Directive({ selector: '[appTopScroll]' })
export class TopScroll implements OnInit, OnDestroy {
  private box = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private bar = document.createElement('div');
  private spacer = document.createElement('div');
  private observer?: ResizeObserver;

  ngOnInit(): void {
    this.bar.className = 'top-scroll';
    this.bar.setAttribute('aria-hidden', 'true');
    this.bar.appendChild(this.spacer);
    this.box.parentNode?.insertBefore(this.bar, this.box);
    // Setting an equal scrollLeft fires no event, so the two can't loop.
    this.bar.addEventListener('scroll', () => {
      if (this.box.scrollLeft !== this.bar.scrollLeft) this.box.scrollLeft = this.bar.scrollLeft;
    });
    this.box.addEventListener('scroll', () => {
      if (this.bar.scrollLeft !== this.box.scrollLeft) this.bar.scrollLeft = this.box.scrollLeft;
    });
    this.observer = new ResizeObserver(() => this.update());
    this.observer.observe(this.box);
    if (this.box.firstElementChild) this.observer.observe(this.box.firstElementChild);
    this.update();
  }

  ngOnDestroy(): void {
    this.observer?.disconnect();
    this.bar.remove();
  }

  private update(): void {
    this.spacer.style.width = this.box.scrollWidth + 'px';
    this.bar.hidden = this.box.scrollWidth <= this.box.clientWidth + 1;
    this.bar.scrollLeft = this.box.scrollLeft;
  }
}

/** Emits when the element scrolls into (or near) view: used to lazy-load more rows. */
@Directive({ selector: '[appInView]' })
export class InView implements OnInit, OnDestroy {
  readonly appInView = output<void>();
  private el = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private observer?: IntersectionObserver;

  ngOnInit(): void {
    this.observer = new IntersectionObserver(entries => {
      if (entries.some(e => e.isIntersecting)) this.appInView.emit();
    }, { rootMargin: '300px' });
    this.observer.observe(this.el);
  }

  ngOnDestroy(): void {
    this.observer?.disconnect();
  }
}

/**
 * A box that keeps digits only, whatever is typed or pasted: the phone fields
 * of the contact and support forms, as the record editor's own phone boxes do.
 */
@Directive({ selector: '[appDigitsOnly]' })
export class DigitsOnly implements OnInit {
  private input = inject<ElementRef<HTMLInputElement>>(ElementRef).nativeElement;

  ngOnInit(): void {
    this.input.addEventListener('input', () => {
      const typed = this.input.value;
      const digits = typed.replace(/\D/g, '');
      if (digits === typed) return;
      // The caret stays where it was, less whatever was dropped before it.
      const caret = this.input.selectionStart ?? typed.length;
      const kept = typed.slice(0, caret).replace(/\D/g, '').length;
      this.input.value = digits;
      this.input.setSelectionRange(kept, kept);
    });
  }
}

/**
 * How much of the navbar there is room for, measured instead of keyed to a
 * width. The bar gives up what it can before it folds: first the clinic's name
 * beside the profile icon and the roomier links (`nav-roomy`), and then, when
 * even the tight row is too wide, the whole menu goes behind the ☰
 * (`navbar-expand`, which is Bootstrap's own switch, put on the element by the
 * measurement rather than left to a breakpoint). It has to be the **unsuffixed**
 * class: every `.navbar-expand-{sm…xxl}` is written inside a `@media
 * (min-width: …)` of its own, so below that width it says nothing — and a
 * measurement that forced one of those on a phone measured a row whose menu was
 * still `display: none`, found the ~250px that was left fitted easily, and drew
 * the bar as the roomiest of the three, clinic's name and all.
 *
 * It has to be a measurement: the same menu is 230px wider in Spanish than in
 * English and 110 wider in Greek, so one width can only ever be right for one
 * language — the two it used to be keyed to (1200 and 1900) were measured for
 * the Greek bar, and a Greek clinic between them read a row that overflowed the
 * page while a Spanish one did at 1900 as well.
 *
 * The three widths are read in one synchronous block, so nothing of the forcing
 * is ever painted: the row is laid out at its own `max-content` width with each
 * state's classes on, and what is left is whether it fits the bar's own.
 */
@Directive({ selector: '[appNavBar]' })
export class NavBar implements OnInit, OnDestroy {
  /** What the bar holds: a change of it (the language, the account, the menu's tables) asks for a new measurement. */
  readonly appNavBar = input<unknown>();
  /** The state changed, so a menu left open behind the ☰ is closed with it. */
  readonly changed = output<void>();
  private nav = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private observer?: ResizeObserver;
  private room = -1;

  constructor() {
    // The labels are the measurement, so it waits until the new ones are drawn.
    afterRenderEffect(() => {
      this.appNavBar();
      this.fit(true);
    });
  }

  ngOnInit(): void {
    this.observer = new ResizeObserver(() => this.fit());
    this.observer.observe(this.nav);
    // And it is the typeface's as well: Inter is served from the site, so the
    // first measurement may be the fallback face's, which is narrower.
    document.fonts?.ready.then(() => this.fit(true));
  }

  ngOnDestroy(): void {
    this.observer?.disconnect();
  }

  /**
   * Folding changes the bar's height and nothing else, so an unforced
   * measurement whose width hasn't moved is the observer hearing its own work.
   */
  private fit(force = false): void {
    const row = this.nav.firstElementChild as HTMLElement | null;
    const room = this.nav.clientWidth;
    if (!row || (!force && room === this.room)) return;

    this.room = room;
    const was = this.nav.className;
    this.nav.classList.add('navbar-expand', 'nav-roomy');
    const roomy = this.needs(row);
    this.nav.classList.remove('nav-roomy');
    const tight = this.needs(row);
    this.nav.classList.toggle('navbar-expand', tight <= room);
    this.nav.classList.toggle('nav-roomy', roomy <= room);
    if (this.nav.className !== was) this.changed.emit();
  }

  /** How wide the one-row bar would be drawn with nothing holding it back. */
  private needs(row: HTMLElement): number {
    row.style.width = 'max-content';
    const width = row.getBoundingClientRect().width;
    row.style.width = '';

    return width;
  }
}
