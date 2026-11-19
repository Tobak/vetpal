import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { apiErrors } from '../../core/api';
import { FORUM_BODY_LENGTH, FORUM_TITLE_LENGTH, Forum, ForumBoardPage as BoardPage, ForumPost, forumWhen } from '../../core/forum';
import { I18n } from '../../core/i18n';
import { askOnReturn } from '../../core/poll';
import { Icon, Spinner } from '../../shared/icons';

/**
 * /forum/:board — the posts of one board [334], and the form that writes one.
 *
 * A board is a list of **titles**: who wrote each, in which practice, when,
 * and how many answers it has. The words themselves are a click away, on the
 * post's own page — a list that drew every post whole would be one long page
 * of other people's paragraphs with no way to find anything in it.
 *
 * **The board of ideas is the same list read differently**: in the order of
 * the votes, with the vote itself on every row, because voting is something
 * done to a list — a reader goes down it pressing what they want — and a vote
 * that needed each idea opened first would be pressed a tenth as often.
 * The press is drawn at once and put back if it does not go (the chat's like
 * does the same [332]); the row is **not** moved up the list as it is voted,
 * a row sliding out from under the pointer being worse than an order one
 * press out of date. The order is the server's the next time the board is
 * read.
 *
 * **Plain text.** A title and a `<textarea>`: no toolbar, no markup, and
 * what is typed is drawn back by interpolation as the characters it is.
 *
 * **The board is one language's** [335]: the posts written with the page in
 * that language. Moving the language selector is moving to another forum, so
 * the list is dropped and read again — from its first page, the page number
 * of one forum meaning nothing in another — and a half-written post is put
 * away, being in the language it was begun in.
 *
 * Which page of the board is in the address (`?page=`), as a list's paging
 * is, so «back» from a post lands on the page it was opened from.
 */
@Component({
  selector: 'app-forum-board-page',
  imports: [RouterLink, Icon, Spinner],
  template: `
    @if (data(); as d) {
      <p class="eyebrow"><a routerLink="/forum">{{ i18n.t('Forum') }}</a></p>
      <div class="toolbar">
        <h1 class="h3">{{ i18n.t(d.board.name) }}</h1>
        @if (!writing()) {
          <button type="button" class="btn btn-primary" (click)="writing.set(true)">
            <app-icon name="plus" [size]="15" /> {{ d.board.ideas ? i18n.t('New idea') : i18n.t('New post') }}
          </button>
        }
      </div>
      <p class="muted forum-lead">{{ i18n.t(d.board.about) }}</p>

      @if (writing()) {
        <form class="card card-body forum-form" (submit)="write($event, title.value, body.value)">
          @for (e of errors(); track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
          <div class="mb-3">
            <label class="form-label" for="forum-title">{{ i18n.t('Title') }}</label>
            <input #title class="form-control" id="forum-title" [attr.maxlength]="titleLength" autocomplete="off" required>
          </div>
          <div class="mb-3">
            <label class="form-label" for="forum-body">{{ d.board.ideas ? i18n.t('What it should do, and why you want it') : i18n.t('Message') }}</label>
            <textarea #body class="form-control" id="forum-body" rows="7" [attr.maxlength]="bodyLength" required></textarea>
            <p class="muted small forum-hint">{{ i18n.t('Plain text. Every practice on VetPal reads it, under your name and your practice’s — write nothing about an owner or an animal that could say whose it is.') }}</p>
          </div>
          <div class="card-actions">
            <button class="btn btn-primary" type="submit" [disabled]="busy()">{{ busy() ? i18n.t('Sending…') : i18n.t('Post it') }}</button>
            <button class="btn btn-outline-secondary" type="button" (click)="cancel()">{{ i18n.t('Cancel') }}</button>
          </div>
        </form>
      }

      <ul class="forum-posts" [class.forum-ideas]="d.board.ideas">
        @for (p of d.posts; track p.id) {
          <li class="forum-row">
            @if (d.board.ideas) {
              <button type="button" class="forum-vote" [class.voted]="p.voted" (click)="vote(p)"
                      [attr.aria-pressed]="p.voted"
                      [attr.aria-label]="p.voted ? i18n.t('Take your vote back') : i18n.t('Vote for this')"
                      [title]="p.voted ? i18n.t('Take your vote back') : i18n.t('Vote for this')">
                <app-icon name="arrow-up" [size]="15" />
                <span>{{ p.votes_count }}</span>
              </button>
            }
            <div class="forum-row-what">
              <a class="forum-row-title" [routerLink]="['/forum/post', p.id]">{{ p.title }}</a>
              <p class="muted">
                <span class="forum-who" [class.forum-staff]="p.staff">{{ who(p) }}</span>
                @if (p.clinic_name !== p.author_name) { · {{ p.clinic_name }} }
                · {{ when(p.created_at) }}
              </p>
            </div>
            <div class="forum-row-replies muted">
              {{ p.replies_count === 1 ? i18n.t('1 reply') : i18n.t('%d replies', p.replies_count) }}
            </div>
          </li>
        } @empty {
          <li class="forum-empty muted">
            {{ d.board.ideas ? i18n.t('No ideas yet. Write the first one.') : i18n.t('Nothing here yet. Write the first post.') }}
          </li>
        }
      </ul>

      @if (pages() > 1) {
        <nav class="forum-paging" [attr.aria-label]="i18n.t('Pages')">
          <a class="btn btn-outline-secondary btn-sm" [class.disabled]="d.page <= 1"
             [routerLink]="[]" [queryParams]="{ page: d.page - 1 > 1 ? d.page - 1 : null }">{{ i18n.t('Previous') }}</a>
          <span class="muted">{{ i18n.t('Page %d of %d', d.page, pages()) }}</span>
          <a class="btn btn-outline-secondary btn-sm" [class.disabled]="d.page >= pages()"
             [routerLink]="[]" [queryParams]="{ page: d.page + 1 }">{{ i18n.t('Next') }}</a>
        </nav>
      }
    } @else {
      <div class="forum-waiting"><app-spinner /></div>
    }
  `,
})
export class ForumBoardPage {
  protected i18n = inject(I18n);
  private forum = inject(Forum);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private params = toSignal(this.route.paramMap, { requireSync: true });
  private query = toSignal(this.route.queryParamMap, { requireSync: true });

