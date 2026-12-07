import { AfterViewInit, Component, computed, inject, OnDestroy, signal } from '@angular/core';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api } from '../core/api';
import { Auth } from '../core/auth';
import { HOW_TO, HOW_TO_MENU, HowToSection, shotUrl } from '../core/how-to';
import { I18n } from '../core/i18n';
import { Lightbox } from '../core/lightbox';
import { ThemeChoice } from '../core/theme';

/**
 * /how-to (#section) — the user guide: each part of VetPal with its steps,
 * tips and screenshots (in the guide's language: Greek ones for Greek, the
 * English interface otherwise), which open full size in the lightbox.
 * Content: core/how-to.ts; screenshots: public/how-to.
 *
 * A screenshot that isn't there is left out, caption and all, rather than
 * drawn as a broken picture: the words are the guide and they stand on their
 * own, while a shot is retaken by a script someone has to run
 * (scripts/how-to-shots.mjs). So a section written before its shot was taken
 * reads as if it simply hasn't got one, and gains it the moment the file
 * appears — with no third place to keep the two in step.
 *
 * In the dark theme the dark set is shown (public/how-to/dark), and a dark
 * shot that isn't there falls back to the light one before the figure goes:
 * a light picture is still the right picture, only a brighter one.
 */
@Component({
  selector: 'app-how-to-page',
  imports: [RouterLink],
  template: `
    <div class="toolbar">
      <h1 class="h3">{{ i18n.t('How to') }}</h1>
    </div>
    <!-- The short answers beside the long ones: a question the guide answers in
         ten steps is often asked in one line, and the FAQ is that line. -->
    <p class="howto-faq">{{ i18n.t('Looking for a quick answer?') }} <a routerLink="/faq">{{ i18n.t('Frequently asked questions') }} →</a></p>
    <!-- The quick start, put away from the dashboard and brought back here: the
         account holder's, as the card is (shared/quick-start.ts). -->
    @if (auth.user()?.is_owner && !auth.user()?.quick_start) {
      <p class="howto-faq">{{ i18n.t('Setting up a new practice?') }}
        <button type="button" class="btn btn-link p-0 align-baseline" (click)="showQuickStart()">{{ i18n.t('Show the quick start on the dashboard') }} →</button></p>
    }
    <div class="howto">
      <nav class="howto-toc" [attr.aria-label]="i18n.t('Contents')">
        <strong>{{ i18n.t('Contents') }}</strong>
        <ol>
          @for (s of sections(); track s.id) {
            <li><a [href]="'#' + s.id" (click)="go($event, s.id)">{{ s.title }}</a></li>
          }
        </ol>
      </nav>
      <div class="howto-body">
        @for (s of sections(); track s.id; let n = $index) {
          <section class="howto-section card card-body" [id]="s.id">
            <h2 class="h5"><span class="howto-num">{{ n + 1 }}</span>{{ s.title }}</h2>
            <!-- Where it is on the rail, as links that open it (core/how-to.ts's HOW_TO_MENU). -->
            @if (menu[s.id]; as ways) {
              <p class="howto-menu">
                <span class="howto-menu-label">{{ i18n.t('In the menu') }}</span>
                @for (w of ways; track w.link) {
                  <a [routerLink]="w.link">
                    @for (label of w.trail; track $index; let last = $last) {
                      <span>{{ i18n.t(label) }}</span>
                      @if (!last) { <span class="howto-menu-sep" aria-hidden="true">›</span> }
                    }
                  </a>
                }
              </p>
            }
            <p class="howto-intro">{{ s.intro }}</p>
            <ol class="howto-steps">
              @for (step of s.steps; track $index) { <li>{{ step }}</li> }
            </ol>
            @for (tip of s.tips ?? []; track $index) {
              <p class="howto-tip"><strong>{{ i18n.t('Tip') }}</strong> {{ tip }}</p>
            }
            @if (shown(s); as shots) {
              <div class="howto-shots">
                @for (shot of shots; track shot.name; let i = $index) {
                  <figure class="howto-shot">
                    <!-- The page's own shape (1760×900) is what the box is kept for while
                         the picture is on its way: a shot clipped to one row or to the
                         menu's column is its own shape, and .howto-shot img holds every
                         one of them to the same height once it is here. -->
                    <button type="button" class="howto-shot-btn" (click)="zoom(shots, i)" [attr.aria-label]="shot.caption">
                      <img [src]="url(shot.name)" [alt]="shot.caption" loading="lazy" width="1760" height="900"
                           (error)="lost(shot.name)">
                    </button>
                    <figcaption>{{ shot.caption }}</figcaption>
                  </figure>
                }
              </div>
            }
          </section>
        }
      </div>
    </div>
  `,
})
export class HowToPage implements AfterViewInit, OnDestroy {
  protected i18n = inject(I18n);
  protected auth = inject(Auth);
  private api = inject(Api);
  private router = inject(Router);
  private lightbox = inject(Lightbox);
  private route = inject(ActivatedRoute);
  private theme = inject(ThemeChoice);

