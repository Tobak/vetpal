import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { apiErrors } from '../../core/api';
import { Dialog } from '../../core/dialog';
import { Flash } from '../../core/flash';
import { FORUM_REPLY_LENGTH, Forum, ForumPost, ForumReply, ForumThread, forumWhen } from '../../core/forum';
import { I18n } from '../../core/i18n';
import { askOnReturn } from '../../core/poll';
import { Icon, Spinner } from '../../shared/icons';
import { initialsOf } from '../../shared/initials';

/**
 * /forum/post/:id — a post, what was answered under it, and the box that
 * answers [334].
 *
 * **One level and no deeper**: the post, then its replies in the order they
 * were said. There is no reply to a reply, which is why there is no «reply»
 * on a reply — an answer to the third one down is written in the box at the
 * foot like any other, and reads in turn.
 *
 * Every piece is signed the same way — the person, then their practice,
 * then when — because the reader is in **another practice** and has never
 * heard of either: «Μαρία» alone is nobody, «Μαρία · Κτηνιατρείο Άλφα» is a
 * colleague. Where the two are the same words (an account still named after
 * its practice) they are written once. What one of VetPal's own people wrote
 * is marked as ours.
 *
 * **What was typed is drawn as the characters it is** — interpolation under
 * `white-space: pre-wrap`, so a line break is a line break and a tag is the
 * five characters of a tag. Nothing is parsed, linked or turned into markup.
 *
 * An idea carries its vote here as well, beside its heading: somebody who
 * came for the discussion can still say «yes, this».
 *
 * **A post is in the language it was written in** [335], and its address
 * opens it whatever language the page is in. Moving the language selector
 * while reading one is moving to another forum, so the page goes to the same
 * board **in the new language** rather than leaving a Greek thread under an
 * Italian page.
 *
 * Deleting asks first (the app's own dialog, never the browser's) and is
 * offered only where the server says it may be done — one's own, or anything
 * for an administrator.
 */
@Component({
  selector: 'app-forum-post-page',
  imports: [RouterLink, Icon, Spinner],
  template: `
    @if (thread(); as t) {
      <p class="eyebrow">
        <a routerLink="/forum">{{ i18n.t('Forum') }}</a> · <a [routerLink]="['/forum', t.post.board]">{{ i18n.t(boardName()) }}</a>
      </p>
      <div class="toolbar">
        <h1 class="h3 forum-title">{{ t.post.title }}</h1>
        @if (ideas()) {
          <button type="button" class="forum-vote" [class.voted]="t.post.voted" (click)="vote(t.post)"
                  [attr.aria-pressed]="t.post.voted"
                  [attr.aria-label]="t.post.voted ? i18n.t('Take your vote back') : i18n.t('Vote for this')"
                  [title]="t.post.voted ? i18n.t('Take your vote back') : i18n.t('Vote for this')">
            <app-icon name="arrow-up" [size]="15" />
            <span>{{ t.post.votes_count }}</span>
          </button>
        }
      </div>

      <article class="forum-said forum-said-first">
        <span class="avatar" aria-hidden="true">{{ letters(who(t.post)) }}</span>
        <div class="forum-said-what">
          <p class="forum-said-by">
            <strong class="forum-who" [class.forum-staff]="t.post.staff">{{ who(t.post) }}</strong>
            @if (t.post.clinic_name !== t.post.author_name) { <span class="muted">· {{ t.post.clinic_name }}</span> }
            <span class="muted">· {{ when(t.post.created_at) }}</span>
            @if (t.post.can_delete) {
              <button type="button" class="icon-btn danger forum-delete" (click)="deletePost(t.post)"
                      [attr.aria-label]="i18n.t('Delete')" [title]="i18n.t('Delete')"><app-icon name="delete" [size]="15" /></button>
            }
          </p>
          <div class="forum-text">{{ t.post.body }}</div>
        </div>
      </article>

      <h2 class="h5 forum-replies-head">
        {{ t.replies.length === 1 ? i18n.t('1 reply') : i18n.t('%d replies', t.replies.length) }}
      </h2>
      @for (r of t.replies; track r.id) {
        <article class="forum-said">
          <span class="avatar" aria-hidden="true">{{ letters(who(r)) }}</span>
          <div class="forum-said-what">
            <p class="forum-said-by">
              <strong class="forum-who" [class.forum-staff]="r.staff">{{ who(r) }}</strong>
              @if (r.clinic_name !== r.author_name) { <span class="muted">· {{ r.clinic_name }}</span> }
              <span class="muted">· {{ when(r.created_at) }}</span>
              @if (r.can_delete) {
                <button type="button" class="icon-btn danger forum-delete" (click)="deleteReply(r)"
                        [attr.aria-label]="i18n.t('Delete')" [title]="i18n.t('Delete')"><app-icon name="delete" [size]="15" /></button>
              }
            </p>
            <div class="forum-text">{{ r.body }}</div>
          </div>
        </article>
      }

      <form #form class="card card-body forum-form" (submit)="reply($event, body.value, form)">
        @for (e of errors(); track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
        <label class="form-label" for="forum-reply">{{ i18n.t('Your reply') }}</label>
        <textarea #body class="form-control" id="forum-reply" rows="4" [attr.maxlength]="replyLength" required></textarea>
        <div class="card-actions">
          <button class="btn btn-primary" type="submit" [disabled]="busy()">{{ busy() ? i18n.t('Sending…') : i18n.t('Reply') }}</button>
        </div>
      </form>
    } @else {
      <div class="forum-waiting"><app-spinner /></div>
    }
  `,
})
export class ForumPostPage {
  protected i18n = inject(I18n);
  private forum = inject(Forum);
  private dialog = inject(Dialog);
  private flash = inject(Flash);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private params = toSignal(this.route.paramMap, { requireSync: true });

