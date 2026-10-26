import { AfterViewInit, Component, computed, inject } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { HOW_TO, HowToSection, shotUrl } from '../core/how-to';
import { I18n } from '../core/i18n';
import { Lightbox } from '../core/lightbox';

/**
 * /how-to (#section) — the user guide: each part of VetPal with its steps,
 * tips and screenshots (in the guide's language: Greek ones for Greek, the
 * English interface otherwise), which open full size in the lightbox.
 * Content: core/how-to.ts; screenshots: public/how-to.
 */
@Component({
  selector: 'app-how-to-page',
  template: `
    <div class="toolbar">
      <h1 class="h3">{{ i18n.t('How to') }}</h1>
    </div>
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
            @if (s.shots.length) {
              <div class="howto-shots">
                @for (shot of s.shots; track shot.name; let i = $index) {
                  <figure class="howto-shot" [class.wide]="shot.wide">
                    <button type="button" class="howto-shot-btn" (click)="zoom(s, i)" [attr.aria-label]="shot.caption">
                      <img [src]="url(shot.name)" [alt]="shot.caption" loading="lazy" width="1366" [attr.height]="shot.wide ? 330 : 860">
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

  /** The section's screenshots in the lightbox, starting at the one clicked. */
  protected zoom(section: HowToSection, index: number): void {
    this.lightbox.show(section.shots.map(s => ({
      src: this.url(s.name), download: this.url(s.name), filename: `vetpal-${s.name}.webp`, title: s.caption,
    })), index);
  }
}
