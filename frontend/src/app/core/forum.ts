import { Injectable, inject } from '@angular/core';
import { Api } from './api';

/**
 * The forum every account of VetPal shares [334]
 * (`App\Services\ForumService`): boards, the posts in a board, one level of
 * replies under a post, and a vote on each idea.
 *
 * The one part of a clinic's app that is **not the clinic's**: what is read
 * here was written by people of other practices, and what is written here is
 * read by them. So a row carries who wrote it as two strings — the person and
 * their practice — and never an id of anybody's: whether a row is the
 * reader's own, and whether they may delete it, the server says outright
 * (`mine`, `can_delete`).
 *
 * **One forum per language** [335]: the server files a post under the
 * language the page is in and lists only that language's posts, both read off
 * the `X-Locale` every request carries (`core/http.ts`). Nothing here names a
 * language — the page's own selector is the switch, and each page reads itself
 * again when it moves.
 *
 * **Every request here is a background one**: the app's own loading screen
 * (the arrows over the whole page, `core/loading.ts`) never covers the forum.
 * Its pages draw their own spinner in the place the list will be
 * (`.forum-waiting`) and their buttons say «Sending…» — one mark for one wait,
 * and the forum's.
 *
 * A service of plain calls and no state. Nothing here is on the frame and
 * nothing is polled: a forum is read when it is opened, and a page reads
 * itself again when it is come back to (`core/poll.ts`'s `askOnReturn`).
 */

/** A board as the first page lists it. The name and the line under it are English, drawn through the dictionaries. */
export interface ForumBoard {
  slug: string;
  name: string;
  about: string;
  /** The board whose posts are voted for and listed by their votes. */
  ideas: boolean;
  posts?: number;
  last_activity_at?: string | null;
}

/** What a post and a reply have in common: who said it, when, and what the reader may do with it. */
export interface ForumSaid {
  id: number;
  author_name: string;
  clinic_name: string;
  /** Written by one of VetPal's own people. */
  staff: boolean;
  body: string;
  created_at: string;
  mine: boolean;
  can_delete: boolean;
}

export interface ForumPost extends ForumSaid {
  board: string;
  /** The language it was written in, which is the forum it is in [335]. */
  lang: string;
  title: string;
  replies_count: number;
  votes_count: number;
  /** Whether **this reader** has voted for it. */
  voted: boolean;
  last_activity_at: string;
}

export type ForumReply = ForumSaid;

export interface ForumBoardPage {
  board: ForumBoard;
  posts: ForumPost[];
  total: number;
  page: number;
  per_page: number;
}

export interface ForumThread {
  post: ForumPost;
  replies: ForumReply[];
}

/** The lengths the server holds to (`ForumService`), so a box stops where a refusal would. */
export const FORUM_TITLE_LENGTH = 150;
export const FORUM_BODY_LENGTH = 5000;
export const FORUM_REPLY_LENGTH = 3000;

@Injectable({ providedIn: 'root' })
export class Forum {
  private api = inject(Api);

  async boards(): Promise<ForumBoard[]> {
    return (await this.api.get<{ boards: ForumBoard[] }>('forum', {}, true)).boards;
  }

  board(slug: string, page: number): Promise<ForumBoardPage> {
    return this.api.get<ForumBoardPage>(`forum/boards/${encodeURIComponent(slug)}`, { page }, true);
  }

  async write(slug: string, title: string, body: string): Promise<ForumPost> {
    return (await this.api.post<{ post: ForumPost }>(`forum/boards/${encodeURIComponent(slug)}`, { title, body }, undefined, true)).post;
  }

  thread(id: number): Promise<ForumThread> {
    return this.api.get<ForumThread>(`forum/posts/${id}`, {}, true);
  }

  reply(id: number, body: string): Promise<ForumThread> {
    return this.api.post<ForumThread>(`forum/posts/${id}/replies`, { body }, undefined, true);
  }

  async deletePost(id: number): Promise<void> {
    await this.api.delete(`forum/posts/${id}`, {}, true);
  }

  deleteReply(id: number): Promise<ForumThread> {
    return this.api.delete<ForumThread>(`forum/replies/${id}`, {}, true);
  }

  /**
   * Vote for an idea, or take the vote back. Which way is said in the
   * address and never left for the server to work out, so two presses of a
   * slow button are the one vote (as the chat's like is [332]). The page has
   * already drawn the press.
   */
  async vote(id: number, on: boolean): Promise<ForumPost> {
    return (await this.api.post<{ post: ForumPost }>(`forum/posts/${id}/vote${on ? '' : '/off'}`, {}, undefined, true)).post;
  }
}

/** A stored moment («2026-11-19 10:02:00») as the reader's language writes a day and an hour. */
export function forumWhen(at: string | null | undefined, locale: string): string {
  if (!at) return '';
  const when = new Date(at.replace(' ', 'T'));

  return Number.isNaN(when.getTime())
    ? at.slice(0, 16)
    : new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(when);
}
