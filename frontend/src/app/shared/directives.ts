import { Directive, ElementRef, OnDestroy, OnInit, inject, output } from '@angular/core';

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
