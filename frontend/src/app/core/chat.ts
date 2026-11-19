import { DestroyRef, Injectable, inject, signal } from '@angular/core';
import { Api, apiErrors } from './api';
import { Auth } from './auth';
import { NavCounts } from './nav-counts';

/** One thing said in the clinic's room, as the server hands it over. */
export interface ChatMessage {
  id: number;
  /** Who wrote it; null once they have left the clinic — the name below stays. */
  author_id: number | null;
  author_name: string;
  body: string;
  /**
   * The message this one answers [331], and the copy of it the reply is drawn
   * with: all three null in a message that answers nothing in particular.
   *
   * The quote is **kept on the reply** by the server rather than joined to,
   * so a reply reads the same whether what it answers is on screen or a
   * hundred messages above it; `reply_to_id` is only a bookmark, for scrolling
   * to that message where it happens to be drawn.
   */
  reply_to_id: number | null;
  reply_to_author: string | null;
  reply_to_excerpt: string | null;
  created_at: string;
}

/**
 * One like on one message [332]: which message, and who gave it.
 *
 * The name is kept on the row as a message's author is, so a colleague who
 * has left the clinic goes on being one of the people who liked something;
 * `person_id` is read for one thing only — whether a like is the reader's own,
 * which is what the press toggles.
 */
export interface ChatLike {
  message_id: number;
  person_id: number | null;
  person_name: string;
}

/**
 * How often the room is asked about while the dock is open, and the two
 * speeds it is asked at [327].
 *
 * **Lively**: something was said in the last `LIVELY_MS`, by anybody, so the
 * reader is in the middle of a conversation and three seconds is what makes
 * it feel like one. It is below `core/poll.ts`'s own floor on purpose, and
 * the floor is lowered for this caller alone — the question is one indexed
 * read of what is newer than an id, which is almost always nothing at all.
 *
 * **Quiet**: nothing has been said for two minutes. A dock left open on a
 * screen all afternoon would otherwise cost 1 200 requests an hour for
 * nothing; at fifteen seconds it costs 240, and the first message to arrive
 * puts it back to three.
 */
const LIVELY_MS = 3_000;
const QUIET_MS = 15_000;
const LIVELY_FOR_MS = 120_000;

/** How long a message the server will take (App\Services\ChatService::MAX_LENGTH). */
export const MAX_LENGTH = 2000;

/**
 * And how many it hands over at a time (`ChatService::PAGE`). It is here so
 * the dock can tell «that is the whole room» from «there is more above»: a
 * read that comes back **full** is the only sign there may be another page,
 * and a half-full one is the beginning of the conversation.
 *
 * Ten, because the dock **opens on one page** and fetches the next as the
 * reader scrolls up to it [329]: what is wanted on opening is the end of the
 * conversation, and what is wanted above that is asked for by reading
 * towards it rather than all at once.
 */
const PAGE = 10;

/**
 * The clinic's own conversation [327]: what its people have said to each
 * other, and the asking that keeps it current.
 *
 * **A root service and not the dock's own state**, for the reason `NavCounts`
 * is one: the dock is drawn in the app's frame, over whatever page is open,
 * and a reader who walks from a patient's card to the calendar in the middle
 * of typing must find their half-written message still there. The draft, the
 * messages and whether the dock is open all outlive every navigation here;
 * nothing of it is in a route's component.
 *
 * **It asks only while the dock is open.** Shut, there is nothing to draw and
 * the unread figure on the bar rides the `/nav-counts` answer every page
 * already polls — so a clinic working with the dock closed pays for this
 * feature exactly nothing beyond one COUNT a minute it was already paying
 * for.
 *
 * **And it hands its figure back** (`NavCounts.setChat`): the dock reads the
 * room far oftener than that poll does, so without it the bar would go on
 * saying «3» for up to a minute after the reader had read all three.
 *
 * **The likes ride the same reads** [332]: every one of them asks for the
 * likes of the window the dock is drawing and sets them whole, so a like or an
 * unlike given anywhere on screen reaches the other browsers on the next tick
 * without a poll of its own.
 *
 * A failed ask says nothing and leaves what is on screen standing, as the
 * badges do: a conversation that blanks itself because one request fell over
 * is worse than one a few seconds out of date. The **send** is the exception
 * — somebody is waiting on that one and is told when it does not go.
 */
