import { Component, inject } from '@angular/core';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { Install } from '../core/install';
import { Icon } from './icons';

/**
 * «Bookmark this page», in the bar of the login page — the page a clinic opens
 * every morning, and so the one worth keeping among the browser's bookmarks.
 *
 * **No browser lets a page bookmark itself**: IE's `window.external.AddFavorite`
 * and Firefox's `sidebar.addPanel` are gone, and nothing replaced them. So the
 * button says **how**, as the portal's «Install the app» does where it cannot
 * do it itself: on an iPhone or iPad it opens the share sheet, whose «Add
 * Bookmark» is one tap away; on another phone it points at the browser's menu
 * and its ☆; on a computer it names the key, ⌘D on a Mac and Ctrl+D elsewhere.
 * It is drawn in the same shape as the theme switch beside it.
 */
@Component({
  selector: 'app-bookmark-button',
  imports: [Icon],
  host: { class: 'theme-switch' },
  template: `
    <button type="button" class="lang-current theme-current" [attr.aria-label]="i18n.t('Bookmark this page')"
            [title]="i18n.t('Bookmark this page')" (click)="bookmark()">
      <app-icon name="bookmark" />
    </button>
  `,
})
export class BookmarkButton {
  protected i18n = inject(I18n);
  private flash = inject(Flash);
  private device = inject(Install);

  protected async bookmark(): Promise<void> {
    if (this.device.mobile()) {
      if (this.device.iosLike() && navigator.share) {
        try {
          await navigator.share({ title: document.title, url: location.href });
        } catch {
          // Closed without choosing: nothing to say.
        }
        return;
      }
      this.flash.next(this.i18n.t("Open your browser's menu and tap ☆ to bookmark this page."));
      return;
    }
    const mac = /Mac/.test(navigator.platform);
    this.flash.next(this.i18n.t('Press %s to bookmark this page.', mac ? '⌘D' : 'Ctrl+D'));
  }
}
