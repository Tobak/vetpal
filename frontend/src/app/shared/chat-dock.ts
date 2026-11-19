import { AfterViewChecked, Component, ElementRef, HostListener, computed, effect, inject, signal, viewChild } from '@angular/core';
import { Auth } from '../core/auth';
import { Chat, ChatLike, ChatMessage, MAX_LENGTH } from '../core/chat';
import { I18n } from '../core/i18n';
import { covered } from '../core/key-nav';
import { Icon, Spinner } from './icons';
import { initialsOf } from './initials';

/**
 * How close together two messages from the same person are still one person
 * speaking: the second is drawn without their name or their circle, which is
 * what makes three lines typed in a row read as three lines and not as three
 * people.
 */
const RUN_ON_MS = 5 * 60_000;

/** How near the foot counts as "at the foot" — a line or two of slack for a mouse wheel. */
const AT_FOOT_PX = 40;

/**
 * And how near the head starts fetching what is above it [329]: a panel's
 * height of slack, so the page before arrives while the reader is still
 * reading towards it and not after they have hit the top and stopped.
 */
const NEAR_HEAD_PX = 300;

/**
 * And how long the message a quote was pressed to reach stays marked [331]:
 * long enough to find in a panel of grey bubbles, short enough that nothing
 * is left looking like a state the conversation is in.
 */
const FLASH_MS = 1_400;

/** One message, with what the list has to know to draw it. */
interface Said extends ChatMessage {
  /** Whether the reader wrote it: it is drawn on their own side. */
  mine: boolean;
  /** The day over it where this is the day's first message; '' under it. */
  day: string;
  /** Whether the one above is the same person's, so the name and circle are left off. */
  runOn: boolean;
  /** The hour it was said, as the reader's language writes one. */
  at: string;
  /** Who has liked it [332], whether the reader is one of them, and their names. */
  likes: ChatLike[];
  liked: boolean;
  /** «Εσείς, Μαρία Παπαδοπούλου» — the tooltip, and what a screen reader is given. */
  likedBy: string;
}

/**
 * The clinic's conversation, in a panel over the page [327].
 *
 * **A dock and not a page**, which is the whole design of it: a message is
 * written in the middle of doing something else — the vet is on a patient's
 * card, reception is on the calendar — and a page would mean leaving that,
 * reading, and finding the way back. It is drawn in the app's frame
 * (`app.html`) beside the ⬆ button, so no page of the app knows it exists and
 * every page of the app has it.
 *
 * The state is `core/chat.ts`'s and not this component's: a half-written line
 * has to outlive every navigation, and a component in the frame is still a
 * component.
 *
 * **It opens on the end of the conversation and is read upwards** [329]: the
 * last ten messages, with the page before them fetched as the reader scrolls
 * near the top of what is drawn — no button, and nothing above the newest
 * message asked for until somebody goes looking for it. The two scroll
 * distances (`AT_FOOT_PX`, `NEAR_HEAD_PX`) and what the list does when a page
 * arrives above it — put back on the same message, then **carried up to the
 * newest of what arrived**, which is the next one to read going up — are this
 * component's work, because they are the only part of it that is about the
 * element's height.
 *
 * **A message may answer one message in particular** [331]: a reply button
 * beside every bubble, what is being answered drawn over the box while it is
 * written, and the quote drawn inside the reply afterwards — pressable, where
 * what it quotes is one of the messages on screen (`drawn()`), so a reader can
 * go back to the whole of it. The quote itself is the server's: it is copied
 * onto the reply when it is sent, so nothing here has to look a message up.
 *
 * **The keys**: Enter sends, Shift+Enter is a new line, Escape calls off a
 * reply and, with none to call off, shuts the panel. A
 * `keydown.escape` of its own is safe beside the ones `app.ts` and the card
 * have — host listeners are keyed by event name **per component** — and it
 * stands aside for anything drawn over the page (`covered()`), so Escape on
 * an open question answers the question and not this. The dock is
 * deliberately **not** one of `core/key-nav.ts`'s `OVER`: it is not modal,
 * the page goes on being walked with the arrows beside it, and `editing()`
 * already keeps every key out of the box being typed into.
 */
