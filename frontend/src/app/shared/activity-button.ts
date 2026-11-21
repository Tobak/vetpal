import { Component, computed, inject } from '@angular/core';
import { Activity } from '../core/activity';
import { Chat } from '../core/chat';
import { I18n } from '../core/i18n';
import { NavCounts } from '../core/nav-counts';
import { askOnReturn } from '../core/poll';
import { Icon } from './icons';

/**
 * The activity log's way in [342]: a button in the bar beside the chat's,
 * with what the others in the practice did that this reader has not seen.
 *
 * Drawn only where there is a log — a practice of one has nobody else's acts
 * (`NavCounts.activity()` is the server's `null`). The two panels share the
 * corner they open in, so opening this one shuts the chat's.
 *
 * **The figure rides `/nav-counts`** [343]: the minute's poll every page
 * already makes carries it, so a colleague's act shows on everybody's button
 * within a minute, each person counting only what the others did since they
 * looked. The button asks on its own only when the tab is **come back to**,
 * where waiting up to a minute would show a stale figure to somebody who has
 * just looked. It used to ask every ten seconds besides: 360 requests an hour
 * per open screen, most of the app's polling, for a figure nobody needs to
 * the second — the panel itself, once opened, still polls every five.
 */
@Component({
  selector: 'app-activity-button',
  imports: [Icon],
  host: { class: 'topbar-chat-host' },
  template: `
    @if (activity.exists()) {
      <button type="button" class="topbar-chat" [class.open]="activity.open()" [attr.aria-expanded]="activity.open()"
              aria-controls="activity-dock" [title]="says()" [attr.aria-label]="says()" (click)="press()">
        <app-icon name="clock" [size]="18" />
        @if (figure(); as n) { <span class="chat-count">{{ n }}</span> }
      </button>
    }
  `,
})
export class ActivityButton {
  protected i18n = inject(I18n);
  protected activity = inject(Activity);
  private chat = inject(Chat);
  private counts = inject(NavCounts);

  constructor() {
    askOnReturn(() => this.activity.refreshFigure());
  }

  /** The figure, capped as the chat's is; '' for none. */
  protected figure = computed(() => {
    const n = this.counts.activity() ?? 0;

    return n === 0 ? '' : n > 9 ? '9+' : String(n);
  });

  protected says = computed(() => {
    const n = this.counts.activity() ?? 0;

    return n === 0 ? this.i18n.t('Activity') : this.i18n.t('Activity') + ' — ' + this.i18n.t('New: %d', n);
  });

  protected press(): void {
    this.chat.shut();
    this.activity.toggle();
  }
}
