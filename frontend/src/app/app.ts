import { Component, HostListener, Injector, afterNextRender, computed, effect, inject, signal } from '@angular/core';
import { ActivatedRouteSnapshot, NavigationCancel, NavigationEnd, NavigationError, ResolveEnd, Router, RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';
import { filter } from 'rxjs';
import { Auth, goToLogin } from './core/auth';
import { Flash, safeReturn } from './core/flash';
import { FOLD_MS, bandOf, below, followFold, glideBy } from './core/fold';
import { I18n, Lang } from './core/i18n';
import { Installable } from './core/installable';
import { ARROWS, covered, editing, owned, railRing, step, typing } from './core/key-nav';
import { Loading } from './core/loading';
import { markLoginAddress } from './core/login-address';
import { arrived, arriving, keepFrame, leaving, takeOver } from './core/arrive';
import { Meta } from './core/meta';
import { NavBack } from './core/nav-back';
import { NavCounts } from './core/nav-counts';
import { PET_GOV_URL } from './core/pet-gov';
import { SLOW_POLL_MS, pollWhileVisible } from './core/poll';
import { ScrollMemory } from './core/scroll-memory';
import { Updates } from './core/updates';
import { stopped } from './core/stopped';
import { AccountMeters } from './shared/account-meters';
import { ActivityButton } from './shared/activity-button';
import { PhoneScanButton } from './shared/phone-scan-button';
import { ActivityDock } from './shared/activity-dock';
import { ChatButton } from './shared/chat-button';
import { ChatDock } from './shared/chat-dock';
import { ConfirmDialog } from './shared/confirm-dialog';
import { Lightbox } from './shared/lightbox';
import { LangSwitch } from './shared/lang-switch';
import { ThemeSwitch } from './shared/theme-switch';
import { GlobalSearch } from './shared/global-search';
import { ScrollTop } from './shared/scroll-top';
import { BookmarkButton } from './shared/bookmark-button';
import { Icon, IconName } from './shared/icons';
import { initialsOf } from './shared/initials';

/** The rail's folding groups, by name; '' is none of them open. */
type NavMenu = '' | 'kinds' | 'clinic' | 'stock' | 'books' | 'more';

/**
 * How long → out of the menu waits for the page it opened before giving up on
 * going in (`openFromRail`). Long enough for a lazy chunk on a slow line, and
 * short enough that a navigation which never ends is forgotten rather than
 * spent on whatever the reader opens next.
 */
const ENTER_PAGE_WAIT_MS = 4000;

/**
 * And how long it then waits for that page to have **a stop to land on**
 * [313], asking again every `LOOK_EVERY_MS`. A page drawn from its template
 * has one in the frame it arrives — a list's search box, a card's first field
 * — but the **dashboard** has no box at all: every stop on it is a link to a
 * record, and those come with the data. Looking once, on the next frame, was
 * therefore looking at an empty page, and → on «Πίνακας ελέγχου» (and on the
 * mark, which is the same page) left the keyboard standing in the menu.
 */
const ENTER_STOP_WAIT_MS = 1500;
const LOOK_EVERY_MS = 100;
/** The room a rail item scrolled into sight keeps from the rail's edge (`showInRail`). */
const RAIL_CLEAR_PX = 8;
/** How long that scroll takes (`showInRail`). */
const RAIL_GLIDE_MS = 450;

/**
 * One of the rail's folding groups: the heading, what opens under it, and
 * whether the page now being read is one of them. `tables` is a function and
 * not a list because the Registry arrives from the server after the app has
 * started — the group has to be able to answer the question again once it has.
 */
interface NavGroup {
  key: NavMenu;
  label: string;
  icon: IconName;
  /** The Registry tables under this heading, each a link to its list. */
  tables: () => string[];
  /** And the pages that are not a table's list: the register, the two reports, the guide. */
  pages: { link: string; label: string; icon: IconName; carryUrl?: boolean }[];
  /** Whether what is open belongs to this group: the heading then reads as current. */
  here: () => boolean;
}

/** Page frame [228]: the rail (a drawer on small screens), the bar over the page, the standing bars, the loading screen. */
@Component({
  selector: 'app-root',
  imports: [RouterOutlet, RouterLink, RouterLinkActive, Icon, LangSwitch, ThemeSwitch, AccountMeters, ChatButton, ChatDock, ActivityButton, ActivityDock, GlobalSearch, PhoneScanButton, ScrollTop, ConfirmDialog, Lightbox, BookmarkButton],
  templateUrl: './app.html',
  // Starting up, no logo is drawn [365] (styles.css, `app-root.booting`).
  host: { '[class.booting]': 'booting()' },
})
export class App {
  protected auth = inject(Auth);
  protected i18n = inject(I18n);
  protected meta = inject(Meta);
  protected flash = inject(Flash);
  protected loading = inject(Loading);
  protected updates = inject(Updates);
  /** The numbers on the menu's badges: the asks waiting, the animals in the ward. */
  protected counts = inject(NavCounts);
  private scroll = inject(ScrollMemory);
  /** Whether there is a page behind this one, and the way back to it. */
  private navBack = inject(NavBack);
  private installable = inject(Installable);
  private router = inject(Router);
  protected readonly petGovUrl = PET_GOV_URL;
  /**
   * The year in the footer's line [324]. Read off the clock rather than
   * written into the string, so «Created by VetPal 2026» is not still saying
   * 2026 in January — it is the one word of that line that goes stale by
   * itself, and the reason the line is one key with a %s in it in all three
   * dictionaries instead of a new key every year.
   */
  protected readonly year = new Date().getFullYear();
  protected menuOpen = signal(false);
  /**
   * Which of the bar's five dropdowns is open, '' when none is: one signal
   * and not five booleans, so they close one another by construction instead
   * of by every button remembering to turn the others off — which is four
   * lines per button and five places to forget the fifth.
   */
  protected openMenu = signal<NavMenu>('');
  /**
   * The group **folding away**, for as long as that takes [288]: it is no
   * longer the open one and is still drawn, because a box cannot be animated
   * shut after it has been taken out of the page. Cleared by `foldRail` when
   * its fold has reached nothing — the same effect that is scrolling the
   * opening one, so the two halves end together and not merely after the same
   * number of milliseconds [290] — with the timer below as the backstop;
   * cleared at once if the reader presses again on the way down.
   */
  protected shuttingMenu = signal<NavMenu>('');
  private shutTimer?: ReturnType<typeof setTimeout>;
  /** For `afterNextRender` outside the constructor: the rail's own scrolling [286]. */
  private injector = inject(Injector);
  protected url = signal('');
  /**
   * Read beside the calendar rather than among the records: what a pet is due is
   * a date to come, so «Υπενθυμίσεις» stands with «Ημερολόγιο» in the navbar's
   * first group instead of after the owners and the patients. It is the **menu**
   * that says so and nothing else — the table keeps no `group` in the Registry,
   * so it stays an ordinary clinical table on the dashboard's counters and in
   * the colour of its own page heading, which a group would have changed ([138]).
   */
  private readonly WITH_CALENDAR = ['reminders'];
  /**
   * The page open draws its own screen, so the app's own top — navbar, the
   * impersonation and update bars, the flash message — is left off it
   * (the route's `data.bare`). The payment page is the one that asks for it:
   * it is meant to look like the card gateway the clinic was sent to, and a
   * VetPal navbar over it would say otherwise.
   */
  protected bare = signal(false);
  /**
   * The page open draws **its own** loading mark, so the app's loading screen
   * (the arrows over the page, `core/loading.ts`) is never drawn over it — the
   * route's `data.ownLoader`. The forum is the one that asks [336]: its
   * requests are all background ones, and this also keeps off the screen a
   * request the page before it left in flight, which the loading screen would
   * otherwise go on waiting for on top of the forum.
   */
  protected ownLoader = signal(false);
  /**
   * The clinic has stopped: it cancelled its subscription and the period it had
   * paid for has run out (core/stopped.ts). The few pages it can still open
   * carry a bar saying so, with the way back; the page it is held at is drawn
   * bare, so this never doubles what that page already says.
   */
  protected stopped = computed(() => stopped(this.auth.user()));
  /**
   * And one that is still working but leaving on a day it has been told: the
   * bar carries the day, because every page of its records closes on it.
   */
  protected leaving = computed(() => {
    const user = this.auth.user();

    return !!user && !!user.ends_at && !user.ended;
  });
  /** A page of the clinic's own lists is open: the Clinic menu item shows as current. */
  /**
   * A species or a breed page is open: «Είδη ζώων» shows as current. They are the
   * Registry's `lookup` tables that are in no group of their own — what an animal
   * *is*, kept as lists so a patient can point at them — which is `names(true)`
   * and so needs nothing said here when another such list is added.
   */
  protected onKindsPage = computed(() => {
    const url = this.url();
    return this.meta.names(true).some(t => url.startsWith(`/records/${t}`));
  });
  /** The clinics' own login (not the portal's, which has a bar of its own): the bar offers the bookmark. */
  protected onLogin = computed(() => this.url().split(/[?#]/)[0] === '/login' && !this.auth.user());
  protected onClinicPage = computed(() => {
    const url = this.url();
    return this.meta.names('clinic').some(t => url.startsWith(`/records/${t}`));
  });
  /** A materials page is open: the Materials menu item shows as current. */
  protected onStockPage = computed(() => {
    const url = this.url();
    return url.startsWith('/stock/') || this.meta.names('stock').some(t => url.startsWith(`/records/${t}`));
  });
  /** A page of the books is open: the Έσοδα/Έξοδα menu item shows as current. */
  protected onBooksPage = computed(() => {
    const url = this.url();
    return url.startsWith('/accounting/') || this.meta.names('accounting').some(t => url.startsWith(`/records/${t}`));
  });
  /** One of the three pages behind «More» is open: the item shows as current. */
  protected onMorePage = computed(() => {
    const url = this.url();
    return ['/import', '/how-to', '/forum', '/support'].some(p => url.startsWith(p));
  });
  /** The tables standing with the calendar, and the rest of the main ones after them. */
  protected calendarTables = (): string[] => this.WITH_CALENDAR.filter(t => this.meta.table(t));
  protected mainTables = (): string[] => {
    const tables = this.meta.names(false).filter(t => !this.WITH_CALENDAR.includes(t) && t !== 'product_orders');
    // The owners' orders under their appointment requests: the two things
    // somebody outside the clinic sends in, each with its counter. The Registry
    // keeps them apart (it is in dependency order), so the menu says it here.
    const at = tables.indexOf('appointment_requests');
    if (this.meta.table('product_orders')) tables.splice(at < 0 ? tables.length : at + 1, 0, 'product_orders');

    return tables;
  };
  /** The path of the page last faded in, so a change of query alone (a sort, a filter) fades nothing. */
  private fadedPath: string | null = null;
  /** The picture of the page left, standing over the next while it loads [400]. */
  private held: HTMLElement | null = null;
  /** Bumped on each page put under the picture, so the wait for it starts again. */
  private holding = signal(0);
  private settleTimer?: ReturnType<typeof setTimeout>;
  private capTimer?: ReturnType<typeof setTimeout>;
  /** Quiet this long and the page is taken as whole; a request starts it again. */
  private readonly SETTLE_MS = 200;
  /** And never longer than this, however much is still on its way (a poll). */
  private readonly HOLD_MAX_MS = 6000;
  /** The new page's fade-in [385][386][387]. */
  private readonly FADE_MS = 225;

  /** The routed page's own element — under the portal's `.portal-page`, so its bar stays put. */
  private routedPage(): HTMLElement | null {
    return document.querySelector<HTMLElement>('.portal-page > :not(router-outlet)')
      ?? document.querySelector<HTMLElement>('.app-main > :not(router-outlet):not(.loading-screen)');
  }

  /**
   * **The page left stays until the next is whole, then fades into it** [400]
   * (was [385]: the next faded in at once, then loaded under the arrows).
   * Just before the router swaps the page (`ResolveEnd`), a copy of what is
   * on screen — the whole `.app-main`, or the portal's `.portal-page` — is
   * laid over the same spot (`.page-held`, fixed, clipped between the bar and
   * the footer, so the next page's scrolling moves nothing of it). Not the
   * first page (start-up has its own reveal [371]), not a change of query
   * alone, not under reduced motion. A copy already standing is kept: it is
   * what is on screen, the page under it being still unseen.
   */
  private holdPage(url: string): void {
    const path = url.split(/[?#]/)[0];
    if (this.held || this.fadedPath === null || path === this.fadedPath) return;
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    const from = document.querySelector<HTMLElement>('.portal-page') ?? document.querySelector<HTMLElement>('.app-main');
    if (!from) return;
    const rect = from.getBoundingClientRect();
    const copy = from.cloneNode(true) as HTMLElement;
    copy.querySelectorAll('.loading-screen, .forum-waiting').forEach(n => n.remove());
    copy.querySelectorAll('[id]').forEach(n => n.removeAttribute('id'));
    copy.removeAttribute('id');
    copy.inert = true;
    const cover = document.createElement('div');
    cover.className = 'page-held';
    cover.setAttribute('aria-hidden', 'true');
    cover.appendChild(copy);
    document.body.appendChild(cover);
    const top = cover.getBoundingClientRect().top;
    Object.assign(copy.style, {
      position: 'absolute', margin: '0', top: `${rect.top - top}px`, left: `${rect.left}px`, width: `${rect.width}px`,
    });
    // What a copy does not carry: where a box was scrolled to, what was typed,
    // what a canvas drew. One pass, the two trees being the same shape.
    const was = from.querySelectorAll<HTMLElement>('*');
    const now = copy.querySelectorAll<HTMLElement>('*');
    for (let i = 0; i < was.length && i < now.length; i++) {
      const a = was[i];
      const b = now[i];
      if (a.scrollTop || a.scrollLeft) { b.scrollTop = a.scrollTop; b.scrollLeft = a.scrollLeft; }
      if (a instanceof HTMLInputElement || a instanceof HTMLTextAreaElement || a instanceof HTMLSelectElement) {
        (b as HTMLInputElement).value = a.value;
      } else if (a instanceof HTMLCanvasElement && a.width && a.height) {
        (b as HTMLCanvasElement).getContext('2d')?.drawImage(a, 0, 0);
      }
    }
    this.held = cover;
  }

  /**
   * The page opened is put under the picture, unseen, while it and what it
   * fetches load — no arrows over it [401] — and when
   * nothing has been fetched for `SETTLE_MS` it fades in (`reveal`).
   */
  private fadeInPage(url: string): void {
    this.fadedPath = url.split(/[?#]/)[0];
    if (!this.held) return;
    afterNextRender(() => {
      const page = this.routedPage();
      if (page) page.style.opacity = '0';
      clearTimeout(this.capTimer);
      this.capTimer = setTimeout(() => this.reveal(), this.HOLD_MAX_MS);
      this.holding.update(n => n + 1);
    }, { injector: this.injector });
  }

  /** The picture goes at once and the page under it fades in [402] — no crossfade. */
  private reveal(): void {
    const cover = this.held;
    if (!cover) return;
    this.held = null;
    this.holding.set(0);
    clearTimeout(this.settleTimer);
    clearTimeout(this.capTimer);
    const page = this.routedPage();
    if (page?.style.opacity === '0') {
      page.style.removeProperty('opacity');
      page.animate([{ opacity: 0 }, { opacity: 1 }], { duration: this.FADE_MS, easing: 'ease-out' });
    }
    cover.remove();
  }

  /** Until the first page is ready (sign-in check, table definitions), the start-up screen stays up. */
  protected booting = signal(true);
  /**
   * What each badged table's number **means**, for the screen reader: sighted
   * readers have the menu item's own label beside the figure, and «3» on its
   * own is not a sentence. The keys are `NavCounts.TABLES`; a table absent
   * here would draw no badge at all, so the two halves cannot drift into a
   * number nobody is told the meaning of.
   */
  private readonly BADGE_LABEL: Record<string, string> = {
    appointment_requests: '%s waiting',
    product_orders: '%s waiting',
    hospitalizations: '%s in hospital',
  };
  /**
   * What each badge says, by table — the figure and what it means — leaving
   * out the tables that say nothing, so the template's `badges()[t]` is the
   * whole test and a menu item without a number needs no other.
   *
   * The figure is capped, because the number sits in a row whose width is
   * measured: «99+» is three characters and a clinic that has let two hundred
   * pile up has long since stopped reading the exact figure.
   */
  protected badges = computed<Record<string, { n: string; says: string }>>(() => {
    if (!this.counts.mine()) return {};
    const out: Record<string, { n: string; says: string }> = {};
    for (const [table, says] of Object.entries(this.BADGE_LABEL)) {
      const count = this.counts.count(table);
      if (count > 0) {
        const n = count > 99 ? '99+' : String(count);
        out[table] = { n, says: this.i18n.t(says, n) };
      }
    }

    return out;
  });
  /**
   * Whether the page now open has the rail beside it [228]: somebody is
   * signed in, and the page is not one that draws its own screen. The whole
   * of the old bar's measuring went with it — a column is never short of the
   * one dimension it grows in, so there is nothing left to measure and no
   * `navKey` to re-measure on. That was ~90 lines of ResizeObserver and
   * forced reflow (shared/directives.ts's NavBar, now deleted) whose entire
   * job was that the same menu is 230px wider in Spanish than in English.
   */
  protected rail = computed(() => !this.bare() && !!this.auth.user());
  /**
   * The letters in the circle at the foot of the rail — `shared/initials.ts`
   * since the chat draws the same circle for whoever wrote a message [327],
   * and a reader must be the same two letters in both places.
   */
  protected initials = computed(() => initialsOf(this.auth.user()?.name));
  /**
   * The rail's five folding groups. A function rather than a constant because
   * `tables` and `here` have to be asked again as the Registry and the address
   * change; the order is the one the old bar's menu had, which is the order a
   * clinic has learnt.
   */
  protected groups = (): NavGroup[] => [
    { key: 'kinds', label: 'Animal types', icon: 'tag', pages: [],
      tables: () => this.meta.names(true), here: this.onKindsPage },
    { key: 'clinic', label: 'Clinic', icon: 'cross', pages: [],
      tables: () => this.meta.names('clinic'), here: this.onClinicPage },
    { key: 'stock', label: 'Materials', icon: 'box',
      pages: [{ link: '/stock/register', label: 'Controlled drugs register', icon: 'file' }],
      tables: () => this.meta.names('stock'), here: this.onStockPage },
    { key: 'books', label: 'Income and expenses', icon: 'card',
      // The entries open newest first, which each table now carries itself (Registry 'order').
      pages: [
        { link: '/accounting/report', label: 'Income and expenses report', icon: 'file' },
        { link: '/accounting/debtors', label: 'Debtors', icon: 'users' },
      ],
      tables: () => this.meta.names('accounting'), here: this.onBooksPage },
    // The four that are about working the app rather than about the clinic's
    // records: a spreadsheet brought in, the guide, the other practices, and
    // writing to us. None of them is opened in the course of a morning, which
    // is why they are a group and not four rows of the rail [193]. The forum
    // [334] stands beside «Help & feedback», where the FAQ's «Where do I ask
    // for help?» sends a reader; the footer keeps its link too, an
    // administrator's rail having none of these. «Help & feedback» passes the
    // page it was opened from, sent with the message.
    { key: 'more', label: 'More', icon: 'book', tables: () => [],
      pages: [
        { link: '/import', label: 'Import', icon: 'upload' },
        { link: '/how-to', label: 'How to', icon: 'book' },
        { link: '/forum', label: 'Forum', icon: 'chat' },
        { link: '/support', label: 'Help & feedback', icon: 'email', carryUrl: true },
      ],
      here: this.onMorePage },
  ];
  /**
   * The mark beside a table's name on the rail. A menu of icons is read by
   * shape before it is read by word, which is most of what a rail buys over a
   * row of links — so every table gets one on purpose, and a table added
   * without one falls back to the four panes rather than to a gap: a missing
   * icon must never be a missing row.
   */
  private readonly TABLE_ICONS: Record<string, IconName> = {
    owners: 'users', patients: 'paw', appointments: 'calendar', appointment_requests: 'clock',
    clinical_history: 'file', hospitalizations: 'bed', reminders: 'bell',
    medications: 'pill', prescriptions: 'pill', prescription_items: 'pill',
    species: 'tag', breeds: 'tag', veterinarians: 'cross', rooms: 'grid', cages: 'bed',
    products: 'box', stock_batches: 'box', stock_usage: 'box', product_orders: 'box',
    services: 'card', charges: 'card', ledger_entries: 'card', payments: 'card',
  };
  protected iconFor = (table: string): IconName => this.TABLE_ICONS[table] ?? 'grid';

  constructor() {
    this.updates.start(); // a new build while this tab is open
    this.scroll.start(); // coming back to a page comes back to where it was read
    this.navBack.start(); // …and the bar's arrow knows whether there is one to come back to
    this.router.events.pipe(filter(e => e instanceof NavigationEnd)).subscribe(e => {
      this.menuOpen.set(false); // the drawer, after choosing a page on a phone
      this.url.set(e.urlAfterRedirects);
      this.bare.set(this.wantsNoChrome());
      // …or a navigation that asks for none itself (a meter in the bar [398],
      // its `state`, which the router keeps in history.state).
      this.ownLoader.set(this.deepest().data['ownLoader'] === true || history.state?.quiet === true);
      // The rail shows where you are [228]: the group holding the page just
      // opened unfolds, and whichever was open before folds with it. On the
      // old bar this line read `set('')` — a dropdown over the page had to be
      // got rid of, and that is all it could do. A column has room to answer
      // the better question, which is «where am I».
      //
      // **And where the page is in no group at all, the answer is to say
      // nothing** [291]: the group that was open stays open. A rail is not a
      // dropdown — it is read as well as pressed, and «Ραντεβού» is a page of
      // the menu's own first level, so going to it is no statement about the
      // list of tables a reader had unfolded to work from. Closing it there
      // was the dropdown's reflex outliving the dropdown: the reader came back
      // from one appointment to a rail that had forgotten where they were
      // working, and opened «Είδη ζώων» again by hand every time.
      this.openMenu.set(this.groups().find(g => g.here())?.key ?? this.openMenu());
      // …and the rail is scrolled to the page's own item where that is out of sight.
      this.showInRail(e.urlAfterRedirects);
      // Installable where the portal is read and nowhere else [226].
      this.installable.forUrl(e.urlAfterRedirects);
      // A login screen's colours, before and after its card is drawn [368].
      markLoginAddress(e.urlAfterRedirects);
      // The page opened loads under the page left, then fades in [400].
      this.fadeInPage(e.urlAfterRedirects);
    });
    // The page left is pictured just before it goes [400].
    this.router.events.pipe(filter(e => e instanceof ResolveEnd)).subscribe(e => this.holdPage(e.urlAfterRedirects));
    // A navigation that never arrived shows what is there now.
    this.router.events
      .pipe(filter(e => e instanceof NavigationCancel || e instanceof NavigationError))
      .subscribe(() => this.reveal());
    // Whole once nothing at all has been fetched for a moment, as a refresh waits [380].
    effect(() => {
      if (!this.holding()) return;
      const waiting = this.loading.visible() || this.loading.busy();
      clearTimeout(this.settleTimer);
      if (!waiting) this.settleTimer = setTimeout(() => this.reveal(), this.SETTLE_MS);
    });
    this.router.events
      .pipe(filter(e => e instanceof NavigationEnd || e instanceof NavigationCancel || e instanceof NavigationError))
      .subscribe(() => this.booting.set(false));
    // A page leaves a copy of its frame as it goes [376][377].
    window.addEventListener('pagehide', () => keepFrame());
    // Opened by a sign-in, a sign-out or a refresh [371][375] (core/arrive.ts):
    // unseen until the first page and what it fetched are in, then faded in.
    // A login screen is whole without its token, which can take a second or
    // more, so it waits for start-up alone; the loading screen still holds
    // clicks off it until the token is there.
    //
    // **Every** page is whole only once nothing at all is being fetched and
    // has not been for a moment [380]: right after start-up there is a gap
    // before the page asks for anything, which read as «done» and showed the
    // menu, bar and footer round an empty page; and a page's own parts fetch
    // in the background, which the loading screen does not wait for. So the
    // test is `busy` (any request), held quiet for `SETTLE_MS`, each new
    // request starting the wait again — the frame and the page's content then
    // shown together, in one fade [381].
    if (arriving()) {
      takeOver(); // the app waits for the page now, not boot.js's clock [381]
      const SETTLE_MS = 300;
      let shown = false;
      let settle: ReturnType<typeof setTimeout> | undefined;
      const root = document.documentElement.classList;
      const login = root.contains('login-address');
      // **After a sign-in, the page arrives as a navigation does**: held under
      // the login until nothing has been fetched for the navigation's own
      // `SETTLE_MS`, at most its `HOLD_MAX_MS`, and then faded in over its
      // `FADE_MS` (styles.css, `arrive`) — one fade in, the login never fading
      // out first (boot.js skips the browser's crossfade). It was shown the
      // moment the app had started [391], what it fetched then loading in
      // view. Arriving from a login is the cover on a page that is no login.
      const signedIn = root.contains('login-cover') && !login;
      // A login screen waits for nothing it fetches, so it has no quiet to wait
      // for either: shown the frame after start-up (signing out, a wrong password).
      const quiet = login ? 0 : signedIn ? this.SETTLE_MS : SETTLE_MS;
      if (signedIn) setTimeout(() => { shown = true; arrived(); }, this.HOLD_MAX_MS);
      effect(() => {
        const waiting = this.booting() || (!login && (this.loading.visible() || this.loading.busy()));
        clearTimeout(settle);
        if (shown || waiting) return;
        settle = setTimeout(() => {
          shown = true;
          requestAnimationFrame(() => arrived());
        }, quiet);
      });
    }

    // The badges' numbers. Asked the moment there is somebody with records to
    // count — and again when that changes, so signing out clears them and
    // signing in as somebody else does not inherit them.
    effect(() => {
      this.counts.mine();
      void this.counts.refresh();
    });
    // And then seldom, while the tab is looked at: an owner's request arrives
    // from outside the clinic and a colleague on another device discharges an
    // animal, so nothing in here would otherwise notice either. It is the
    // cheapest question the app asks — two indexed COUNTs in one answer, no
    // joins — which is what makes a timer worth it at all (core/poll.ts).
    pollWhileVisible(() => this.counts.refresh(), SLOW_POLL_MS);
  }

  /**
   * Whether the page now open asked for the app's top to be left off. It is the
   * deepest route that says so, since the page itself is a child of the signed-in
   * shell — being bare is about how it is drawn, not about who may see it.
   */
  private wantsNoChrome(): boolean {
    return this.deepest().data['bare'] === true;
  }

  /** The page itself: the deepest route of the one now open, which carries what it asks of the shell. */
  private deepest(): ActivatedRouteSnapshot {
    let route = this.router.routerState.snapshot.root;
    while (route.firstChild) {
      route = route.firstChild;
    }

    return route;
  }

  /**
   * The switcher (shared/lang-switch.ts) has already changed what is read; a
   * signed-in account keeps it too (best effort).
   */
  protected keepLang(code: Lang): void {
    this.auth.saveLocale(code).catch(() => undefined);
  }

  /**
   * Escape closes the drawer, and nothing else [228]. The groups used to close
   * on any click elsewhere as well, because a dropdown floating over the page
   * is in the reader's way until it does; a group that opens **inside** the
   * rail is in nobody's way, so it stays open until it is folded or until the
   * address moves out of it — and a clinic working through the materials is no
   * longer re-opening that list after every click.
   */
  @HostListener('document:keydown.escape')
  protected closeDrawer(): void {
    this.menuOpen.set(false);
  }

  /**
   * **One listener, and the keys share it** [256]. Angular keys a component's
   * host listeners by the **event name**: the compiler writes
   * `bindings.listeners['document:keydown']`, which is one slot, so a second
   * `@HostListener('document:keydown')` on this class does not run beside the
   * first — it quietly **replaces** it, last declaration winning. That is what
   * cost Backspace [252] its way back the day the arrows [255] arrived: no
   * error and no warning, the method still compiled into the class, and simply
   * never wired to anything (`hostBindings` in the built bundle registered
   * `keydown.escape` and `onMoveKey` and nothing else). Escape is safe beside
   * them because `keydown.escape` is a key of its own in that map. So anything
   * else this component wants of a key is dispatched **from here**, never from
   * a second decorator for the same event.
   */
  @HostListener('document:keydown', ['$event'])
  protected onKey(event: KeyboardEvent): void {
    if (this.saveKey(event) || this.pickerKey(event) || this.backKey(event)) return;
    this.moveKey(event);
    this.selectKey(event);
  }

  /**
   * **No arrow ever moves a `select`'s answer** [309] — all four of them, and
   * wherever the field is standing.
   *
   * [308] put ↑/↓ back on the page and left the browser's own stepping to
   * `moveKey`, which only swallowed it where the arrows are the page's: so a
   * `select` on the **last** row of a card still changed its answer to → or
   * ↓, there being nowhere for the keyboard to go and so no press to take,
   * and so did one inside a dialog, where everything drawn over the page owns
   * the keys and `moveKey` stands aside. ←/→ step a shut select in Chrome
   * exactly as ↑/↓ do, which is the half of it the move could never have
   * covered: a card's last field answered itself every time a reader tried to
   * walk off the end of it.
   *
   * It runs **after** `moveKey` and not before, because `moveKey` stands
   * aside for a key something else has taken (`defaultPrevented`) and would
   * then refuse to move the keyboard at all. Taking the key a second time
   * where the move already took it costs nothing.
   *
   * A modifier is somebody else's, as everywhere here: Alt+↓ is the browser's
   * own way of opening the list and goes on opening it.
   */
  private selectKey(event: KeyboardEvent): void {
    if (!ARROWS[event.key] || event.ctrlKey || event.metaKey || event.altKey) return;
    if ((event.target as HTMLElement | null)?.tagName !== 'SELECT') return;
    event.preventDefault();
  }

  /**
   * **Ctrl+Enter saves the form** [303], from wherever in it the hand happens
   * to be. Plain Enter in a box already does it — the browser's own implicit
   * submit — and there is one field where it cannot and must not: a
   * `textarea`, where Enter is a new line, so the long note of a visit is the
   * one place a card could be filled in and not saved without reaching for
   * the mouse. This is the key every program with a note in it uses for that,
   * and it is free everywhere else: the browser has no meaning of its own for
   * Ctrl+Enter, and nothing of ours had taken it.
   *
   * It presses the form's **own Save button** rather than submitting the form
   * (`requestSubmit(save)`), which is what keeps the key from being a second,
   * looser way in: a `disabled` button — mid-save, which is what `saving()`
   * draws — refuses it exactly as it refuses the mouse, and a form with no
   * submit button at all (a list's search box, whose Enter is already
   * swallowed) is not a form this key means anything in. ⌘+Enter is the same
   * key on a Mac; with Alt or Shift held it is somebody else's.
   *
   * Reached from `onKey` and first in it, because a field keeps every key it
   * needs *unmodified*: `pickerKey` already stands aside for a modifier, and
   * so a `select` answered with Ctrl+Enter saves the card instead of opening
   * its list.
   */
  private saveKey(event: KeyboardEvent): boolean {
    if (event.key !== 'Enter' || !(event.ctrlKey || event.metaKey) || event.altKey || event.shiftKey) return false;
    const form = (event.target as HTMLElement | null)?.closest<HTMLFormElement>('form');
    const save = form?.querySelector<HTMLButtonElement>('button[type="submit"]:not([disabled])');
    if (!form || !save) return false;
    event.preventDefault();
    form.requestSubmit(save);

    return true;
  }

  /**
   * **Enter opens a list the browser draws for itself** [260]: a native
   * `select` — the calendar's vet and room, the dashboard's vet, a card's enum
   * fields — which has no list of ours to open and so could not follow the
   * rule the dropdown and the date picker now follow. `showPicker()` is the
   * only way to ask for one, and it may only be asked for by the press that is
   * asking, which this is.
   *
   * Where a browser has no `showPicker` for a select the key is handed back to
   * it rather than swallowed, so Enter goes on submitting the card as it
   * always did there and the browser's own Alt+↓ goes on opening the list.
   * It is the **only** way into a select from the keyboard again since [308],
   * ↑/↓ having gone back to moving about the page (`core/key-nav.ts`): the
   * list is opened, read and answered, which is the one thing stepping blind
   * through the options could never do and the reason the key was kept when
   * they did step them [263].
   */
  private pickerKey(event: KeyboardEvent): boolean {
    if (event.key !== 'Enter' || event.ctrlKey || event.metaKey || event.altKey) return false;
    const el = event.target as HTMLElement | null;
    if (!el || el.tagName !== 'SELECT' || !('showPicker' in el)) return false;
    try {
      (el as HTMLSelectElement).showPicker();
    } catch {
      return false; // refused (no user activation, a disabled field): the browser's
    }
    event.preventDefault(); // never the form's submit: the field is being answered

    return true;
  }

  /**
   * **Backspace goes back** [252], the way it did in every browser until they
   * took it away — and the way a clinic's hand still expects, a card being
   * something you back out of. It is the same way out as the bar's arrow, so
   * it lands where the arrow lands: the page before, as it was read.
   *
   * It is a **key**, so everything a key must stand clear of is here. Not
   * while anything is being **typed into**, where Backspace is a rubber and
   * taking the page away under a half-written word would be the worst thing in
   * the app — which is `editing()` in `core/key-nav.ts` now [263], shared with
   * the search's `/` because the two keys are owed the same answer, and no
   * longer a list of tags of its own: a `select` and a readonly date field are
   * boxes nothing is written into, so they used to swallow the key for
   * nothing and a clinic standing on a toolbar's filter had no way back.
   * Not with a modifier held, which belongs to the browser. Not while a
   * dialog, the lightbox, the date picker, the viewer or the search's own list
   * is open: the top thing on the screen is what a key is about, and each of
   * those answers Escape for itself — the one list of them is `covered()`,
   * which the arrows read too. And not on a page that draws its own screen
   * (`bare()`), which has no arrow either.
   *
   * Answers whether Backspace was the key **and** it was this page's to take,
   * which is what tells `onKey` there is nothing further to do with it.
   */
  private backKey(event: KeyboardEvent): boolean {
    if (event.key !== 'Backspace' || event.ctrlKey || event.metaKey || event.altKey || this.bare() || !this.auth.user()) return false;
    if (editing(event.target) || covered()) return false;
    event.preventDefault();
    this.goBack();

    return true;
  }

  /**
   * **Tab belongs to the rail, and the arrows to the page** [255] — one
   * handler, because one place has to decide what a key means here
   * (`core/key-nav.ts` is where the finding and the measuring live).
   *
   * While the focus is on the rail, Tab and Shift+Tab walk the menu and wrap
   * at its ends rather than stepping off into the page behind it: the rail is
   * a list of places to go and that is the one thing Tab does here. **So do
   * ↑/↓** [257], the rail being a column and those the two keys a hand reaches
   * for in one; **both of the other two leave it for the page** — → opening a
   * menu item on its way [259] and ← opening nothing at all [312], which is
   * the way back for a reader who stepped into the menu and thought better of
   * it. That is the way in to the other half of the rule — the arrows move
   * about the page as a grid, ←/→ along a row and on into the row before or
   * after at its ends, ↑/↓ between the rows, and the page's two side edges
   * cross back into the rail [259][311].
   *
   * The bar over the page is in neither: it keeps the browser's own plain Tab.
   * So does everything on the page that is not a box or a record — the
   * toolbar, a row's pencil and bin, the filter chips — the arrows being about
   * the work and not the furniture around it.
   *
   * Everything a key must stand clear of is here, as it is for Backspace
   * above: nothing with a modifier held, nothing while a dialog, the
   * lightbox, a dropdown, the date picker or the search's list is up (each
   * answers the arrows for itself), nothing on a page that draws its own
   * screen, and nothing a box being typed into needs (`typing`).
   *
   * Reached from `onKey`, which is the component's one `keydown` listener.
   */
  private moveKey(event: KeyboardEvent): void {
    if (event.ctrlKey || event.metaKey || event.altKey || event.defaultPrevented) return;
    if (this.bare() || !this.auth.user()) return;
    const target = event.target as HTMLElement | null;
    const inRail = !!target?.closest('aside.sidebar');

    if (event.key === 'Tab') {
      // Not the rail's Tab: the page's and the bar's are the browser's.
      if (!inRail || !this.walkRail(target, event.shiftKey ? -1 : 1)) return;
      event.preventDefault();

      return;
    }

    const dir = ARROWS[event.key];
    // The bar keeps plain Tab and nothing else, as asked.
    if (!dir || owned(dir) || target?.closest('.app-top')) return;
    if (inRail) {
      // **The rail is a column, so ↑/↓ walk it** [257] — the same ring Tab
      // walks, because they are asked for the same thing: the item above and
      // the item below. It used to be that *any* arrow left the rail, which
      // made the two keys a reader reaches for first in a vertical menu the
      // two that threw them out of it.
      //
      // **And they walk into a folded group on the way** [315] — the `true`
      // here, and the one thing these two keys do that Tab does not: a group's
      // items are part of the column to the keys that read a column, and are
      // something to be got past to the key that gets past things.
      if (dir === 'up' || dir === 'down') {
        if (!this.walkRail(target, dir === 'down' ? 1 : -1, true)) return;
        event.preventDefault();

        return;
      }
      // **← is the way back into the page, and changes nothing** [312]: the
      // reader is already reading something, and a menu they have stepped into
      // and thought better of must have a way out that is not a page they did
      // not ask for. It was nothing at all until now, «there being nothing to
      // the left of the menu» — but what is to the left of the menu is the
      // page it is drawn over, and that is exactly what [311] made true at the
      // other end: ← off the page's first stop crosses into the rail, so ← in
      // the rail crosses back, and the two presses undo each other. Nothing is
      // opened and nothing is navigated: it falls through to the entry below,
      // which is the page's own first stop.
      //
      // **→ on a menu item opens it** [259] and goes on into the page it has
      // drawn — **and the mark is one of them** [313]. It is a link to the
      // dashboard and the mouse has always had it, so a keyboard that could
      // stand on it (Tab, ↑/↓, the ring is drawn round it) and not open it was
      // the one place in the rail where the two hands were offered different
      // things. Enter did work there, being the browser's own on a link; this
      // is about the key *this menu* is opened with.
      //
      // Still only those two: the rail also holds the pet.gov card, the
      // account and the way out, and an arrow that pressed *those* would open
      // another tab or log a clinic out of the app on the way past. → there
      // goes on meaning what it meant, which is a second way in that opens
      // nothing.
      if (dir === 'right' && target?.matches('.nav-item-link, .brand')) {
        event.preventDefault();
        this.openFromRail(target);

        return;
      }
    }
    if (!inRail && target && typing(target, dir)) return;
    // Out of the rail, the page is entered at its **first stop** by either
    // key — → where it opens nothing, ← as the way back out of the menu
    // [312] — which is why the direction is read as «right» here whatever was
    // pressed: a rail is to the left of everything, so there is no «back» into
    // the page to work out, only its beginning.
    const to = step(inRail ? null : target, inRail ? 'right' : dir);
    if (!to) {
      // **Both ends of the page are the menu** [259][311]: the rail is what is
      // to the left of the page, so ← off the first stop carries on into it
      // rather than stopping dead — and → off the **last** stop does the same,
      // the page being read as one line and the menu being what comes after
      // the end of it as well as before the beginning. So the two keys that
      // walk a page walk it round: a reader at the last field reaches the menu
      // by going on, rather than by going all the way back. ↑/↓ still stop at
      // the top and the bottom, those being the two edges a reader lands on by
      // accident, where a loop would hide that there is no more page.
      if (!inRail && dir !== 'up' && dir !== 'down' && this.toRail()) event.preventDefault();

      return;
    }
    event.preventDefault();
    to.focus();
    // A folded part of a card is a stop of its own, and reaching it opens it:
    // its fields are then stops of their own on the next press, which is how
    // the arrows get inside a card that opens as a list of its parts.
    if (to.matches('.section-head button[aria-expanded="false"]')) to.click();
  }

  /**
   * One step along the rail's ring, wrapping at its ends — Tab's move and
   * ↑/↓'s, which is why it is one method and not two [257]. Answers whether
   * there was a step to take: the key is only taken from the browser when
   * there was, so a rail off the side of the screen (a phone's shut drawer,
   * where `railRing` is empty) swallows nothing.
   *
   * `into` is the one difference between its two callers [315]: ↑/↓ **walk
   * into** a folded group they land on (`intoGroup`), Tab walks past it.
   */
  private walkRail(target: HTMLElement | null, by: 1 | -1, into = false): boolean {
    const ring = railRing();
    const at = target ? ring.indexOf(target) : -1;
    if (at < 0) return false;
    const to = ring[(at + by + ring.length) % ring.length];
    to.focus();
    if (into && to.matches('[data-menu][aria-expanded="false"]')) this.intoGroup(to, by);

    return true;
  }

  /**
   * **A folded group is walked into, and from the end the press came from**
   * [315]: ↓ onto one of the five headings opens it and goes on to the
   * **first** item inside, ↑ onto one opens it and goes on to the **last** —
   * which in both cases is the item the reader would have reached next had the
   * group already been open. So ↑/↓ read the rail as what it looks like, one
   * column of rows, and a group's items are in that column rather than behind
   * a press of their own: walking down the menu now walks the whole menu.
   *
   * It is the rail's half of what the arrows have always done to a **card's**
   * folded parts (`moveKey`'s `.section-head button[aria-expanded="false"]`,
   * [260]) — reaching a folded thing opens it — and goes one step further
   * because a group is a *list of places to go* and not a part of the record
   * being read: there is nothing to stop on in a heading whose own page does
   * not exist, so the press that opens it may as well arrive inside.
   *
   * Only a **folded** one, so nothing is opened that the reader shut: a
   * heading they have just closed with Enter is an ordinary stop, and an open
   * one is a stop as it always was (walking up out of the first item lands on
   * it). And Tab is untouched — it is the way **past** a group, which is the
   * thing auto-opening would otherwise take away from the keyboard.
   *
   * The items are written by `toggleMenu`'s own render, so the landing waits
   * for it (`afterNextRender`, as `foldRail` does) and gives up if the focus
   * has moved itself since, exactly as `enterPage` does: a reader who pressed
   * again in the meantime has asked for something else and their key wins.
   * `railRing` is what is filtered for the items rather than a selector of our
   * own, so «what can be walked to in the rail» stays one question with one
   * answer — the group folding away above may still be drawn, and is nobody's
   * stop while it goes.
   */
  private intoGroup(head: HTMLElement, by: 1 | -1): void {
    const menu = head.getAttribute('data-menu') as NavMenu;
    this.toggleMenu(menu);
    afterNextRender(() => {
      if (document.activeElement !== head) return;
      const items = this.foldParts(menu)?.items;
      const inside = items ? railRing().filter(el => items.contains(el)) : [];
      (by === 1 ? inside[0] : inside.at(-1))?.focus();
    }, { injector: this.injector });
  }

  /**
   * Into the rail from the page's left edge [259], landing on **the item for
   * the page being read** — a reader crossing back into the menu is looking
   * for somewhere else to go, and where they are is where that search starts
   * from. The last `active` of them and not the first: a page inside a group
   * lights the group's heading as well as its own item, and the item is the
   * more exact of the two. Answers whether there was a rail to go to, so a
   * phone's shut drawer keeps the key.
   */
  private toRail(): boolean {
    const ring = railRing();
    if (!ring.length) return false;
    const active = ring.filter(el => el.classList.contains('active'));
    (active.at(-1) ?? ring[0]).focus();

    return true;
  }

  /**
   * → on a menu item: **open it, and go on into the page** [259] — and on the
   * **mark** [313], which is the dashboard's link and so an item like any
   * other to a hand that cannot click it.
   *
   * A group's heading has no page of its own, so there it means what → means
   * in any tree — it opens the group, and on one already open it steps to the
   * first item inside, which is the next thing in the ring the group has just
   * drawn its items into.
   */
  private openFromRail(item: HTMLElement): void {
    if (item.tagName === 'BUTTON') {
      if (item.classList.contains('open')) this.walkRail(item, 1);
      else item.click();

      return;
    }
    item.click();
    // The page is drawn after the navigation ends, and its first stop with it,
    // so going in waits for that. An item for the page already open navigates
    // nowhere and there is nothing to wait for — by its `active` mark, or, for
    // the **mark** [313], which carries none, by the address itself: the
    // router ignores a navigation to the page already open, so without this
    // the wait below would run out and the keyboard would sit on the logo
    // having been told to go in.
    if (item.classList.contains('active') || (item as HTMLAnchorElement).pathname === location.pathname) {
      this.enterPage();

      return;
    }
    this.whenArrived(() => this.enterPage());
  }

  /**
   * Do something once the page asked for has actually arrived — the shape both
   * ways across the seam need: going **in** from the rail (`enterPage`) and
   * coming **back** to it (`goBack`), neither of which can act until the page
   * landed on has been drawn and its rail item marked active.
   *
   * Nothing waits for a navigation that never ends — a guard that sends the
   * reader elsewhere, or a link to the page already open that `active` did not
   * catch — or the wait would spend itself on the next page they open.
   */
  private whenArrived(run: () => void): void {
    const sub = this.router.events.subscribe(e => {
      if (!(e instanceof NavigationEnd)) return;
      sub.unsubscribe();
      run();
    });
    setTimeout(() => sub.unsubscribe(), ENTER_PAGE_WAIT_MS);
  }

  /**
   * The page's first stop, once the browser has drawn the page — and once
   * there **is** one [313]: a page whose stops arrive with its data (the
   * dashboard, whose every stop is a record's link) has none in the frame it
   * is drawn in, so this asks again until one appears or `ENTER_STOP_WAIT_MS`
   * is up. The whole page is measured by each ask, which is why it asks a few
   * times a second and not every frame, and why it stops at the first answer.
   *
   * **And only while the keyboard has not moved itself.** The reader asked for
   * the page and then went on using the menu — ↑/↓ to another item, Escape,
   * anything — and a focus of ours arriving a moment later would take the page
   * away from under a press they made since. Their key wins: this one simply
   * gives up.
   */
  private enterPage(): void {
    const from = document.activeElement;
    const until = Date.now() + ENTER_STOP_WAIT_MS;
    const look = (): void => {
      if (document.activeElement !== from) return;
      const to = step(null, 'right');
      if (to) {
        to.focus();

        return;
      }
      if (Date.now() < until) setTimeout(look, LOOK_EVERY_MS);
    };
    requestAnimationFrame(look);
  }

  /** The one that was clicked opens, and whichever was open closes with it; clicked again it closes itself. */
  protected toggleMenu(menu: NavMenu): void {
    const leaving = this.openMenu();
    const opening: NavMenu = leaving === menu ? '' : menu;
    this.openMenu.set(opening);
    // **Whichever was open folds away** [288], and is kept in the rail while it
    // does: the same movement as the opening, backwards, so the rail settles
    // instead of jumping. The scroll a shorter list cannot hold comes up with
    // it, frame by frame, which is what [287] could only let the browser do in
    // one step. Opening a group while another is open runs both at once, and
    // they are the same length, so the two ends of the rail meet.
    clearTimeout(this.shutTimer);
    this.shuttingMenu.set(leaving);
    // The **backstop**, and the whole of it for a reader who asks for no
    // motion: `foldRail` takes the leaving group out when its fold has
    // actually reached nothing, which is a thing only a fold that moves can
    // say. With the animations off there is nothing to watch and nothing to be
    // told of, so the clock does it, exactly as it did before [290].
    if (leaving) {
      this.shutTimer = setTimeout(() => this.shuttingMenu.set(''), FOLD_MS());
    }
    this.foldRail(opening, leaving);
  }

  /**
   * **The page opened is shown in the rail** where it has an item there: a
   * page opened from a link, a card or a search lands with its item lit but
   * possibly below the rail's fold — the groups are at its foot — and a rail
   * that says where you are says it only if it can be seen. Only when it is
   * out of sight, and only as far as it takes (the nearest edge, as a list
   * scrolled by the keyboard does), so a press in the rail — whose item is in
   * sight by being pressed — moves nothing. What is scrolled is the rail's own
   * list and never the page, as with an opened group [286] — and it glides
   * there, easing in and out (`glideBy`), so the eye follows the rail to the
   * item instead of finding it has jumped; instant under reduced motion.
   *
   * An item inside a group that this navigation has just unfolded is not
   * where it will be until the fold has run, so it is measured after that.
   * A page left before then measures nothing: a newer navigation asks again.
   */
  private showInRail(url: string): void {
    afterNextRender(() => requestAnimationFrame(() => {
      const nav = document.querySelector<HTMLElement>('.main-nav');
      const item = [...(nav?.querySelectorAll<HTMLElement>('a.nav-item-link.active') ?? [])].at(-1);
      if (!nav || !item || !nav.clientHeight) return; // no item, or a phone's shut drawer
      const reveal = (): void => {
        if (this.url() !== url || !item.isConnected) return;
        const band = bandOf(nav);
        const box = item.getBoundingClientRect();
        const top = band.top();
        const bottom = top + band.height();
        const px = box.top < top ? box.top - top - RAIL_CLEAR_PX
          : box.bottom > bottom ? box.bottom - bottom + RAIL_CLEAR_PX : 0;
        if (px) glideBy(nav, px, RAIL_GLIDE_MS, () => this.url() === url);
      };
      if (item.closest('.nav-fold')) setTimeout(reveal, FOLD_MS());
      else reveal();
    }), { injector: this.injector });
  }

  /** A group's heading, the box that folds under it, and the list inside that. */
  private foldParts(menu: NavMenu): { head: HTMLElement; fold: HTMLElement; items: HTMLElement } | null {
    if (!menu) return null;
    const head = document.querySelector<HTMLElement>(`.main-nav [data-menu="${menu}"]`);
    const fold = head?.nextElementSibling as HTMLElement | null;
    const items = fold?.querySelector<HTMLElement>('.nav-group');
    return head && fold?.classList.contains('nav-fold') && items ? { head, fold, items } : null;
  }

  /**
   * **An opened group is scrolled into the rail** [286]. The groups are at the
   * foot of the menu and each opens **in place**, pushing everything under it
   * down — so the lower ones opened largely or entirely below the fold, and a
   * reader who pressed «Περισσότερα» on a laptop was shown a chevron turning
   * and nothing else. What is scrolled is the **rail's own list** (`.main-nav`)
   * and never the page: a menu that moved the records behind it would be
   * answering one press with two things at once.
   *
   * How far, held still against what, and why it follows the fold rather than
   * jumping to where the group will be, are `core/fold.ts`'s — the same
   * movement is a card's folding parts [293] and so is written once, there.
   * What is this file's is which boxes are moving: the group opening, the group
   * folding away with it, and the rail they are both read in. The leaving group
   * is taken out of the rail by the same effect that scrolls the opening one
   * (`gone`), so the two halves end together and not merely after the same
   * number of milliseconds [290]; the timer in `toggleMenu` is what is left of
   * the old half, a backstop for a reader with no animations to watch.
   *
   * `afterNextRender` and not a `requestAnimationFrame` of our own, which runs
   * **before** the `@if` has written the items: the first version measured a
   * group that did not exist yet and moved nothing.
   */
  private foldRail(opening: NavMenu, leaving: NavMenu): void {
    if (!opening && !leaving) return;
    afterNextRender(() => {
      const open = this.foldParts(opening);
      const shut = this.foldParts(leaving);
      const nav = (open ?? shut)?.head.closest<HTMLElement>('.main-nav');
      if (!nav) return;
      followFold({
        open: open && { head: open.head, fold: open.fold },
        // The space under a group's list is part of what folding it away gives
        // back, and is in no height of it.
        shut: shut && { fold: shut.fold, under: () => below(shut.items) },
        seen: bandOf(nav),
        ours: () => this.openMenu() === opening,
        gone: () => {
          if (this.shuttingMenu() === leaving) this.shuttingMenu.set('');
        },
      });
    }, { injector: this.injector });
  }

  /**
   * Back to the page before (core/nav-back.ts), from wherever the arrow is
   * pressed [246]. Where this page opened on its own — a bookmark, a link in a
   * message, a reloaded tab whose trail is gone — there is nothing behind it,
   * and the arrow falls back to where the page itself says it belongs: its
   * `?return=` if it was given one; a **card's** own list, which is the page it
   * is a row of; and otherwise the dashboard, which is the one page every other
   * one of them is reached from.
   *
   * **And the keyboard lands on the menu** [311], on the item for the page
   * arrived at. Going back is the one move that leaves the keyboard nowhere:
   * whatever it was standing on is a box of a page that no longer exists, so
   * it fell to the body and the next arrow started the page again from the
   * top. The rail is where the reader is now — it says which page this is —
   * and it is one press from the page itself (→ on the active item enters it
   * at its first stop), so it is the way back **to** somewhere rather than the
   * way out of the last thing. It is the same landing `toRail` gives ←/→ off
   * the ends of a page, and the same for the key and for the arrow in the bar,
   * which is the same move by another hand.
   *
   * After the navigation and not with it: the page landed on has to be drawn
   * before its rail item is the active one, and a frame later still before the
   * focus can be put on it.
   */
  protected goBack(): void {
    const url = this.url();
    const table = /^\/records\/([^/?#]+)\/[^/?#]/.exec(url)?.[1] ?? '';
    const asked = this.router.parseUrl(url).queryParams['return'];
    this.navBack.back(safeReturn(typeof asked === 'string' ? asked : null, table ? `/records/${table}` : '/'));
    this.whenArrived(() => requestAnimationFrame(() => this.toRail()));
  }

  protected async logout(): Promise<void> {
    leaving(true);
    await this.auth.logout(() => goToLogin());
  }

  /** Leave an impersonated account and go back to the administration pages. */
  protected async stopImpersonating(): Promise<void> {
    try {
      await this.auth.stopImpersonating();
      this.router.navigate(['/admin']);
    } catch {
      // the session may already be the admin's again; a reload sorts it out
    }
  }
}