@Component({
  selector: 'app-chat-dock',
  imports: [Icon, Spinner],
  template: `
    @if (chat.exists() && chat.open()) {
      <section class="chat-dock" id="chat-dock" [attr.aria-label]="i18n.t('Chat')">
        <header class="chat-head">
          <app-icon name="chat" [size]="17" />
          <!-- **What the panel is, then which room it is** [331]. The word
               says what has just been opened — a panel over the page with no
               heading on it but a practice's name is a panel a reader has to
               work out — and the practice's name [330] stands beside it,
               quieter, because the room **is** the practice: one per clinic,
               and nobody to choose to write to. The name is what gives way at
               a narrow width, the word being the shorter and the one that
               cannot be guessed from the rest of the screen. -->
          <strong class="chat-title">{{ i18n.t('Chat') }}</strong>
          @if (auth.user()?.clinic; as clinic) { <span class="chat-room">{{ clinic }}</span> }
          <button type="button" class="btn-close" [attr.aria-label]="i18n.t('Close')" (click)="chat.shut()"></button>
        </header>

        <div class="chat-list" #list (scroll)="scrolled()">
          @if (chat.loading()) {
            <div class="chat-waiting"><app-spinner /></div>
          } @else {
            <!-- What was said before is fetched as the reader scrolls up to it,
                 and nothing is drawn while it comes: there is nothing to press,
                 nothing is kept waiting, and the reader is reading. The page
                 says itself by the list going to it once it is here
                 (arrivedAt, in ngAfterViewChecked). -->
            @if (!said().length) {
              <p class="chat-empty">{{ i18n.t('Nothing has been said yet. Write the first message.') }}</p>
            }
            @for (m of said(); track m.id) {
              @if (m.day) { <p class="chat-day"><span>{{ m.day }}</span></p> }
              <article class="chat-msg" [id]="'chat-msg-' + m.id" [class.mine]="m.mine" [class.run-on]="m.runOn"
                       [class.flash]="m.id === flashing()">
                <span class="avatar" aria-hidden="true">{{ m.runOn ? '' : letters(m.author_name) }}</span>
                <div class="chat-bubble">
                  @if (!m.runOn) { <p class="chat-who">{{ m.mine ? i18n.t('You') : m.author_name }}</p> }
                  <!-- What this message answers [331], over what it says: the
                       name and a line of it, as they were copied onto the
                       reply. A **button** where that message is on screen, so
                       a reader can go and read the whole of it, and plain text
                       where it is not — the conversation is loaded ten at a
                       time from the end, so what is quoted is often not drawn
                       yet, and a button that goes nowhere is worse than none.
                       The reader's own name is not swapped for «You» here: it
                       is the name the message was signed with, which is what
                       the kept author name is for. -->
                  @if (m.reply_to_author; as who) {
                    @if (m.reply_to_id !== null && drawn().has(m.reply_to_id)) {
                      <button type="button" class="chat-quote" [title]="i18n.t('Go to the message')"
                              (click)="jump(m.reply_to_id)">
                        <span class="chat-quote-who">{{ who }}</span>
                        <span class="chat-quote-body">{{ m.reply_to_excerpt }}</span>
                      </button>
                    } @else {
                      <p class="chat-quote">
                        <span class="chat-quote-who">{{ who }}</span>
                        <span class="chat-quote-body">{{ m.reply_to_excerpt }}</span>
                      </p>
                    }
                  }
                  <p class="chat-body">{{ m.body }}</p>
                  <!-- The foot of the bubble: the like at one end, the hour at
                       the other [332]. The like is **state and action in one
                       mark** — faint until somebody has given it, the reader's
                       own filled in, the figure beside it only once there are
                       two or more (one like is the mark itself, and «1» beside
                       it says nothing the mark has not). Who liked it is the
                       tooltip, and the same names are what a screen reader is
                       given. -->
                  <span class="chat-foot">
                    <button type="button" class="chat-like" [class.liked]="m.liked" [class.quiet]="!m.likes.length"
                            [attr.aria-pressed]="m.liked" [title]="m.likedBy || i18n.t('Like')"
                            [attr.aria-label]="m.likes.length ? i18n.t('Liked by %s', m.likedBy) : i18n.t('Like')"
                            (click)="like(m)">
                      <app-icon name="heart" [size]="13" />
                      @if (m.likes.length > 1) { <span class="chat-likes">{{ m.likes.length }}</span> }
                    </button>
                    <time class="chat-at" [attr.datetime]="m.created_at">{{ m.at }}</time>
                  </span>
                </div>
                <!-- Beside the bubble rather than in it: a message is read,
                     and the one thing to be done to it is kept out of the
                     reading until it is wanted. Shown on hover, on focus and
                     always where there is no pointer to hover with. -->
                <button type="button" class="chat-reply" [title]="i18n.t('Reply')"
                        [attr.aria-label]="i18n.t('Reply')" (click)="answer(m)">
                  <app-icon name="reply" [size]="14" />
                </button>
              </article>
            }
          }
        </div>

        @if (chat.failed(); as e) { <p class="chat-failed">{{ i18n.t(e) }}</p> }

        <!-- What is being answered, over the box it is being answered in
             [331]: the one place a reply can be seen before it is sent, and
             the one place it can be called off (the ✕, or Escape). -->
        @if (chat.replyTo(); as to) {
          <div class="chat-answering">
            <app-icon name="reply" [size]="14" />
            <span class="chat-quote-who">{{ whoSaid(to) }}</span>
            <span class="chat-quote-body">{{ to.body }}</span>
            <button type="button" class="btn-close" [attr.aria-label]="i18n.t('Cancel the reply')"
                    (click)="chat.dropReply()"></button>
          </div>
        }

        <form class="chat-write" (submit)="send($event)">
          <!-- One row that grows to a few as it is filled, which is what a
               message is: mostly a line, sometimes a paragraph. -->
          <textarea class="form-control chat-box" rows="1" #box [attr.maxlength]="MAX"
                    [placeholder]="i18n.t('Write a message…')" [attr.aria-label]="i18n.t('Write a message…')"
                    (input)="type(box)" (keydown)="key($event)"></textarea>
          <button type="submit" class="btn btn-primary chat-send" [disabled]="!chat.draft().trim() || chat.sending()"
                  [attr.aria-label]="i18n.t('Send')" [title]="i18n.t('Send') + ' · Enter'">
            <app-icon name="arrow" [size]="17" />
          </button>
        </form>
      </section>
    }
  `,
})
export class ChatDock implements AfterViewChecked {
  protected i18n = inject(I18n);
  protected chat = inject(Chat);
  protected auth = inject(Auth);
  protected readonly MAX = MAX_LENGTH;
  protected readonly letters = initialsOf;

