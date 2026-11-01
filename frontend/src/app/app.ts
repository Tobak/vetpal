import { Component, HostListener, computed, inject, signal } from '@angular/core';
import { NavigationCancel, NavigationEnd, NavigationError, Router, RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';
import { filter } from 'rxjs';
import { Auth, goToLogin } from './core/auth';
import { Flash } from './core/flash';
import { I18n, LANGS, Lang } from './core/i18n';
import { Loading } from './core/loading';
import { Meta } from './core/meta';
import { PET_GOV_URL } from './core/pet-gov';
import { ScrollMemory } from './core/scroll-memory';
import { Updates } from './core/updates';
import { ConfirmDialog } from './shared/confirm-dialog';
import { Lightbox } from './shared/lightbox';
import { Flag, Icon, Spinner } from './shared/icons';

/** Page frame: navbar (collapses on small screens), language flags, messages, loading screen. */
@Component({
  selector: 'app-root',
  imports: [RouterOutlet, RouterLink, RouterLinkActive, Flag, Icon, Spinner, ConfirmDialog, Lightbox],
  templateUrl: './app.html',
})
export class App {
  protected auth = inject(Auth);
  protected i18n = inject(I18n);
  protected meta = inject(Meta);
  protected flash = inject(Flash);
  protected loading = inject(Loading);
  protected updates = inject(Updates);
  private scroll = inject(ScrollMemory);
  private router = inject(Router);
  protected readonly langs = LANGS;
  protected readonly petGovUrl = PET_GOV_URL;
  protected menuOpen = signal(false);
  protected langOpen = signal(false);
  protected stockOpen = signal(false);
  protected booksOpen = signal(false);
  protected url = signal('');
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
  protected currentLang = computed(() => LANGS.find(l => l.code === this.i18n.lang()) ?? LANGS[0]);
  /** Until the first page is ready (sign-in check, table definitions), the start-up screen stays up. */
  protected booting = signal(true);

  constructor() {
    this.updates.start(); // a new build while this tab is open
    this.scroll.start(); // coming back to a page comes back to where it was read
    // Close the mobile menu after choosing a page.
    this.router.events.pipe(filter(e => e instanceof NavigationEnd)).subscribe(e => {
      this.menuOpen.set(false);
      this.stockOpen.set(false);
      this.booksOpen.set(false);
      this.url.set(e.urlAfterRedirects);
    });
    this.router.events
      .pipe(filter(e => e instanceof NavigationEnd || e instanceof NavigationCancel || e instanceof NavigationError))
      .subscribe(() => this.booting.set(false));
  }

  protected chooseLang(code: Lang): void {
    this.i18n.lang.set(code);
    this.langOpen.set(false);
    this.auth.saveLocale(code).catch(() => undefined); // signed in: the account keeps it (best effort)
  }

  /** The language list and the two menu groups close on any click elsewhere, or Escape. */
  @HostListener('document:click')
  @HostListener('document:keydown.escape')
  protected closeLang(): void {
    this.langOpen.set(false);
    this.stockOpen.set(false);
    this.booksOpen.set(false);
  }

  /**
   * The books' lists open the way money is read: the entries newest first,
   * since the generic list otherwise sorts by code, which for E001… is the
   * order they happened to be made in. The other lists keep their own order.
   */
  protected booksOrder(table: string): Record<string, string> | null {
    return table === 'ledger_entries' ? { sort: 'entry_date', dir: 'desc' } : null;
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
