import { Component, HostListener, Injector, afterNextRender, computed, effect, inject, signal } from '@angular/core';
import { NavigationCancel, NavigationEnd, NavigationError, Router, RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';
import { filter } from 'rxjs';
import { Auth, goToLogin } from './core/auth';
import { Flash, safeReturn } from './core/flash';
import { I18n, Lang } from './core/i18n';
import { Installable } from './core/installable';
import { ARROWS, covered, editing, owned, railRing, step, typing } from './core/key-nav';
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
 * How long → out of the menu waits for the page it opened before giving up on
 * going in (`openFromRail`). Long enough for a lazy chunk on a slow line, and
 * short enough that a navigation which never ends is forgotten rather than
 * spent on whatever the reader opens next.
 */
const ENTER_PAGE_WAIT_MS = 4000;

/**
 * How long a group of the rail takes to fold open or away — **the stylesheet's
 * own figure** (`--fold-ms`), read once, so the two halves of one movement
 * cannot drift apart [288]: the fold is the CSS animation's, the scrolling
 * that rides along with it and the moment the items are taken out of the rail
 * are this file's, and all three are the same length by construction. Read
 * lazily because the first call happens long after the stylesheet is there,
 * and kept, because it cannot change under a running app.
 */
let foldMs: number | undefined;

function FOLD_MS(): number {
  if (foldMs === undefined) {
    // In seconds or in milliseconds: the stylesheet is written in `ms` and the
    // build's minifier rewrites it to `.3s`, which read as a figure alone is
    // a third of a millisecond — the items would be taken out of the rail
    // before the first frame of the fold.
    const token = getComputedStyle(document.documentElement).getPropertyValue('--fold-ms').trim();
    const figure = parseFloat(token);
    foldMs = figure > 0 ? (token.endsWith('ms') ? figure : figure * 1000) : 300;
  }

  return foldMs;
}

/** The space an element keeps under it, which is part of what it takes up and is in no height. */
function below(el: HTMLElement): number {
  return parseFloat(getComputedStyle(el).marginBottom) || 0;
}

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
    if (this.pickerKey(event) || this.backKey(event)) return;
    this.moveKey(event);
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
   * Nothing is taken from the keyboard by this, and nothing is **needed** of
   * it either since [263], ↑/↓ changing a select again (`core/key-nav.ts`): it
   * is the way to **see** the options before answering, which is the one thing
   * stepping blind through them cannot do, and so it stays.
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
   * for in one; **→ is the way out of it** and ← is nothing, which is the way
   * in to the other half of the rule — the arrows move about the page as a
   * grid, ←/→ along a row and on into the row before or after at its ends,
   * ↑/↓ between the rows.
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
      // the item below. Only → is the way out of it, and ← is nothing at all,
      // there being nothing to the left of the menu. It used to be that *any*
      // arrow left the rail, which made the two keys a reader reaches for
      // first in a vertical menu the two that threw them out of it.
      if (dir === 'up' || dir === 'down') {
        if (!this.walkRail(target, dir === 'down' ? 1 : -1)) return;
        event.preventDefault();

        return;
      }
      if (dir === 'left') return;
      // **→ on a menu item opens it** [259] and goes on into the page it has
      // drawn. Only on a menu item: the rail also holds the mark, the pet.gov
      // card, the account and the way out, and an arrow that pressed *those*
      // would log a clinic out of the app on the way past. → there goes on
      // meaning what it meant, which leaves a way into the page that opens
      // nothing.
      if (target?.classList.contains('nav-item-link')) {
        event.preventDefault();
        this.openFromRail(target);

        return;
      }
    }
    if (!inRail && target && typing(target, dir)) return;
    // Out of the rail, the page is entered at its first stop: → is the one
    // arrow that leaves it, and a rail is on the left of everything, so there
    // is no «back» out of it to work out.
    const to = step(inRail ? null : target, inRail ? 'right' : dir);
    if (!to) {
      // **← off the page's first stop goes to the menu** [259]: the rail is
      // what is to the left of the page, so the arrow that runs out of page
      // carries on into it rather than stopping dead. Every other edge still
      // stops — a page is not a loop — and the one arrow that crosses back is
      // the one that crossed out.
      if (!inRail && dir === 'left' && this.toRail()) event.preventDefault();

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
   */
  private walkRail(target: HTMLElement | null, by: 1 | -1): boolean {
    const ring = railRing();
    const at = target ? ring.indexOf(target) : -1;
    if (at < 0) return false;
    ring[(at + by + ring.length) % ring.length].focus();

    return true;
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
   * → on a menu item: **open it, and go on into the page** [259].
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
    // nowhere and there is nothing to wait for.
    if (item.classList.contains('active')) {
      this.enterPage();

      return;
    }
    const sub = this.router.events.subscribe(e => {
      if (!(e instanceof NavigationEnd)) return;
      sub.unsubscribe();
      this.enterPage();
    });
    // Nothing waits for a navigation that never ends — a guard that sends the
    // reader elsewhere, or a link to the page already open that `active` did
    // not catch — or the wait would spend itself on the next page they open.
    setTimeout(() => sub.unsubscribe(), ENTER_PAGE_WAIT_MS);
  }

  /** The page's first stop, once the browser has drawn the page. */
  private enterPage(): void {
    requestAnimationFrame(() => step(null, 'right')?.focus());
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

  /** A group's heading, the box that folds under it, and the list inside that. */
  private foldParts(menu: NavMenu): { head: HTMLElement; fold: HTMLElement; items: HTMLElement } | null {
    if (!menu) return null;
    const head = document.querySelector<HTMLElement>(`.main-nav [data-menu="${menu}"]`);
    const fold = head?.nextElementSibling as HTMLElement | null;
    const items = fold?.querySelector<HTMLElement>('.nav-group');
    return head && fold?.classList.contains('nav-fold') && items ? { head, fold, items } : null;
  }

  /**
   * **One effect for both halves of the movement** [290]: the group opening
   * and the group folding away are watched together, scrolled together and
   * ended together, because they are one thing happening to one rail and not
   * two things that happen to take the same time. What was two — a
   * `ResizeObserver` on the opening and a timer on the closing — stopped at
   * the opening's own end, so the last frames of the fold above went
   * uncorrected; and the leaving group left the rail by the clock rather than
   * when it had actually gone. Now a single observer watches whichever of the
   * two is there, the scroll is worked out again on any frame in which
   * **either** moves, the leaving group is taken out the moment its fold is
   * worth nothing, and the watching ends when the one has grown and the other
   * has gone. The timer in `toggleMenu` is what is left of the old half: a
   * backstop for a reader with no animations to watch.
   *
   * **An opened group is scrolled into the rail** [286]. The groups are at the
   * foot of the menu and each opens **in place**, pushing everything under it
   * down — so the lower ones opened largely or entirely below the fold, and a
   * reader who pressed «Περισσότερα» on a laptop was shown a chevron turning
   * and nothing else. What is scrolled is the **rail's own list** (`.main-nav`)
   * and never the page: a menu that moved the records behind it would be
   * answering one press with two things at once.
   *
   * It scrolls as **little** as it can — down only until the last item is in,
   * and never past the heading itself, so a group taller than the rail is read
   * from its top and not from its middle. A group already whole in the rail
   * moves nothing at all.
   *
   * It **follows the fold down** rather than jumping to where the group will
   * be: a `ResizeObserver` on the folding box scrolls the rail by what has
   * grown, on each frame of the growth, so the motion the reader sees is the
   * unfolding itself and the last item is in view the moment there is one.
   * Each nudge is `instant` for exactly that reason — the easing is the
   * fold's, and a smooth scroll retargeted every frame would be a second
   * animation chasing the first [246].
   *
   * **What is held still is the heading's place on the screen**, and never a
   * figure in the rail's own scroll [289]. A group opened while another is
   * folding away has that other one's height disappearing above it, so the
   * same heading stands at a different place in the list on every frame — and
   * a target worked out from the list therefore drifted upwards by exactly the
   * leaving group's height while the fold pushed the other way. Measured at
   * the foot of a rail already scrolled to its end, «Περισσότερα» opened over
   * a closing «Είδη ζώων»: asked for 262, then 195, then 188, then 178, of a
   * rail that could give 150 and then 178 — so the scroll went down to 183
   * and came back up to 177, and that little shudder at the end is what a
   * reader saw. Read as a **seat** instead, the sum comes out the same on
   * every frame however much has gone from above it: the group being left
   * folds away over the top of the rail, the heading that was pressed does not
   * move under the pointer, and the clamp the rail's end puts on a scroll is
   * agreed with rather than argued with, because it is holding the very same
   * thing. It is also why a nudge is a `scrollBy` of the difference and not a
   * `scrollTo` of a figure: the difference is measured again every frame, so
   * whatever the rail's end did to the last one is already in it.
   *
   * **But the seat is a band and not a place** [290], and the group folding
   * away counts as already gone. Holding the pressed heading at the one place
   * it was pressed means pushing it back **down** when the group above it
   * folds away — the rise it was going to make anyway, paid for by scrolling
   * the whole rail up, and paid back a few frames later when the arriving
   * items want the room. That is the jitter a reader saw on opening a group
   * below an open one, and it is loudest where the opened group is taller
   * than the rail: «Έσοδα/Έξοδα» opened over a closing «Κτηνιατρείο» at the
   * foot of a 183px rail asked for −14.6, −20.9, **+8.5**, −2.9 — up 35,
   * down 8, up 3. So the rail is asked for nothing at all while the heading
   * is somewhere between **down to where the items arriving under it need the
   * room** and **up to the top edge**, and what counts as the top edge is the
   * fold still to go above it: the heading rides that down for free, the two
   * folds being one movement rather than one movement and a thing happening
   * to it. The same case now asks for some thirty pixels in thirty-eight
   * nudges and **every one of them the same way**.
   *
   * Three things about the measurement, each of them learned the hard way:
   *
   * - `afterNextRender` and not a `requestAnimationFrame` of our own, which
   *   runs **before** the `@if` has written the items: the first version
   *   measured a group that did not exist yet and moved nothing.
   * - The room asked for is the one the fold takes up **now** and not the one
   *   the items will add up to: the two end in the same place, and the one
   *   that reads the fold is the one that arrives there with it.
   * - And it cannot be asked **once**, however late, because a scroll is
   *   clamped to what there is to scroll **at the moment it is asked for**:
   *   while the items are folded the rail is shorter than it is about to be,
   *   so an early ask is cut short (measured: 20.7px of the last item left
   *   under the edge) and a late one depends on knowing when late is. Two
   *   things were tried and thrown away — waiting for the fold's own
   *   animation (`getAnimations()` is empty on a list the browser has not
   *   styled yet, and in a throttled tab its `finished` never settles: the
   *   first group opened after a page load scrolled nowhere) and a timer of
   *   `FOLD_MS`, which in that same throttled tab fired while the fold was
   *   still 10px tall. What the fold is actually doing is a thing the browser
   *   will tell us, so it is asked.
   *
   * Everything stops the moment the reader presses again, and the observer
   * gives up by itself after the folds have had many times their own time to
   * finish.
   */
  private foldRail(opening: NavMenu, leaving: NavMenu): void {
    if (!opening && !leaving) return;
    afterNextRender(() => {
      const open = this.foldParts(opening);
      const shut = this.foldParts(leaving);
      const nav = (open ?? shut)?.head.closest<HTMLElement>('.main-nav');
      if (!nav) return;
      /** Where a heading is **on the screen**: its top edge, down from the rail's own. */
      const seat = (el: HTMLElement): number => el.getBoundingClientRect().top - nav.getBoundingClientRect().top - nav.clientTop;
      // What is still above the pressed heading and is **certainly going**:
      // the fold on its way out, when it is above this one. The heading rides
      // it down for nothing, so the rail is not asked to pay for that rise.
      const over = !!open && !!shut && !!(open.head.compareDocumentPosition(shut.fold) & Node.DOCUMENT_POSITION_PRECEDING);
      const going = (): number => (over && shut ? shut.fold.getBoundingClientRect().height + below(shut.items) : 0);
      // The share of it the heading may ride down: all of it where that still
      // leaves the heading in the rail, and exactly as much as lands it on the
      // top edge where it does not — so a heading the leaving group would
      // carry over the top comes down with the fold instead of being pulled
      // back in one step the moment it is pressed.
      const went = going();
      const share = went > 0 && open ? Math.max(Math.min(seat(open.head) / went, 1), 0) : 0;
      const show = (): void => {
        if (!open) return;
        const takes = open.head.offsetHeight + below(open.head) + open.fold.getBoundingClientRect().height;
        // The band the heading is kept inside, and nowhere in particular
        // within it: down to make room for the items arriving under it, up to
        // keep it off the top edge, and not at all between the two.
        const low = going() * share;
        const high = Math.max(nav.clientHeight - takes, low);
        const at = seat(open.head);
        const off = at - Math.min(Math.max(at, low), high);
        if (Math.abs(off) >= 0.5) nav.scrollBy({ top: off, behavior: 'instant' });
      };
      // **Nothing here asks whether the fold has finished** [290], because a
      // box is told to measure itself only when it has changed: the last frame
      // of the growth is the last callback, and after it there is nothing to
      // correct and nothing arrives to correct it. What was asked before —
      // whether the box is as tall as the list inside it — was a figure the
      // list's own padding is now part of (`nav-pad`), so it came true some
      // six pixels early and left the last of the fold uncorrected. The cap is
      // what ends the watching: a fold that never finishes at all (a tab put
      // in the background mid-animation, where a frame can be a second apart)
      // leaves nothing behind watching a rail nobody is folding.
      let out = !shut;
      const folding = new ResizeObserver(() => {
        // Pressed again: the rail is the next press's effect to hold, not ours.
        if (this.openMenu() !== opening) return folding.disconnect();
        show();
        // And the leaving group is out of the rail the moment its fold is
        // worth nothing — the same effect, on the same frame, rather than a
        // clock of its own.
        if (!out && shut && shut.fold.getBoundingClientRect().height < 1) {
          out = true;
          if (this.shuttingMenu() === leaving) this.shuttingMenu.set('');
        }
      });
      if (open) folding.observe(open.fold);
      if (shut) folding.observe(shut.fold);
      setTimeout(() => folding.disconnect(), FOLD_MS() * 25);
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