  /** The message a «go to the message» press has just taken the reader to, if any. */
  protected flashing = signal<number | null>(null);

  private list = viewChild<ElementRef<HTMLElement>>('list');
  private box = viewChild<ElementRef<HTMLTextAreaElement>>('box');
  /** Whether the reader is at the foot of the list, which is what decides a scroll. */
  private atFoot = true;
  /** The newest message the list has been taken to, so it is done once each. */
  private scrolledTo = 0;
  /**
   * How far the reader was from the **end** of the conversation when a page
   * above it was asked for, put back the moment the page arrives
   * (`ngAfterViewChecked`); null when nothing is on its way.
   *
   * Measured from the end and not from the top because that is the half of
   * the list a page arriving above it does not move: hold that distance and
   * the message being read stays exactly where it was on the screen.
   */
  private heldFromFoot: number | null = null;

  constructor() {
    // Shut and opened again, the list is a **new** element at its own top
    // while the messages are the ones already in hand — so the marker saying
    // «already taken to the newest» has to go with the old element, or the
    // dock opens on the oldest of what it holds instead of the last thing
    // said [329].
    effect(() => {
      if (!this.chat.open()) {
        this.scrolledTo = 0;
        this.atFoot = true;
        this.heldFromFoot = null;
      }
    });
  }