  protected readonly titleLength = FORUM_TITLE_LENGTH;
  protected readonly bodyLength = FORUM_BODY_LENGTH;

  private slug = computed(() => this.params().get('board') ?? '');
  private page = computed(() => Math.max(1, Number(this.query().get('page')) || 1));

  /** Null until the first answer for this board: only the spinner is drawn before it. */
  protected data = signal<BoardPage | null>(null);
  protected pages = computed(() => {
    const d = this.data();

    return d ? Math.max(1, Math.ceil(d.total / d.per_page)) : 1;
  });
  protected writing = signal(false);
  protected busy = signal(false);
  protected errors = signal<string[]>([]);

  /** The language the list on screen was read in. */
  private readIn = '';

  constructor() {
    effect(() => {
      const [slug, page, lang] = [this.slug(), this.page(), this.i18n.lang()];
      untracked(() => {
        const otherForum = this.readIn !== '' && this.readIn !== lang;
        this.readIn = lang;
        if (otherForum && page > 1) {
          // Its first page: the effect comes back here once the address has moved.
          void this.router.navigate([], { relativeTo: this.route, queryParams: { page: null }, replaceUrl: true });
          return;
        }
        // Another board, or another language, is another page: nothing of the
        // last one stays drawn.
        if (otherForum || this.data()?.board.slug !== slug) {
          this.data.set(null);
          this.writing.set(false);
          this.errors.set([]);
        }
        void this.load(slug, page, false);
      });
    });
    askOnReturn(() => this.load(this.slug(), this.page(), true));
  }

  private async load(slug: string, page: number, quiet: boolean): Promise<void> {
    try {
      const read = await this.forum.board(slug, page);
      // The address may have moved on while the answer was coming.
      if (slug === this.slug() && page === this.page()) {
        this.data.set(read);
      }
    } catch {
      // A board that is not one of ours is the forum's first page, not an
      // empty screen; a quiet read that fails leaves the page as it was.
      if (!quiet && !this.data()) {
        void this.router.navigate(['/forum'], { replaceUrl: true });
      }
    }
  }

  /** Write the post, and go to it: what was just written is the page to be on. */
  protected async write(event: Event, title: string, body: string): Promise<void> {
    event.preventDefault();
    this.busy.set(true);
    this.errors.set([]);
    try {
      const post = await this.forum.write(this.slug(), title, body);
      void this.router.navigate(['/forum/post', post.id]);
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.busy.set(false);
    }
  }

  protected cancel(): void {
    this.writing.set(false);
    this.errors.set([]);
  }

  /**
   * Vote, or take the vote back — drawn before the request and put back if
   * it does not go. The answer is the post as the server now has it, so the
   * figure is the stored one and not the hoped one.
   */
  protected async vote(post: ForumPost): Promise<void> {
    const on = !post.voted;
    this.put({ ...post, voted: on, votes_count: Math.max(0, post.votes_count + (on ? 1 : -1)) });
    try {
      this.put(await this.forum.vote(post.id, on));
    } catch {
      this.put(post);
    }
  }

  /** One row replaced where it stands: the list keeps the order it was read in. */
  private put(post: ForumPost): void {
    this.data.update(d => (d ? { ...d, posts: d.posts.map(p => (p.id === post.id ? post : p)) } : d));
  }

  /** Who wrote it: an administrator is signed by the role, in the reader's language [339]. */
  protected who(p: ForumPost): string {
    return p.staff ? this.i18n.t('Administrator') : p.author_name;
  }

  protected when(at: string): string {
    return forumWhen(at, this.i18n.lang());
  }
}