@Injectable({ providedIn: 'root' })
export class Chat {
  private api = inject(Api);
  private counts = inject(NavCounts);
  /** Who is reading: whose like a press gives, and whose it takes back [332]. */
  private auth = inject(Auth);

  constructor() {
    // A root service outlives every page, so this is only ever the app itself
    // going; the listeners are still given back rather than left behind.
    inject(DestroyRef).onDestroy(() => {
      this.stopAsking();
      this.stopWatching();
    });
    document.addEventListener('visibilitychange', this.woken);
    window.addEventListener('focus', this.woken);
  }

  /** Whether the dock is drawn. */
  readonly open = signal(false);
  /** The room as it is on screen, oldest first. */
  readonly messages = signal<ChatMessage[]>([]);
  /** What is half-written, kept across every navigation (see the class note). */
  readonly draft = signal('');
  /**
   * The message the half-written one answers [331], or null. Here beside the
   * draft and for the same reason: it is half of what is being written, and a
   * walk from a patient's card to the calendar must not lose either half.
   */
  readonly replyTo = signal<ChatMessage | null>(null);
  /**
   * Who has liked what, by message id [332] — the likes of everything drawn,
   * and **replaced whole by every read** rather than merged into.
   *
   * That is the one rule the feature needs: a like is the only thing in this
   * room that is taken **back** again, and a merge could only ever add. Every
   * read therefore asks for the likes of the window the dock holds
   * (`likes_from`) and the answer is the whole truth about it, so an unlike
   * reaches the other browsers exactly as a like does.
   */
  readonly likes = signal<Map<number, ChatLike[]>>(new Map());
  /** Whether the first read is still on its way, and whether «older» is fetching. */
  readonly loading = signal(false);
  readonly fetchingOlder = signal(false);
  /** Whether there may be more above what is drawn: the last read came back **full**. */
  readonly hasOlder = signal(false);
  /**
   * The **newest message of the page just fetched from above** — the one
   * directly above what was oldest on screen, and so the next to read going
   * up. The dock scrolls to it [329], and that scroll is the whole of what a
   * lazy load says: there was never anything to press and nobody was kept
   * waiting, so what the fetch has done is said by the room carrying on from
   * where the reading had got to.
   *
   * One id and not the page's, because what the dock wants is somewhere to
   * go, not a list of rows to mark. Replaced by the next page and dropped
   * when the dock shuts, the list being drawn again from the top on the way
   * back in — a scroll for a fetch nobody asked for would be the only thing
   * in the room that moved by itself.
   */
  readonly arrivedAt = signal<number | null>(null);
  /** What the dock says went wrong — a refused message, and nothing else. */
  readonly failed = signal<string | null>(null);
  /** Whether a message is on its way, so the button cannot be pressed twice. */
  readonly sending = signal(false);

  /** The newest message on screen: what the poll asks for what is newer than. */
  private newest = 0;
  /** When something was last said, by anybody: what decides the two speeds. */
  private lastSaid = 0;
  /** The newest message the server has been told this reader has read. */
  private told = 0;
  private timer?: ReturnType<typeof setTimeout>;

  /** How many are unread, for the button on the bar (`core/nav-counts.ts` holds it). */
  readonly unread = this.counts.chat;

  /** Whether there is a room at all: the server's answer, and the one test. */
  readonly exists = (): boolean => this.counts.chat() !== null;

  /**
   * Open or shut the dock. Opening reads the room and starts the asking;
   * shutting stops it, and the messages are kept so that opening again is
   * instant and shows what was already there.
   */
  toggle(): void {
    if (this.open()) {
      this.shut();
    } else {
      this.show();
    }
  }

  show(): void {
    if (this.open()) {
      return;
    }
    this.open.set(true);
    this.failed.set(null);
    void this.read();
    this.keepAsking();
  }

  shut(): void {
    this.open.set(false);
    this.stopAsking();
    // Nothing has just arrived any more: the list is drawn from the top again
    // on the way back in, and the last page fetched would be scrolled to a
    // second time for a fetch nobody has asked for.
    this.arrivedAt.set(null);
  }