  /**
   * The room as it is drawn: whose each message is, where a day begins, and
   * which messages run on from the one above.
   */
  protected said = computed<Said[]>(() => {
    const me = this.auth.user()?.id;
    let lastDay = '';
    let lastWho: number | string | null = null;
    let lastAt = 0;

    const you = this.i18n.t('You');
    const likes = this.chat.likes();

    return this.chat.messages().map(m => {
      const when = new Date(m.created_at.replace(' ', 'T'));
      // The calendar day itself, which is what a separator is about — never
      // the words «Σήμερα», which are what two different days both read as at
      // midnight.
      const day = when.toDateString();
      const who = m.author_id ?? m.author_name;
      const newDay = day !== lastDay;
      const runOn = !newDay && who === lastWho && when.getTime() - lastAt < RUN_ON_MS;
      [lastDay, lastWho, lastAt] = [day, who, when.getTime()];

      // The reader's own like is named «You», as their own message is: a list
      // of names that starts with your own told from the outside reads as
      // somebody else with your name.
      const given = likes.get(m.id) ?? [];

      return {
        ...m,
        mine: m.author_id !== null && m.author_id === me,
        day: newDay ? this.dayOf(when) : '',
        runOn,
        at: this.timeOf(when),
        likes: given,
        liked: given.some(like => like.person_id !== null && like.person_id === me),
        likedBy: given.map(like => (like.person_id !== null && like.person_id === me ? you : like.person_name)).join(', '),
      };
    });
  });

  /**
   * Which messages are drawn right now, by id [331]: what a quote has to be
   * in to be worth pressing. The room is loaded ten at a time from its end,
   * so a reply read at the foot of a long conversation is usually quoting
   * something nobody has scrolled back to yet.
   */
  protected drawn = computed(() => new Set(this.chat.messages().map(m => m.id)));

  /** Who said a message, to the reader: their own name is «You». */
  protected whoSaid(m: ChatMessage): string {
    return m.author_id !== null && m.author_id === this.auth.user()?.id ? this.i18n.t('You') : m.author_name;
  }

  /**
   * Answer this message: the next thing sent quotes it, and the caret goes
   * where the answer is typed — pressing «reply» is asking to write one, and
   * a second press (on the box) to be allowed to is a press too many.
   */
  protected answer(m: ChatMessage): void {
    this.chat.reply(m);
    this.box()?.nativeElement.focus();
  }

  /**
   * Like this message, or take the like back [332] — one press, the way round
   * the mark is not: `liked` is what is drawn, so `!liked` is what is asked
   * for, and the service never works that out from what it holds.
   */
  protected like(m: Said): void {
    void this.chat.setLike(m, !m.liked);
  }

  /**
   * Go to the message a quote names, where it is drawn: the list scrolls to
   * it and it is marked for a moment, because a panel of grey bubbles gives a
   * reader nothing to see what has just moved under them.
   *
   * Takes a null and does nothing with it, so the template has nothing to
   * assert: the press is only offered for an id that is in `drawn()`.
   */
  protected jump(id: number | null): void {
    if (id === null || !this.goTo(id, 'center')) {
      return;
    }
    this.flashing.set(id);
    setTimeout(() => this.flashing.update(now => (now === id ? null : now)), FLASH_MS);
  }

