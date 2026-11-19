import { Component, computed, inject } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { Auth } from '../core/auth';
import { glideToTop } from '../core/fold';
import { I18n } from '../core/i18n';
import { NavCounts } from '../core/nav-counts';
import { Icon } from './icons';
import { fileSize, gigabytes } from './sizes';

/**
 * How many SMS are left before the counter is drawn in amber: about a
 * morning's telling of owners, so a clinic is warned while it can still order
 * a package rather than when a send is refused. The smallest package we sell
 * is 100 (App\Services\SmsService::PACKAGES).
 */
const LOW_SMS = 20;

/**
 * The two meters in the bar [326]: how full the clinic's file space is, drawn
 * as a bar, and how many SMS it has left.
 *
 * **Why they are in the frame at all.** Both are figures that decide whether
 * the next thing the clinic does will work — an upload is refused when the
 * space is full (413), an owner cannot be told by SMS with nothing left — and
 * both were only readable two cards down `/profile`, a page nobody opens in
 * the course of a morning. The only warning anywhere else was the dashboard's
 * alert from 80% on, which is a page the clinic may not be on at the moment
 * it tries to upload.
 *
 * **And each is the way to the form that fixes it**: `/profile#space` and
 * `/profile#sms`, which is the whole reason this is drawn for the clinic
 * **owner** alone. Not secrecy — a colleague reads both figures elsewhere
 * (the dashboard's alert, and the server answers them `GET /user/storage` and
 * `GET /user/sms`) — but that the money is the account holder's
 * (App\Http\Middleware\EnsureClinicOwner), so the settings page draws those
 * two cards only for them and a colleague would be sent to a door painted on
 * a wall. The server says so by handing a colleague `null` for both
 * (`core/nav-counts.ts`), so there is no second rule here to drift from it;
 * `is_owner` is read as well, so nothing is drawn for the one request between
 * signing in and the first answer.
 *
 * Nothing is drawn before the figures arrive either: an empty bar and a blank
 * where a number goes are furniture, and the bar they sit in is on every page.
 *
 * The colours are the ones the settings card and the dashboard's alert
 * already use — amber from 80% on, red when nothing more fits — because it is
 * one fact told in three places and a reader should not have to learn it
 * twice.
 */
/** How long the glide to a card takes, as the profile page's own [389]. */
const GLIDE_MS = 900;

@Component({
  selector: 'app-account-meters',
  imports: [Icon, RouterLink],
  host: { class: 'topbar-meters' },
  template: `
    @if (space(); as s) {
      <a class="topbar-meter" routerLink="/profile" fragment="space" [state]="QUIET"
         [title]="spaceSays()" [attr.aria-label]="spaceSays()" (click)="nudge('space')">
        <app-icon name="file" [size]="16" />
        <!-- The bar the settings card draws, at the height one in a 40px box
             can be read at, and in the app's own two warning colours rather
             than Bootstrap's (styles.css says why). It is hidden from a screen
             reader: the link's own label already says the figures in words,
             and a second reading of the same thing is noise. -->
        <span class="progress" aria-hidden="true">
          <span class="progress-bar" [class.warn]="s.warn && !s.full" [class.full]="s.full"
                [style.width.%]="s.percent"></span>
        </span>
        <!-- Both in the **one** unit, which is what makes a meter comparable
             with itself: «88.04 MB / 100.00 GB» is two scales to hold in the
             head at a glance, «0.09 / 100 GB» is one. The sentence in the
             link's own label says the sizes in full, each in its own unit, as
             the settings card and the dashboard's alert do. -->
        <span class="topbar-meter-fig" aria-hidden="true">{{ gb(s.used) }} / {{ gb(s.limit) }} GB</span>
      </a>
    }
    @if (sms() !== null) {
      <a class="topbar-meter" routerLink="/profile" fragment="sms" [state]="QUIET"
         [title]="smsSays()" [attr.aria-label]="smsSays()" (click)="nudge('sms')">
        <app-icon name="sms" [size]="16" />
        <span class="topbar-meter-fig" [class.low]="sms()! > 0 && sms()! < LOW" [class.none]="sms() === 0"
              aria-hidden="true">{{ smsFigure() }}</span>
      </a>
    }
  `,
})
export class AccountMeters {
  protected i18n = inject(I18n);
  private auth = inject(Auth);
  private counts = inject(NavCounts);
  private router = inject(Router);
  /**
   * Said with the navigation a meter starts [398]: the page opens with no
   * arrows over it (app.ts reads it as `ownLoader`), and glides to the card
   * once it has loaded [389].
   */
  protected readonly QUIET = { quiet: true };
  protected readonly LOW = LOW_SMS;
  protected readonly gb = gigabytes;

  /** Whether the reader is the account the money belongs to (see the class note). */
  private owner = computed(() => {
    const user = this.auth.user();

    return !!user && !user.is_admin && user.is_owner !== false;
  });

  protected space = computed(() => (this.owner() ? this.counts.space() : null));
  protected sms = computed(() => (this.owner() ? this.counts.sms() : null));

  /**
   * The figure, capped: an administrator's gift can run to seven digits
   * (`SmsService::MAX_CREDITS`) and this sits in a bar beside a search box. A
   * clinic holding ten thousand has long since stopped reading the exact
   * number, exactly as a badge past 99 has.
   */
  protected smsFigure = computed(() => {
    const left = this.sms() ?? 0;

    return left > 9999 ? '9999+' : String(left);
  });

  /** What each meter says in words — the state, then what pressing it does. */
  protected spaceSays = computed(() => {
    const s = this.counts.space();

    return s === null ? '' : this.i18n.t('Your files take %s of %s.', fileSize(s.used), fileSize(s.limit))
      + ' ' + this.i18n.t('Ask for more space');
  });

  protected smsSays = computed(() =>
    this.i18n.t('You have %d SMS left to send.', this.sms() ?? 0) + ' ' + this.i18n.t('Order more SMS'));

  /**
   * The card is brought to the top of the page by the settings page itself,
   * which watches the address for it (`pages/profile-page.ts`) — but only
   * when the address **changes**. A reader already on `/profile`, scrolled
   * down to the bills, pressing this meter writes the very fragment that is
   * there already: no navigation, no event, nothing moves. So the scroll is
   * asked for here as well, to the same place.
   *
   * **A slow glide, and only from the page itself** [390]: already on the
   * profile page, the card is brought up over `GLIDE_MS` as the page's own
   * glide does [389] (it was an instant jump); coming from another page this
   * does nothing, the page loading first and gliding by itself. When the
   * fragment does change (#sms to #space), the page's own ask sees the page
   * moving and stands down, so the two never fight.
   */
  protected nudge(id: 'space' | 'sms'): void {
    if (this.router.url.split(/[?#]/)[0] !== '/profile') {
      return;
    }
    setTimeout(() => {
      const card = document.getElementById(id);
      if (card !== null) {
        glideToTop(card, GLIDE_MS);
      }
    });
  }
}
