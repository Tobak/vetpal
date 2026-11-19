import { Component, computed, inject } from '@angular/core';
import { Activity } from '../core/activity';
import { Chat } from '../core/chat';
import { I18n } from '../core/i18n';
import { Icon } from './icons';

/**
 * The way into the clinic's conversation [327], at the reader's end of the
 * top bar: a speech bubble with the unread figure on it.
 *
 * It is here and not a bubble floating over the page, because the bar is
 * where every other thing that is **about the reader rather than the records**
 * already is — the meters, the theme, the language — and because a floating
 * bubble would have to be got out of the way of whatever is under it on every
 * page of the app.
 *
 * Drawn only where the server says there is a room (`Chat.exists`, which is
 * `/nav-counts` answering with a figure rather than `null`): a practice of one
 * person has nobody to talk to, and a door to an empty room is the furniture
 * this app keeps taking out.
 *
 * **It stays at every width**, unlike the two meters beside it, which go on a
 * phone. A message is the one thing somebody wants from VetPal while standing
 * in a corridor with a phone in their hand.
 */
@Component({
  selector: 'app-chat-button',
  imports: [Icon],
  host: { class: 'topbar-chat-host' },
  template: `
    @if (chat.exists()) {
      <button type="button" class="topbar-chat" [class.open]="chat.open()" [attr.aria-expanded]="chat.open()"
              aria-controls="chat-dock" [title]="says()" [attr.aria-label]="says()" (click)="press()">
        <app-icon name="chat" [size]="18" />
        <!-- The figure is capped as the rail's badges are: «9+» is the width
             this button is drawn to, and a clinic that has let a hundred pile
             up has stopped reading the exact number. -->
        @if (figure(); as n) { <span class="chat-count">{{ n }}</span> }
      </button>
    }
  `,
})
export class ChatButton {
  protected i18n = inject(I18n);
  protected chat = inject(Chat);
  private activity = inject(Activity);

  /** The two panels share one corner [342]: opening the chat shuts the activity log. */
  protected press(): void {
    this.activity.shut();
    this.chat.toggle();
  }

  /** The figure, or '' for none: the badge is drawn only while something is waiting. */
  protected figure = computed(() => {
    const unread = this.chat.unread() ?? 0;

    return unread === 0 ? '' : unread > 9 ? '9+' : String(unread);
  });

  /** What the button says in words — to a screen reader, and in the tooltip. */
  protected says = computed(() => {
    const unread = this.chat.unread() ?? 0;

    // «Νέα μηνύματα: 3» rather than «3 νέα μηνύματα»: the app has no plurals
    // (i18n.t is a format and nothing more), and a figure after a colon reads
    // right at one as well as at nine in all four languages.
    return unread === 0
      ? this.i18n.t('Chat')
      : this.i18n.t('Chat') + ' — ' + this.i18n.t('New messages: %d', unread);
  });
}
