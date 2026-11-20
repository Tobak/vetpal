import { AfterViewInit, Component, computed, inject, signal } from '@angular/core';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { HOW_TO, HowToSection, shotUrl } from '../core/how-to';
import { I18n } from '../core/i18n';
import { Lightbox } from '../core/lightbox';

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
export class HowToPage implements AfterViewInit {
  protected i18n = inject(I18n);
  private lightbox = inject(Lightbox);
  private route = inject(ActivatedRoute);

  protected sections = computed(() => HOW_TO[this.i18n.lang()] ?? HOW_TO.en);

  /** /how-to#files opens at that section. */
  ngAfterViewInit(): void {
    const id = this.route.snapshot.fragment;
    if (id) setTimeout(() => document.getElementById(id)?.scrollIntoView());
  }

  protected go(event: Event, id: string): void {
    event.preventDefault();
    document.getElementById(id)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    history.replaceState(history.state, '', `${location.pathname}${location.search}#${id}`);
  }

  protected url(name: string): string {
    return shotUrl(this.i18n.lang(), name);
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

  /** That one didn't load: the figure goes, so no broken picture is drawn. */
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
