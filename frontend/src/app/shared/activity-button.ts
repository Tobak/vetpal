import { Component, computed, inject } from '@angular/core';
import { Activity, BADGE_POLL_MS } from '../core/activity';
import { Chat } from '../core/chat';
import { I18n } from '../core/i18n';
import { NavCounts } from '../core/nav-counts';
import { pollWhileVisible } from '../core/poll';
import { Icon } from './icons';

/**
 * The activity log's way in [342]: a button in the bar beside the chat's,
 * with what the others in the practice did that this reader has not seen.
 *
 * Drawn only where there is a log — a practice of one has nobody else's acts
 * (`NavCounts.activity()` is the server's `null`). The two panels share the
 * corner they open in, so opening this one shuts the chat's.
 *
 * **The figure is live** [343]: the button asks for it every
 * `BADGE_POLL_MS` in a visible tab while the panel is shut, and at once when
 * the tab is come back to, rather than waiting for the minute-long
 * `/nav-counts` poll — so a colleague's act shows on everybody's button within
 * seconds, each person counting only what the others did since they looked.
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
    pollWhileVisible(() => this.activity.refreshFigure(), BADGE_POLL_MS);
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