  protected readonly replyLength = FORUM_REPLY_LENGTH;
  protected readonly letters = initialsOf;

  private id = computed(() => Number(this.params().get('id')) || 0);

  /** Null until the first answer for this post: only the spinner is drawn before it. */
  protected thread = signal<ForumThread | null>(null);
  /** The boards' names, for the line over the heading; the post only knows its board's slug. */
  private boards = signal<Record<string, { name: string; ideas: boolean }>>({});
  protected boardName = computed(() => this.boards()[this.thread()?.post.board ?? '']?.name ?? '');
  protected ideas = computed(() => this.boards()[this.thread()?.post.board ?? '']?.ideas ?? false);
  protected busy = signal(false);
  protected errors = signal<string[]>([]);

  constructor() {
    effect(() => {
      const id = this.id();
      untracked(() => {
        this.thread.set(null);
        void this.load(id, false);
      });
    });
    void this.forum.boards().then(
      list => this.boards.set(Object.fromEntries(list.map(b => [b.slug, { name: b.name, ideas: b.ideas }]))),
      () => undefined, // the page reads without the line over its heading
    );
    askOnReturn(() => this.load(this.id(), true));
    // The language selector moved: to this board, in the forum of the new
    // language. Not on the first run — that is the language the page opened in.
    let opened = '';
    effect(() => {
      const lang = this.i18n.lang();
      untracked(() => {
        const board = this.thread()?.post.board;
        if (opened !== '' && opened !== lang) {
          void this.router.navigate(board ? ['/forum', board] : ['/forum']);
        }
        opened = lang;
      });
    });
  }

  private async load(id: number, quiet: boolean): Promise<void> {
    try {
      const read = await this.forum.thread(id);
      if (id === this.id()) {
        this.thread.set(read);
      }
    } catch {
      // A post that is gone (deleted since the list was read) is the forum's
      // first page; a quiet read that fails leaves what is drawn.
      if (!quiet && !this.thread()) {
        void this.router.navigate(['/forum'], { replaceUrl: true });
      }
    }
  }

  protected async reply(event: Event, body: string, form: HTMLFormElement): Promise<void> {
    event.preventDefault();
    this.busy.set(true);
    this.errors.set([]);
    try {
      this.thread.set(await this.forum.reply(this.id(), body));
      form.reset();
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.busy.set(false);
    }
  }

  /** Drawn before the request and put back if it does not go, as on the board. */
  protected async vote(post: ForumPost): Promise<void> {
    const on = !post.voted;
    this.put({ ...post, voted: on, votes_count: Math.max(0, post.votes_count + (on ? 1 : -1)) });
    try {
      this.put(await this.forum.vote(post.id, on));
    } catch {
      this.put(post);
    }
  }

  private put(post: ForumPost): void {
    this.thread.update(t => (t ? { ...t, post } : t));
  }

  /** The post and everything under it, after asking: back to its board, where it no longer is. */
  protected async deletePost(post: ForumPost): Promise<void> {
    const ok = await this.dialog.confirm({
      title: this.i18n.t('Delete this post?'),
      message: post.title,
      details: post.replies_count > 0
        ? [post.replies_count === 1 ? this.i18n.t('1 reply') : this.i18n.t('%d replies', post.replies_count)]
        : undefined,
      confirm: this.i18n.t('Delete'),
      danger: true,
    });
    if (!ok) {
      return;
    }
    try {
      await this.forum.deletePost(post.id);
      this.flash.next('Post deleted.');
      void this.router.navigate(['/forum', post.board], { replaceUrl: true });
    } catch (e) {
      this.flash.next(apiErrors(e)[0], 'danger');
    }
  }

  protected async deleteReply(reply: ForumReply): Promise<void> {
    const ok = await this.dialog.confirm({
      title: this.i18n.t('Delete this reply?'),
      message: reply.body.length > 120 ? reply.body.slice(0, 120) + '…' : reply.body,
      confirm: this.i18n.t('Delete'),
      danger: true,
    });
    if (!ok) {
      return;
    }
    try {
      this.thread.set(await this.forum.deleteReply(reply.id));
    } catch (e) {
      this.flash.next(apiErrors(e)[0], 'danger');
    }
  }

  /** Who wrote it: an administrator is signed by the role, in the reader's language [339]. */
  protected who(s: ForumPost | ForumReply): string {
    return s.staff ? this.i18n.t('Administrator') : s.author_name;
  }

  protected when(at: string): string {
    return forumWhen(at, this.i18n.lang());
  }
}
