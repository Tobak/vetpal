import { AfterViewInit, Component, computed, inject } from '@angular/core';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { Auth } from '../core/auth';
import { FAQ } from '../core/faq';
import { I18n } from '../core/i18n';

/**
 * /faq (#question) — the frequently asked questions, linked from the footer
 * and from the top of the How to guide. Content: core/faq.ts, written out per
 * language as the terms are.
 *
 * Public, beside /terms and for the same reason: the questions a practice
 * asks before it has an account (what it costs, whose the records are) are
 * the ones most worth answering. Each answer is a <details>, so the page reads
 * as a list of questions and opens only the one asked; /faq#export opens and
 * scrolls to that one. «More in the guide» is drawn only for a reader who is
 * signed in — the guide is behind the login, and the link would only bounce a
 * stranger to it. Help & feedback (/support) is linked under the answer that
 * sends the reader there and at the foot of the page, for everybody: the
 * guard takes a reader who is not signed in to sign in and back to it.
 */
@Component({
  selector: 'app-faq-page',
  imports: [RouterLink],
  template: `
    <div class="toolbar">
      <h1 class="h3">{{ i18n.t('Frequently asked questions') }}</h1>
    </div>
    <article class="faq card card-body">
      <p class="faq-intro">
        {{ faq().intro }}
        @if (auth.user()) {
          <a routerLink="/how-to">{{ i18n.t('Every step is in the How to guide') }} →</a>
        }
      </p>
      @for (item of faq().items; track item.id) {
        <details class="faq-item" [id]="item.id" [open]="item.id === opened">
          <summary>{{ item.q }}</summary>
          @for (p of item.a; track $index) { <p>{{ p }}</p> }
          @if (item.support || (item.guide && auth.user())) {
            <p class="faq-links">
              @if (item.support) { <a routerLink="/support">{{ i18n.t('Help & feedback') }} →</a> }
              @if (item.guide && auth.user()) { <a routerLink="/how-to" [fragment]="item.guide">{{ i18n.t('More in the guide') }} →</a> }
            </p>
          }
        </details>
      }
      <!-- The question nobody wrote down: asked under Help & feedback, where the
           answer comes back on the same page. Offered to every reader — one who
           is not signed in is taken to sign in and then on to it. -->
      <p class="faq-more">{{ i18n.t('Didn’t find your answer?') }} <a routerLink="/support">{{ i18n.t('Help & feedback') }} →</a></p>
    </article>
  `,
})
export class FaqPage implements AfterViewInit {
  protected i18n = inject(I18n);
  protected auth = inject(Auth);
  private route = inject(ActivatedRoute);

  protected faq = computed(() => FAQ[this.i18n.lang()] ?? FAQ.en);

  /** The question the address names (/faq#export), drawn open. */
  protected opened = this.route.snapshot.fragment;

  ngAfterViewInit(): void {
    const id = this.opened;
    if (id) setTimeout(() => document.getElementById(id)?.scrollIntoView());
  }
}