  /**
   * Go to a message, where it is drawn — and **stand still** for a reader who
   * has asked for less movement, which is the one thing `scrollIntoView` does
   * not work out for itself.
   *
   * `block` is where in the panel it is put, and the two callers want
   * different places: the middle for a quote pressed out of the blue, where
   * what is above and below the message is the context it is read in, and the
   * top for the page just fetched from above, where what is wanted is the
   * next message and the room still to read over it.
   *
   * Answers with the element, or null where that message is not drawn: both
   * callers have somewhere else to be in that case.
   */
  private goTo(id: number, block: ScrollLogicalPosition): HTMLElement | null {
    const el = document.getElementById(`chat-msg-${id}`);
    el?.scrollIntoView({
      block,
      behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth',
    });

    return el;
  }

  /** A day as the reader's language writes it, and «Today» or «Yesterday» for the two that have a word. */
  private dayOf(when: Date): string {
    const today = new Date();
    const yesterday = new Date(today);
    yesterday.setDate(today.getDate() - 1);
    if (when.toDateString() === today.toDateString()) {
      return this.i18n.t('Today');
    }
    if (when.toDateString() === yesterday.toDateString()) {
      return this.i18n.t('Yesterday');
    }

    return when.toLocaleDateString(this.i18n.lang(), { day: 'numeric', month: 'long', year: 'numeric' });
  }

  /** The hour, in the 24 the whole app is written in. */
  private timeOf(when: Date): string {
    return when.toLocaleTimeString(this.i18n.lang(), { hour: '2-digit', minute: '2-digit', hour12: false });
  }

  /** Keep the draft where it survives a navigation, which is the service. */
  protected type(box: HTMLTextAreaElement): void {
    this.chat.draft.set(box.value);
  }

  /**
   * And put the draft **back into the box** whenever the two differ, which is
   * the only way round that works: a `[value]` binding writes the property
   * when its own bound value changes, and a box the reader has typed into is
   * already ahead of it — so a message sent, which empties the draft, left
   * the words sitting in the box as though nothing had gone. It is the hand
   * `pages/profile-page.ts` does the same thing with after an invitation,
   * said once here and for both directions: cleared on a send, and filled
   * again with a half-written line when the dock is drawn afresh.
   *
   * The test before the write is what keeps the caret still: while somebody
   * is typing the two are equal, so nothing is written at all.
   */
  private writeDraft(): void {
    const box = this.box()?.nativeElement;
    if (box && box.value !== this.chat.draft()) {
      box.value = this.chat.draft();
    }
  }

  /**
   * Enter sends and Shift+Enter is a new line, as in every other chat ever
   * written. Read off the event rather than through Angular's own
   * `keydown.enter`, so that what the key does and what the modifiers mean is
   * one rule in one place, said out loud.
   */
  protected key(event: KeyboardEvent): void {
    if (event.key === 'Enter' && !event.shiftKey && !event.ctrlKey && !event.metaKey && !event.altKey) {
      event.preventDefault();
      void this.chat.send();
    }
  }

  protected send(event: Event): void {
    event.preventDefault();
    void this.chat.send();
  }

  /**
   * Escape shuts the dock — unless something is drawn over the page, which
   * answers it first, or a reply is being written, which it calls off [331]:
   * the innermost thing a press can undo is what it undoes, and shutting the
   * panel on somebody who only wanted to stop quoting a message would take
   * their half-written answer off the screen with it.
   */
  @HostListener('document:keydown.escape')
  protected escape(): void {
    if (!this.chat.open() || covered()) {
      return;
    }
    if (this.chat.replyTo()) {
      this.chat.dropReply();
    } else {
      this.chat.shut();
    }
  }