  /**
   * Read the room: the newest page the first time, and only what is newer
   * than the newest on screen every time after. In the background, so the
   * loading screen never moves for a poll nobody asked for.
   */
  private async read(): Promise<void> {
    const first = this.newest === 0;
    if (first) {
      this.loading.set(true);
    }
    try {
      const answer = await this.api.get<{ messages: ChatMessage[]; likes: ChatLike[]; unread: number }>(
        'chat', this.asking(this.newest === 0 ? {} : { after: this.newest }), true);
      this.take(answer.messages, first);
      this.takeLikes(answer.likes);
      // Whatever the server last thought was unread is out of date the moment
      // the dock has these in front of the reader: what it is now is nothing.
      //
      // **Not awaited**, and that is not tidiness: awaiting it left `loading`
      // true for the length of a second request, so the list was still the
      // spinner while the messages were already in hand — and the dock, which
      // goes to the newest message once per message, went to the bottom of a
      // box one line tall and counted that as done. Nobody waits to be marked
      // as having read something.
      void this.markRead();
    } catch {
      // The room keeps what it had; see the class note.
    } finally {
      this.loading.set(false);
    }
  }

  /**
   * The page before the oldest on screen — asked for by the dock as the
   * reader scrolls to the top of what is drawn [329], and never twice at
   * once: `fetchingOlder` is the one guard against the handful of scroll
   * events one wheel turn makes.
   */
  async older(): Promise<void> {
    const oldest = this.messages()[0];
    if (!oldest || this.fetchingOlder()) {
      return;
    }
    this.fetchingOlder.set(true);
    try {
      const answer = await this.api.get<{ messages: ChatMessage[]; likes: ChatLike[] }>(
        'chat', this.asking({ before: oldest.id }), true);
      this.messages.update(now => [...answer.messages, ...now]);
      // The last of the page is the newest of it, the page being sent oldest
      // first: the message the reader's eye is about to want.
      this.arrivedAt.set(answer.messages.at(-1)?.id ?? null);
      this.hasOlder.set(answer.messages.length >= PAGE);
      // The server windows the likes at the **lower** of what we hold and what
      // it is sending, so this answer covers the page arriving as well as
      // everything already drawn — which is why it can replace rather than add.
      this.takeLikes(answer.likes);
    } catch {
      // Nothing is said: the button can simply be pressed again.
    } finally {
      this.fetchingOlder.set(false);
    }
  }

  /**
   * Answer one message in particular [331]: the next thing sent quotes it.
   *
   * Said in the service and not in the dock, because what is being written
   * lives here — and because pressing «Απάντηση» on a second message while
   * the first is still quoted simply means the second, which is what one
   * signal gives for nothing.
   */
  reply(to: ChatMessage): void {
    this.replyTo.set(to);
  }

  dropReply(): void {
    this.replyTo.set(null);
  }

  /**
   * Say something. The draft is cleared **before** the request so the box is
   * ready for the next line at once, and put back if it does not go — which
   * is the one failure in here somebody is standing and waiting on. What it
   * was answering goes and comes back with it: the two are one message.
   */
  async send(): Promise<void> {
    const body = this.draft().trim();
    if (body === '' || this.sending()) {
      return;
    }
    const quoted = this.replyTo();
    this.sending.set(true);
    this.failed.set(null);
    this.draft.set('');
    this.replyTo.set(null);
    try {
      const answer = await this.api.post<{ message: ChatMessage }>(
        'chat', quoted ? { body, reply_to: quoted.id } : { body });
      // The server marks the sender as having read their own message, so the
      // browser says the same rather than asking again.
      this.take([answer.message], false);
      this.told = this.newest;
      this.counts.setChat(0);
    } catch (e) {
      this.draft.set(body);
      this.replyTo.set(quoted);
      this.failed.set(apiErrors(e)[0]);
    } finally {
      this.sending.set(false);
    }
  }

  /**
   * What every read asks, with the likes' own window on it [332]: the oldest
   * message the dock is **drawing**, so an answer comes back knowing what the
   * browser holds and can speak for the whole of it.
   */
  private asking(params: Record<string, number>): Record<string, number> {
    const oldest = this.messages()[0]?.id;

    return oldest ? { ...params, likes_from: oldest } : params;
  }

  /**
   * The likes as they now are, by message. Built fresh and set whole: see the
   * note on `likes` — a like can be taken back, so only a replacement can say
   * so.
   */
  private takeLikes(likes: ChatLike[]): void {
    const map = new Map<number, ChatLike[]>();
    for (const like of likes) {
      const had = map.get(like.message_id);
      if (had) {
        had.push(like);
      } else {
        map.set(like.message_id, [like]);
      }
    }
    this.likes.set(map);
  }

