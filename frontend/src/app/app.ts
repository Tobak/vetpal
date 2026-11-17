import { Component, HostListener, computed, effect, inject, signal } from '@angular/core';
import { NavigationCancel, NavigationEnd, NavigationError, Router, RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';
import { filter } from 'rxjs';
import { Auth, goToLogin } from './core/auth';
import { Flash, safeReturn } from './core/flash';
import { I18n, Lang } from './core/i18n';
import { Installable } from './core/installable';
import { ARROWS, owned, railRing, step, typing } from './core/key-nav';
import { Loading } from './core/loading';
import { Meta } from './core/meta';
import { NavBack } from './core/nav-back';
import { PET_GOV_URL } from './core/pet-gov';
import { SLOW_POLL_MS, pollWhileVisible } from './core/poll';
import { RequestsWaiting } from './core/requests-waiting';
import { ScrollMemory } from './core/scroll-memory';
import { Updates } from './core/updates';
import { stopped } from './core/stopped';
import { ConfirmDialog } from './shared/confirm-dialog';
import { Lightbox } from './shared/lightbox';
import { LangSwitch } from './shared/lang-switch';
import { ThemeSwitch } from './shared/theme-switch';
import { GlobalSearch } from './shared/global-search';
import { ScrollTop } from './shared/scroll-top';
import { Icon, IconName, Spinner } from './shared/icons';

/** The rail's folding groups, by name; '' is none of them open. */
type NavMenu = '' | 'kinds' | 'clinic' | 'stock' | 'books' | 'more';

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
  imports: [RouterOutlet, RouterLink, RouterLinkActive, Icon, LangSwitch, ThemeSwitch, GlobalSearch, ScrollTop, Spinner, ConfirmDialog, Lightbox],
  templateUrl: './app.html',
})
export class App {
  protected auth = inject(Auth);
  protected i18n = inject(I18n);
  protected meta = inject(Meta);
  protected flash = inject(Flash);
  protected loading = inject(Loading);
  protected updates = inject(Updates);
  /** How many appointment requests are waiting: the badge on the menu item. */
  protected waiting = inject(RequestsWaiting);
  private scroll = inject(ScrollMemory);
  /** Whether there is a page behind this one, and the way back to it. */
  private navBack = inject(NavBack);
  private installable = inject(Installable);
  private router = inject(Router);
  protected readonly petGovUrl = PET_GOV_URL;
  protected menuOpen = signal(false);
  /**
   * Which of the bar's five dropdowns is open, '' when none is: one signal
   * and not five booleans, so they close one another by construction instead
   * of by every button remembering to turn the others off — which is four
   * lines per button and five places to forget the fifth.
   */
  protected openMenu = signal<NavMenu>('');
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
    return ['/import', '/how-to', '/support'].some(p => url.startsWith(p));
  });
  /** The tables standing with the calendar, and the rest of the main ones after them. */
  protected calendarTables = (): string[] => this.WITH_CALENDAR.filter(t => this.meta.table(t));
  protected mainTables = (): string[] => this.meta.names(false).filter(t => !this.WITH_CALENDAR.includes(t));
  /** Until the first page is ready (sign-in check, table definitions), the start-up screen stays up. */
  protected booting = signal(true);
  /**
   * The one menu item that carries a number. A request is the only record in
   * VetPal that somebody **outside** the clinic creates, so it is the only
   * one that can turn up while nobody here is looking — which is what a badge
   * on a menu is for. Every other list is as long as the clinic last made it.
   */
  protected readonly WAITING_TABLE = RequestsWaiting.TABLE;
  /**
   * What the badge says, '' when it says nothing. Capped, because the number
   * sits in a row whose width is measured: «99+» is three characters and a
   * clinic that has let two hundred pile up has long since stopped reading
   * the exact figure.
   */
  protected badge = computed(() => {
    const waiting = this.waiting.mine() ? this.waiting.count() : 0;

    return waiting === 0 ? '' : waiting > 99 ? '99+' : String(waiting);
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
   * The letters in the circle at the foot of the rail. Two at most, from the
   * first two words of the name — which is a first and a last name in all four
   * languages, and one letter where somebody has given only one word.
   */
  protected initials = computed(() => (this.auth.user()?.name ?? '')
    .split(/\s+/).filter(Boolean).slice(0, 2).map(w => [...w][0] ?? '').join(''));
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
    // The three that are about working the app rather than about the clinic's
    // records: a spreadsheet brought in, the guide, and writing to us. None of
    // them is opened in the course of a morning, which is why they are a group
    // and not three rows of the rail [193]. «Help & feedback» passes the page
    // it was opened from, sent with the message.
    { key: 'more', label: 'More', icon: 'book', tables: () => [],
      pages: [
        { link: '/import', label: 'Import', icon: 'upload' },
        { link: '/how-to', label: 'How to', icon: 'book' },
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
    products: 'box', stock_batches: 'box', stock_usage: 'box',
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
      // The rail shows where you are [228]: the group holding the page just
      // opened unfolds, and whichever was open before folds with it. On the
      // old bar this line read `set('')` — a dropdown over the page had to be
      // got rid of, and that is all it could do. A column has room to answer
      // the better question, which is «where am I», and the answer costs one
      // find: an address that belongs to no group closes them all exactly as
      // before.
      this.openMenu.set(this.groups().find(g => g.here())?.key ?? '');
      // Installable where the portal is read and nowhere else [226].
      this.installable.forUrl(e.urlAfterRedirects);
    });
    this.router.events
      .pipe(filter(e => e instanceof NavigationEnd || e instanceof NavigationCancel || e instanceof NavigationError))
      .subscribe(() => this.booting.set(false));

    // The badge's number. Asked the moment there is somebody with a queue to
    // count — and again when that changes, so signing out clears it and
    // signing in as somebody else does not inherit it.
    effect(() => {
      this.waiting.mine();
      void this.waiting.refresh();
    });
    // And then seldom, while the tab is looked at: a request arrives from
    // outside the clinic, so nothing in here would otherwise notice it. It is
    // the cheapest question the app asks — one indexed COUNT, no joins — which
    // is what makes a timer worth it at all (core/poll.ts).
    pollWhileVisible(() => this.waiting.refresh(), SLOW_POLL_MS);
  }

  /**
   * Whether the page now open asked for the app's top to be left off. It is the
   * deepest route that says so, since the page itself is a child of the signed-in
   * shell — being bare is about how it is drawn, not about who may see it.
   */
  private wantsNoChrome(): boolean {
    let route = this.router.routerState.snapshot.root;
    while (route.firstChild) {
      route = route.firstChild;
    }

    return route.data['bare'] === true;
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
   * **Backspace goes back** [252], the way it did in every browser until they
   * took it away — and the way a clinic's hand still expects, a card being
   * something you back out of. It is the same way out as the bar's arrow, so
   * it lands where the arrow lands: the page before, as it was read.
   *
   * It is a **key**, so everything a key must stand clear of is here. Not
   * while anything is being typed into (`input`, `textarea`, a select or a
   * box the page has made editable), where Backspace is a rubber and taking
   * the page away under a half-written word would be the worst thing in the
   * app. Not with a modifier held, which belongs to the browser. Not while a
   * dialog, the lightbox or the search's own list is open: the top thing on
   * the screen is what a key is about, and each of those answers Escape for
   * itself. And not on a page that draws its own screen (`bare()`), which has
   * no arrow either.
   */
  @HostListener('document:keydown', ['$event'])
  protected onBackKey(event: KeyboardEvent): void {
    if (event.key !== 'Backspace' || event.ctrlKey || event.metaKey || event.altKey || this.bare() || !this.auth.user()) return;
    const target = event.target as HTMLElement | null;
    if (target?.closest('input, textarea, select, [contenteditable="true"]')) return;
    if (document.querySelector('.dialog-backdrop, .lightbox, .search-hits')) return;
    event.preventDefault();
    this.goBack();
  }

  /**
   * **Tab belongs to the rail, and the arrows to the page** [255] — one
   * handler, because one place has to decide what a key means here
   * (`core/key-nav.ts` is where the finding and the measuring live).
   *
   * While the focus is on the rail, Tab and Shift+Tab walk the menu and wrap
   * at its ends rather than stepping off into the page behind it: the rail is
   * a list of places to go and that is the one thing Tab does here. An **arrow
   * is the way out of it**, which is also the way in to the other half of the
   * rule — the arrows move about the page as a grid, ←/→ along a row and on
   * into the row before or after at its ends, ↑/↓ between the rows.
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
   */
  @HostListener('document:keydown', ['$event'])
  protected onMoveKey(event: KeyboardEvent): void {
    if (event.ctrlKey || event.metaKey || event.altKey || event.defaultPrevented) return;
    if (this.bare() || !this.auth.user()) return;
    const target = event.target as HTMLElement | null;
    const inRail = !!target?.closest('aside.sidebar');

    if (event.key === 'Tab') {
      const ring = inRail ? railRing() : [];
      const at = target ? ring.indexOf(target) : -1;
      if (at < 0) return; // not the rail's Tab: the page's and the bar's are the browser's
      event.preventDefault();
      ring[(at + (event.shiftKey ? -1 : 1) + ring.length) % ring.length].focus();

      return;
    }

    const dir = ARROWS[event.key];
    // The bar keeps plain Tab and nothing else, as asked.
    if (!dir || owned(dir) || target?.closest('.app-top')) return;
    if (!inRail && target && typing(target, dir)) return;
    // Out of the rail, the page is entered at its first stop whichever arrow
    // was pressed: a rail is on the left of everything, so there is no «back»
    // out of it to work out.
    const to = step(inRail ? null : target, inRail ? 'right' : dir);
    if (!to) return;
    event.preventDefault();
    to.focus();
    // A folded part of a card is a stop of its own, and reaching it opens it:
    // its fields are then stops of their own on the next press, which is how
    // the arrows get inside a card that opens as a list of its parts.
    if (to.matches('.section-head button[aria-expanded="false"]')) to.click();
  }

  /** The one that was clicked opens, and whichever was open closes with it; clicked again it closes itself. */
  protected toggleMenu(menu: NavMenu): void {
    this.openMenu.set(this.openMenu() === menu ? '' : menu);
  }

  /**
   * Back to the page before (core/nav-back.ts), from wherever the arrow is
   * pressed [246]. Where this page opened on its own — a bookmark, a link in a
   * message, a reloaded tab whose trail is gone — there is nothing behind it,
   * and the arrow falls back to where the page itself says it belongs: its
   * `?return=` if it was given one; a **card's** own list, which is the page it
   * is a row of; and otherwise the dashboard, which is the one page every other
   * one of them is reached from.
   */
  protected goBack(): void {
    const url = this.url();
    const table = /^\/records\/([^/?#]+)\/[^/?#]/.exec(url)?.[1] ?? '';
    const asked = this.router.parseUrl(url).queryParams['return'];
    this.navBack.back(safeReturn(typeof asked === 'string' ? asked : null, table ? `/records/${table}` : '/'));
  }

  protected async logout(): Promise<void> {
    await this.auth.logout();
    goToLogin();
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