  /**
   * Whether the reader is reading the newest or has gone up to read something
   * older — and, as they get near the top of what is drawn, the page before
   * it [329].
   *
   * A conversation is read **upwards**, so what is above is fetched the way
   * the reader asks for it: by going there. One wheel turn fires this a
   * dozen times and `core/chat.ts`'s `fetchingOlder` is what makes that one
   * request.
   */
  protected scrolled(): void {
    const el = this.list()?.nativeElement;
    if (el) {
      this.atFoot = el.scrollHeight - el.scrollTop - el.clientHeight < AT_FOOT_PX;
      if (el.scrollTop < NEAR_HEAD_PX) {
        this.fetchOlder(el);
      }
    }
  }

  /**
   * One page further back, with **how far from the end of it the reader is**
   * written down first: a page put above what is drawn moves everything under
   * it down by its own height, and the message being read is to stay where it
   * is on the screen.
   */
  private fetchOlder(el: HTMLElement): void {
    if (this.chat.hasOlder() && !this.chat.fetchingOlder()) {
      this.heldFromFoot = el.scrollHeight - el.scrollTop;
      void this.chat.older();
    }
  }

  /**
   * Go to the newest message when one arrives — but only where the reader was
   * at the foot already. Somebody who has scrolled up to read something said
   * an hour ago is not dragged back down because a colleague is typing.
   */
  ngAfterViewChecked(): void {
    this.writeDraft();
    const el = this.list()?.nativeElement;
    if (!el) {
      return;
    }
    // A page has arrived above: the reader is put back as far from the end of
    // the conversation as they were, which is the **same message under their
    // eyes** — everything below where the page landed has moved down by the
    // page's own height, so a distance measured from the end has not changed
    // and a distance measured from the top has changed by exactly that.
    //
    // Said as a height to go **to** and not as a nudge to add, which is what
    // makes this the one hand on the scroll: the browser's own anchoring moves
    // a scroll by that same height when something is inserted above it (the
    // rail is held against the same thing by hand, `.main-nav`'s
    // `overflow-anchor: none` [290]), so a `+=` of ours landed on top of the
    // browser's and carried the reader down by the whole page just fetched. A
    // height to go to is the same height whoever got there first.
    //
    // One line covers the foot as well, which is where the dock opens and
    // where a list too short to scroll tops itself up: a reader at the end is
    // a `clientHeight` from it, and that is the foot of the longer list too.
    if (this.heldFromFoot !== null && !this.chat.fetchingOlder()) {
      el.scrollTop = el.scrollHeight - this.heldFromFoot;
      this.heldFromFoot = null;
      // ...and then **on up to the newest message of that page**, smoothly:
      // the reader was at the top of the room because they were reading
      // upwards, and the next thing they want is the message above the one
      // they had got to, which is the one that has just landed nearest them.
      //
      // The put-back above is not wasted work for being scrolled away from:
      // it is where the movement starts, and starting it from the frame the
      // reader is already looking at is what makes it theirs to follow. Going
      // straight to the message from wherever the browser's own anchoring had
      // left the list would be the jump this whole method exists to avoid.
      //
      // Once per fetch without a flag of its own: `heldFromFoot` is written
      // only by `fetchOlder` and dropped on the line above, so this block is
      // the one pass that follows a page landing — `ngAfterViewChecked` runs
      // again for every poll, and a scroll outside this gate would carry the
      // room off every few seconds. `older()` writes `arrivedAt` on every
      // fetch (null for a page with nothing in it), so what is read here is
      // always this fetch's answer and never the one before.
      const next = this.chat.arrivedAt();
      if (next !== null) {
        this.goTo(next, 'start');
      }
    }
    // Ten messages may not fill the panel, and a list with nothing to scroll
    // fires no scroll event at all — so what is above is asked for here too,
    // until there is either a scrollbar to use or no more room behind it.
    if (!this.chat.loading() && el.scrollHeight <= el.clientHeight) {
      this.fetchOlder(el);
    }
    const newest = this.chat.messages().at(-1)?.id ?? 0;
    if (newest !== this.scrolledTo && this.atFoot) {
      this.scrolledTo = newest;
      el.scrollTop = el.scrollHeight;
    }
  }
}