  /**
   * Like a message, or take the like back [332].
   *
   * Drawn **before** the request and put back if it does not go, as the draft
   * is: a heart that waits for a round trip to fill reads as a button that did
   * not work. Which way it goes is said in the address and never worked out
   * from what is stored, so two presses of a slow button are two presses and
   * not a like undone by its own answer; the answer carries the message's
   * likes as they really are, and the poll is the last word either way.
   */
  async setLike(message: ChatMessage, on: boolean): Promise<void> {
    const me = this.auth.user();
    if (!me) {
      return;
    }
    const had = this.likes().get(message.id) ?? [];
    const others = had.filter(like => like.person_id !== me.id);
    this.putLikes(message.id, on
      ? [...others, { message_id: message.id, person_id: me.id, person_name: me.name }]
      : others);
    try {
      const answer = await this.api.post<{ likes: ChatLike[] }>(
        `chat/${message.id}/like${on ? '' : '/off'}`, {}, undefined, true);
      this.putLikes(message.id, answer.likes);
    } catch {
      this.putLikes(message.id, had);
    }
  }

  /** The likes of one message, replaced — and the entry dropped where there are none. */
  private putLikes(id: number, likes: ChatLike[]): void {
    this.likes.update(now => {
      const next = new Map(now);
      if (likes.length) {
        next.set(id, likes);
      } else {
        next.delete(id);
      }

      return next;
    });
  }

  /** Messages that have arrived, added once each and in order. */
  private take(arrived: ChatMessage[], first: boolean): void {
    if (first) {
      this.messages.set(arrived);
      this.hasOlder.set(arrived.length >= PAGE);
    } else if (arrived.length) {
      // By id, because the sender has already put their own message in: the
      // poll that follows would otherwise show it twice.
      const have = new Set(this.messages().map(m => m.id));
      this.messages.update(now => [...now, ...arrived.filter(m => !have.has(m.id))]);
    }
    const last = arrived[arrived.length - 1];
    if (last && last.id > this.newest) {
      this.newest = last.id;
      this.lastSaid = Date.now();
    }
  }

  /**
   * Tell the server how far this reader has got, and the bar with it.
   *
   * Only where there is something new to say — the poll runs every few
   * seconds and a write per tick for a figure that has not moved is the thing
   * this whole design is trying not to do — and «new» is measured against
   * **what we have told it** and not against the bar's own figure. The bar is
   * up to a minute behind (it rides the `/nav-counts` poll), so a message the
   * dock has already put in front of the reader is one the bar still thinks
   * has not arrived: comparing with that left the stamp where it was and the
   * badge came back on the next page load, for a message that had been read.
   *
   * A failed write is forgotten rather than assumed, so the next read says it
   * again.
   */
  private async markRead(): Promise<void> {
    if (this.newest === 0 || this.newest === this.told) {
      return;
    }
    this.told = this.newest;
    this.counts.setChat(0);
    try {
      await this.api.post('chat/seen', { id: this.newest }, undefined, true);
    } catch {
      this.told = 0;
    }
  }

  /**
   * The asking, at whichever of the two speeds the room is at. A timer of its
   * own rather than `core/poll.ts`'s `pollWhileVisible`, because the interval
   * here **changes**: the room goes quiet and the asking slows with it, and
   * the first message to arrive puts it back. What that module does for every
   * other poll — ask nothing at all while the tab is not being looked at, and
   * ask again the moment it is come back to — is kept by hand (`woken`, and
   * the test inside the tick), which is the whole of what it does besides the
   * interval.
   */
  private keepAsking(): void {
    this.stopAsking();
    const tick = (): void => {
      if (!this.open()) {
        return;
      }
      if (document.visibilityState === 'visible') {
        void this.read();
      }
      this.timer = setTimeout(tick, this.every());
    };
    this.timer = setTimeout(tick, this.every());
  }

  /** Three seconds while the room is lively, fifteen once it has gone quiet. */
  private every(): number {
    return Date.now() - this.lastSaid < LIVELY_FOR_MS ? LIVELY_MS : QUIET_MS;
  }

  /** Come back to the tab and the room is read at once, whatever the timer was about to do. */
  private woken = (): void => {
    if (this.open() && document.visibilityState === 'visible') {
      void this.read();
      this.keepAsking();
    }
  };

  private stopAsking(): void {
    clearTimeout(this.timer);
    this.timer = undefined;
  }

  private stopWatching(): void {
    document.removeEventListener('visibilitychange', this.woken);
    window.removeEventListener('focus', this.woken);
  }
}
