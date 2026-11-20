import { AfterViewInit, Component, computed, inject } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { I18n } from '../core/i18n';
import { PORTAL_HELP } from '../core/portal-help';
import { foldDetails } from '../shared/details-fold';

/**
 * /portal/help (#part) — **how the portal is used**, for the owner, from
 * «Help» in the portal's menu (portal/portal-shell.ts). Content:
 * core/portal-help.ts, written out per language as the FAQ is.
 *
 * Drawn as the FAQ is (pages/faq-page.ts, the same `.faq` card and classes):
 * a list of headings, each a <details> that eases open (shared/details-fold.ts),
 * so the page reads as the list of things one can do here and opens only the
 * one asked about; /portal/help#requests opens and scrolls to that one.
 * Behind the portal's sign-in with the rest of the shell: an owner who cannot
 * sign in yet is told how on the sign-in card itself.
 */
@Component({
  selector: 'app-portal-help-page',
  template: `
    <h1 class="h3 mb-3">{{ i18n.t('Help') }}</h1>
    <article class="faq card card-body">
      <p class="faq-intro">{{ help().intro }}</p>
      @for (s of help().sections; track s.id) {
        <details class="faq-item" [id]="s.id" [open]="s.id === opened">
          <summary (click)="toggle($event)">{{ s.title }}</summary>
          <div class="faq-answer">
            @for (p of s.body; track $index) { <p>{{ p }}</p> }
          </div>
        </details>
      }
    </article>
  `,
})
export class PortalHelpPage implements AfterViewInit {
  protected i18n = inject(I18n);
  private route = inject(ActivatedRoute);

  protected help = computed(() => PORTAL_HELP[this.i18n.lang()] ?? PORTAL_HELP.en);

  /** The part the address names (/portal/help#requests), drawn open. */
  protected opened = this.route.snapshot.fragment;

  /** A part eases open and shut rather than appearing. */
  protected toggle = foldDetails;

  ngAfterViewInit(): void {
    const id = this.opened;
    if (id) setTimeout(() => document.getElementById(id)?.scrollIntoView());
  }
}