  protected sections = computed(() => HOW_TO[this.i18n.lang()] ?? HOW_TO.en);
  protected readonly menu = HOW_TO_MENU;

  /** Brings the quick start back and goes to the dashboard it is drawn on. */
  protected async showQuickStart(): Promise<void> {
    await this.api.post('quick-start/show');
    this.auth.user.update(u => (u ? { ...u, quick_start: true } : u));
    void this.router.navigate(['/']);
  }

  /** /how-to#files opens at that section — and stays there (pin()). */
  ngAfterViewInit(): void {
    const id = this.route.snapshot.fragment;
    if (id) setTimeout(() => this.pin(id));
  }

  ngOnDestroy(): void {
    this.unpin();
  }

  protected go(event: Event, id: string): void {
    event.preventDefault();
    this.unpin();
    document.getElementById(id)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    history.replaceState(history.state, '', `${location.pathname}${location.search}#${id}`);
    // Pinned once the glide is over: a correction during it would cut it short.
    const settle = () => { window.removeEventListener('scrollend', settle); clearTimeout(late); this.pin(id); };
    const late = setTimeout(settle, 1200); // no scrollend (older Safari), or nothing to scroll
    window.addEventListener('scrollend', settle);
  }

  /**
   * Keeps section `id` at the top of the screen while the page grows around
   * it. Scrolling to it once is not enough: the screenshots load lazily, and a
   * shot that is not the page's own shape (a clipped row, the menu's column)
   * comes in taller than the box held for it, so every one above the section
   * that loads pushes it further down — by two thousand pixels for #import,
   * which left it at the foot of the page or off it. So it is scrolled to
   * again whenever the guide changes size, until the reader takes over (a
   * wheel, a touch, a key, a click) or PIN_MS has gone by.
   */
  private pin(id: string): void {
    this.unpin();
    const target = document.getElementById(id);
    const body = document.querySelector('.howto-body');
    if (!target) return;
    const at = () => target.scrollIntoView({ block: 'start' });
    at();
    if (!body || typeof ResizeObserver === 'undefined') return;
    const watch = new ResizeObserver(at);
    watch.observe(body);
    const quit = () => this.unpin();
    const timer = setTimeout(quit, HowToPage.PIN_MS);
    for (const e of HowToPage.TAKE_OVER) window.addEventListener(e, quit, { passive: true });
    this.unpinning = () => {
      watch.disconnect();
      clearTimeout(timer);
      for (const e of HowToPage.TAKE_OVER) window.removeEventListener(e, quit);
    };
  }

  private unpin(): void {
    this.unpinning?.();
    this.unpinning = undefined;
  }

  private unpinning?: () => void;
  private static readonly PIN_MS = 8000;
  private static readonly TAKE_OVER = ['wheel', 'touchstart', 'keydown', 'mousedown'] as const;

  /** The dark shot in the dark theme, unless it has already failed to load. */
  protected url(name: string): string {
    const lang = this.i18n.lang();
    if (this.theme.theme() === 'dark') {
      const dark = shotUrl(lang, name, true);
      if (!this.lostShots().has(dark)) return dark;
    }
    return shotUrl(lang, name);
  }

  /**
   * The section's screenshots, without the ones that aren't there (by address,
   * so a shot missing in one language doesn't take the other's away). Null
   * rather than an empty list: an empty one is still true to a template.
   */
  protected shown(section: HowToSection): HowToSection['shots'] | null {
    const gone = this.lostShots();
    const shots = section.shots.filter(s => !gone.has(this.url(s.name)));

    return shots.length ? shots : null;
  }

  /**
   * That one didn't load: a dark shot gives way to the light one (url()), and
   * a light one takes the figure with it, so no broken picture is drawn.
   */
  protected lost(name: string): void {
    const url = this.url(name);
    this.lostShots.update(gone => (gone.has(url) ? gone : new Set(gone).add(url)));
  }

  /** The section's screenshots in the lightbox, starting at the one clicked. */
  protected zoom(shots: HowToSection['shots'], index: number): void {
    this.lightbox.show(shots.map(s => ({
      src: this.url(s.name), download: this.url(s.name), filename: `vetpal-${s.name}.webp`, title: s.caption,
    })), index);
  }

  private lostShots = signal<ReadonlySet<string>>(new Set());
}
