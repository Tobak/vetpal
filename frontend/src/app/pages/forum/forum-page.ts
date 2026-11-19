import { Component, effect, inject, signal, untracked } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Forum, ForumBoard, forumWhen } from '../../core/forum';
import { I18n } from '../../core/i18n';
import { askOnReturn } from '../../core/poll';
import { Icon, Spinner } from '../../shared/icons';

/**
 * /forum — the boards [334].
 *
 * The first page of the forum every account of VetPal shares: five boards in
 * a fixed order, each with what it is for, how many posts it holds and when
 * it was last written in. The last is the list of ideas, and it is marked as
 * the one that is voted in.
 *
 * A board's name and the line under it come from the server in English and
 * are drawn through the dictionaries, as a table's label is — the boards are
 * the server's list (`ForumService::BOARDS`), so there is one of it.
 *
 * **The counts are one language's** [335]: each language is a forum of its
 * own, so the page reads itself again when the language selector moves.
 *
 * Read on arrival and again on coming back to the tab; nothing is polled.
 */
@Component({
  selector: 'app-forum-page',
  imports: [RouterLink, Icon, Spinner],
  template: `
    <div class="toolbar">
      <h1 class="h3">{{ i18n.t('Forum') }}</h1>
    </div>
    <p class="muted forum-lead">{{ i18n.t('Where the practices that use VetPal talk to each other. What you write here is read by every practice, under your name and your practice’s.') }}</p>

    @if (boards(); as list) {
      <ul class="forum-boards">
        @for (b of list; track b.slug) {
          <li class="forum-board" [class.forum-board-ideas]="b.ideas">
            <span class="forum-board-mark" aria-hidden="true"><app-icon [name]="b.ideas ? 'spark' : 'chat'" [size]="18" /></span>
            <div class="forum-board-what">
              <a class="forum-board-name" [routerLink]="['/forum', b.slug]">{{ i18n.t(b.name) }}</a>
              <p class="muted">{{ i18n.t(b.about) }}</p>
            </div>
            <div class="forum-board-count">
              <strong>{{ b.posts ?? 0 }}</strong>
              <span class="muted">{{ b.ideas ? i18n.t('ideas') : i18n.t('posts') }}</span>
            </div>
            <div class="forum-board-last muted">
              @if (b.last_activity_at) { {{ i18n.t('Last written in %s', when(b.last_activity_at)) }} }
              @else { {{ i18n.t('Nothing written yet') }} }
            </div>
          </li>
        }
      </ul>
    } @else {
      <div class="forum-waiting"><app-spinner /></div>
    }
  `,
})
export class ForumPage {
  protected i18n = inject(I18n);
  private forum = inject(Forum);

  /** Null until the first answer: nothing is drawn but the spinner before it. */
  protected boards = signal<ForumBoard[] | null>(null);

  constructor() {
    // On arrival, and again whenever the language moves: another language is
    // another forum, with counts of its own.
    effect(() => {
      this.i18n.lang();
      untracked(() => void this.load());
    });
    askOnReturn(() => this.load());
  }

  private async load(): Promise<void> {
    try {
      this.boards.set(await this.forum.boards());
    } catch {
      // The page stays as it was: the app's own error handling (core/http.ts)
      // says what needs saying about a failed request.
    }
  }

  protected when(at: string): string {
    return forumWhen(at, this.i18n.lang());
  }
}
