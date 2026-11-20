import { AfterViewInit, Component, OnDestroy, computed, effect, inject } from '@angular/core';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { Auth } from '../core/auth';
import { FAQ } from '../core/faq';
import { I18n } from '../core/i18n';
import { seemsSignedOutHere } from '../core/login-address';
import { portalSite } from '../core/portal-host';
import { foldDetails } from '../shared/details-fold';

/** How the answers (core/faq.ts) write the portal's address, in all four languages. */
const PORTAL_NAME = 'portal.vetpal.net';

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
 * sends the reader there and at the foot of the page for a reader who is
 * signed in; a stranger is given the contact form there instead, the one
 * way in that needs no account.
 *
 * **And a stranger reads it in the login screens' colours**: it is reached
 * from the login's footer, and a white page between two green ones says it
 * is somewhere else. The card is a `.login-screen` and `<html>` carries
 * `faq-address` (styles.css, beside `.login-address`) — by the session and
 * not by the address, so a clinic opening the FAQ from its own footer keeps
 * its app's colours. Put on before the first frame from a guess, as a login's
 * colours are (core/login-address.ts's `seemsSignedIn`, boot.js), and put
 * right here once the server has said.
 */
@Component({
  selector: 'app-faq-page',
  imports: [RouterLink],
  template: `
    <div class="toolbar">
      <h1 class="h3">{{ i18n.t('Frequently asked questions') }}</h1>
    </div>
    <article class="faq card card-body" [class.login-screen]="signedOut()">
      <p class="faq-intro">
        {{ faq().intro }}
        @if (auth.user()) {
          <a routerLink="/how-to">{{ i18n.t('Every step is in the How to guide') }} →</a>
        }
      </p>
      @for (item of faq().items; track item.id) {
        <details class="faq-item" [id]="item.id" [open]="item.id === opened">
          <summary (click)="toggle($event)">{{ item.q }}</summary>
          <div class="faq-answer">
            <!-- An address named in an answer is a link to it (linked()): the
                 text is cut around it and each piece interpolated, never parsed. -->
            @for (p of item.a; track $index) {
              <p>@for (part of linked(p); track $index) {@if (part.href) {<a [href]="part.href">{{ part.text }}</a>} @else {{{ part.text }}}}</p>
            }
            @if (item.support || (item.guide && auth.user())) {
              <p class="faq-links">
                @if (item.support) {
                  @if (signedOut()) { <a routerLink="/contact">{{ i18n.t('Contact us') }} →</a> }
                  @else { <a routerLink="/support">{{ i18n.t('Help & feedback') }} →</a> }
                }
                @if (item.guide && auth.user()) { <a routerLink="/how-to" [fragment]="item.guide">{{ i18n.t('More in the guide') }} →</a> }
              </p>
            }
          </div>
        </details>
      }
      <!-- The question nobody wrote down: asked under Help & feedback, where the
           answer comes back on the same page — or, without an account, on the
           contact form. -->
      <p class="faq-more">{{ i18n.t('Didn’t find your answer?') }}
        @if (signedOut()) { <a routerLink="/contact">{{ i18n.t('Contact us') }} →</a> }
        @else { <a routerLink="/support">{{ i18n.t('Help & feedback') }} →</a> }
      </p>
    </article>
  `,
})
export class FaqPage implements AfterViewInit, OnDestroy {
  protected i18n = inject(I18n);
  protected auth = inject(Auth);
  private route = inject(ActivatedRoute);

  protected faq = computed(() => FAQ[this.i18n.lang()] ?? FAQ.en);

  /**
   * The portal where this deployment serves it (live: portal.vetpal.net) — at
   * its **login**, where an owner asks for their link, which is what the
   * answer tells them to do. Its front page would only send a stranger on
   * there with a second page load, drawn in the portal's colours between the
   * two greens. `from=faq` has it draw its logo as the FAQ does (boot.js).
   */
  private portal = `${portalSite('login')}?from=faq`;

  /** An answer cut around the portal's name, which becomes a link to the portal. */
  protected linked(text: string): { text: string; href?: string }[] {
    return text.split(PORTAL_NAME).flatMap((piece, i) =>
      i === 0 ? [{ text: piece }] : [{ text: PORTAL_NAME, href: this.portal }, { text: piece }]);
  }

  /**
   * Signed out — known, or until the server has said, guessed from what this
   * browser was last (core/login-address.ts): the colours are on before the
   * first frame, and waiting for the answer would draw a white card on the
   * green, or a green card at a clinic.
   */
  protected signedOut = computed(() => {
    const user = this.auth.user();
    return user === undefined ? this.guess : user === null;
  });

  /** Read as the page is made, while <html> still wears the page left's classes. */
  private guess = seemsSignedOutHere();

  constructor() {
    // A public route has no guard to ask the server who is reading, so the
    // session would stay «not checked yet» for a stranger arriving from the
    // login — and nothing below would know to be the login's. Asked here; a
    // clinic already signed in has been read, and this asks nothing.
    void this.auth.check();
    effect(() => document.documentElement.classList.toggle('faq-address', this.signedOut()));
  }

  ngOnDestroy(): void {
    document.documentElement.classList.remove('faq-address');
  }

  /** The question the address names (/faq#export), drawn open. */
  protected opened = this.route.snapshot.fragment;

  /** An answer eases open and shut rather than appearing (shared/details-fold.ts). */
  protected toggle = foldDetails;

  ngAfterViewInit(): void {
    const id = this.opened;
    if (id) setTimeout(() => document.getElementById(id)?.scrollIntoView());
  }
}
