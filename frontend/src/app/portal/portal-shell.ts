import { Component, inject, signal } from '@angular/core';
import { RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';
import { leaving } from '../core/arrive';
import { Dialog } from '../core/dialog';
import { Flash } from '../core/flash';
import { I18n, Lang } from '../core/i18n';
import { Install } from '../core/install';
import { PortalAuth, goToPortalLogin } from '../core/portal-auth';
import { Push } from '../core/push';
import { LangSwitch } from '../shared/lang-switch';
import { ThemeSwitch } from '../shared/theme-switch';
import { Icon } from '../shared/icons';
import { ScrollTop } from '../shared/scroll-top';

/**
 * The owners' portal's own top, and the only `router-outlet` its pages hang
 * off.
 *
 * It is a top of its own rather than the app's: the clinic's navbar is a menu
 * of work — the calendar, the lists, the books — and every one of its entries
 * would be a door painted on a wall for a reader who is a client and not a
 * clinic. So the portal's routes are drawn bare (`data.bare`, read by app.ts)
 * and this stands in: who is signed in, the three pages there are (their
 * animals, their details, and how the portal is used), the language, and the
 * way out.
 *
 * The theme and the language are a pair in the top right corner and stay there
 * at every width: below the width the bar fits on one line, the stylesheet
 * (`.portal-switches`, `.portal-break`) keeps them on the **first** line with
 * the logo and sends the menu, the name and the way out to a second, instead of
 * letting them wrap into the middle of the bar. They are read before they are
 * looked for — an owner who cannot read the page is looking for the flag — and
 * a control that moves about the header is one that has to be found each time.
 *
 * The flash bar is the app's own (core/flash.ts), drawn here because the app's
 * — which lives inside the top this page does without — is left off with it.
 */
@Component({
  selector: 'app-portal-shell',
  imports: [Icon, LangSwitch, ThemeSwitch, ScrollTop, RouterLink, RouterLinkActive, RouterOutlet],
  template: `
    <div class="portal-top">
      <div class="portal-bar">
        <a class="portal-brand" routerLink="/portal">
          <img class="logo" src="favicon.svg?v=6" alt="" width="28" height="28">VetPal
        </a>
        <nav class="portal-nav" [attr.aria-label]="i18n.t('Menu')">
          <a routerLink="/portal" routerLinkActive="active" [routerLinkActiveOptions]="{ exact: true }">{{ i18n.t('My animals') }}</a>
          <a routerLink="/portal/settings" routerLinkActive="active">{{ i18n.t('My details') }}</a>
          <a routerLink="/portal/help" routerLinkActive="active">{{ i18n.t('Help') }}</a>
        </nav>
        <!-- Their own name is the way to their own page, as the clinic's navbar
             carries the account's: the reader who wonders what we hold about
             them points at themselves, not at a menu entry. -->
        <a class="portal-who" routerLink="/portal/settings" routerLinkActive="active" [title]="i18n.t('My details')"
           [attr.aria-label]="i18n.t('My details') + ': ' + (auth.user()?.name ?? '')">
          <app-icon name="user" />
          <span>{{ auth.user()?.name }}</span>
        </a>
        <!-- Adding VetPal to the home screen [207]. Not drawn in the installed
             app, where it would offer a thing already done, and not drawn where
             it could do nothing — core/install.ts decides both. It sits before
             «Sign out» because it is an offer and that is a way out. -->
        @if (install.offered()) {
          <button type="button" class="btn btn-primary btn-sm" [disabled]="installing()" (click)="addToHomeScreen()">
            {{ i18n.t('Install the app') }}
          </button>
        }
        <button type="button" class="btn btn-outline-secondary btn-sm" (click)="signOut()">{{ i18n.t('Sign out') }}</button>
        <!-- The language, the one piece the clinic's navbar and the portal's own
             public pages draw as well (shared/lang-switch.ts), with the theme
             beside it on its left — the pair the portal's two public pages draw
             in that same order and in that same corner, and the stylesheet keeps
             them in it whatever the width does to the rest of the bar. -->
        <div class="portal-switches">
          <app-theme-switch />
          <app-lang-switch (chosen)="keepLang($event)" />
        </div>
        <span class="portal-break" aria-hidden="true"></span>
      </div>
      <!-- The first-visit ask, on the browsers that will not prompt from a page
           load (Safari, and so every browser on an iPhone; Firefox). The button
           is the user gesture those two want — core/push.ts says why. It is
           never shown after an answer, and until one is given it is drawn on
           every start, because a line at the top of an app that was opened
           and closed again asked the reader nothing [217]. -->
      @if (push.offer()) {
        <div class="flash flash-ask" role="status">
          <span>{{ i18n.t('Shall we let you know here when your clinic books, moves or cancels an appointment?') }}</span>
          <button type="button" class="btn btn-sm btn-primary" (click)="turnOnNotifications()">{{ i18n.t('Yes, tell me') }}</button>
          <button type="button" class="btn btn-sm btn-outline-secondary" (click)="push.dismissOffer()">{{ i18n.t('Not now') }}</button>
        </div>
      }
      @if (flash.message(); as f) {
        <div class="flash flash-{{ f.kind }}" [class.flash-leaving]="flash.leaving()" role="status" aria-live="polite">
          <span>{{ i18n.t(f.text) }}</span>
          <button type="button" class="btn-close" [attr.aria-label]="i18n.t('Close')" (click)="flash.close()"></button>
        </div>
      }
    </div>
    <!-- The pages, in the box .app-main gives up on a portal route [223]: the
         top above is the window's width as the clinic's navbar is, so the cap
         and the gutter it used to take from .app-main are taken here instead,
         off the same container-xxl, so the two cannot drift. (No backticks in
         this comment: the template is a template literal and they end it.) -->
    <div class="portal-page container-xxl">
      <router-outlet />
    </div>
    <!-- The way back to the top of a long page [246], the same piece the
         clinic's frame draws (shared/scroll-top.ts). The portal's routes are
         bare, so app.html's copy is left off with the rest of the app's top
         and the shell has to draw its own — and an animal's page is the
         longest page in VetPal for the reader who scrolls it least often: a
         pet's visits, its files and what it is due, one under the other, read
         on a phone by somebody who opened the app for one of them. -->
    <app-scroll-top />
  `,
})
export class PortalShell {
  protected i18n = inject(I18n);
  protected auth = inject(PortalAuth);
  protected flash = inject(Flash);
  protected push = inject(Push);
  protected install = inject(Install);
  private dialog = inject(Dialog);

  protected installing = signal(false);

  /**
   * «Install the app». Where the browser has an offer of its own we spend it;
   * where it has none — every browser on an iPhone, and Chrome once its own
   * offer has been answered — the only thing left is to say **how**. That is
   * worth saying either way: neither the share menu nor the ⋮ menu is
   * somewhere anybody looks for this, which is the whole reason the button
   * exists. So pressing it always does something [208].
   *
   * The dialog is the app's own, never the browser's (SKILLS §4).
   */
  protected async addToHomeScreen(): Promise<void> {
    this.installing.set(true);
    try {
      // 'installed': the browser did it, and `appinstalled` takes the button
      // away. 'dismissed': it asked and they said no — they have just answered,
      // so asking again in our own words would be asking twice.
      if (await this.install.install() !== 'unavailable') {
        return;
      }
      await this.dialog.confirm({
        title: this.i18n.t('Install the app'),
        message: this.install.iosLike()
          ? this.i18n.t('Open the share menu at the bottom of the screen, choose «Add to Home Screen», and open VetPal from there. Notifications only work once it has been added.')
          : this.i18n.t('Open your browser\'s menu and choose «Install app», then open VetPal from the home screen. Notifications only work once it has been added.'),
        confirm: this.i18n.t('Close'),
      });
    } finally {
      this.installing.set(false);
    }
  }

  /**
   * «Yes, tell me» — the gesture Safari and Firefox insist on before they
   * will show their own prompt. What comes of that prompt is the reader's;
   * the bar goes either way (core/push.ts `settle`).
   */
  protected async turnOnNotifications(): Promise<void> {
    const state = await this.push.enable();
    if (state === 'on') {
      this.flash.next(this.i18n.t('You will be told on this device.'));
    }
  }

  constructor() {
    // Where this device stands, and — if it is already listed and permitted —
    // the subscription sent again so the server's row matches it. Then, the
    // **first time** this browser opens the portal, the ask itself [204]:
    // being told is what happens by default, rather than something to go and
    // find in the settings. Once per answer given, and where the browser will
    // not prompt from a page load (Safari, Firefox) it is the bar below
    // instead, whose button is the gesture they want — so in the installed
    // app on an iPhone, where nothing else can prompt, the question is put on
    // every start until the browser itself has an answer [217][225] — an app
    // installed to be told things and telling its reader nothing is the one
    // case where asking once and giving up is the wrong way round.
    // Best effort, as the language below is.
    this.push.sync()
      .then(() => this.push.askOnFirstVisit())
      .then(ours => (ours ? this.askToBeTold() : undefined))
      .catch(() => undefined);
  }

  /**
   * The ask itself, the minute the app opens for the first time [224], where
   * the browser will not make it: on an iPhone — which is where this feature is
   * read, push arriving only in an installed app — Safari shows no prompt
   * without a tap, and the bar at the top of the page is a line a reader opening
   * an app for the first time looks straight past. So the question is the app's
   * own dialog, over the page and answerable in one tap, and that tap is the
   * gesture Safari wants: «Yes» goes straight on into `enable()`, still inside
   * the activation the click gave us, and a granted permission subscribes the
   * device in the same call. Firefox is the other browser that wants a gesture
   * and gets the same question; Chrome has already shown its own prompt by the
   * time we are here and is asked nothing twice (`Push.askOnFirstVisit`).
   *
   * Either answer **spends** this device's ask [217]: «Not now» plainly, and a
   * dismissal with it, which is the one judgement in this — a question drawn
   * over the page and read has been answered however it was closed, and the
   * switch on the settings page is the way back for a reader who closed it by
   * accident. The bar stays as it was for everything else, and as the fallback
   * here: it is already drawn when this runs, so a dialog that never opens
   * leaves the reader exactly what [217] gave them.
   */
  private async askToBeTold(): Promise<void> {
    const yes = await this.dialog.confirm({
      icon: 'bell',
      title: this.i18n.t('Shall we let you know here when your clinic books, moves or cancels an appointment?'),
      message: this.i18n.t('Your clinic can let you know here when an appointment is booked, moved or called off, when a reminder is set, when a document is shared with you and when a prescription is written. Nothing more than that is ever sent, and nothing medical.'),
      confirm: this.i18n.t('Yes, tell me'),
      cancel: this.i18n.t('Not now'),
    });
    if (yes) {
      await this.turnOnNotifications();
    } else {
      this.push.dismissOffer();
    }
  }

  /** The switcher has already changed what is read; the account keeps it too (best effort). */
  protected keepLang(code: Lang): void {
    this.auth.saveLocale(code).catch(() => undefined);
  }

  /**
   * Out, and back to the portal's own login page — never the clinic's, and
   * with a page load rather than a route change, which is what lets a password
   * manager see the next login happen (core/portal-auth.ts).
   */
  protected async signOut(): Promise<void> {
    leaving(true); // the login fades in over this page [371][379]
    await this.auth.logout(() => goToPortalLogin());
  }
}
