import { Injectable, inject, signal } from '@angular/core';
import { Api } from './api';
import { PortalAuth } from './portal-auth';

/**
 * Being told on this device: the owners' portal's half of
 * App\Services\PortalPushService.
 *
 * A push notification needs three things the page cannot do without the
 * browser's leave — a service worker to receive it with every tab shut
 * (public/portal-sw.js), the reader's own permission, and a subscription
 * registered with the browser maker's push service — and this is where the
 * three are asked for, in that order.
 *
 * The rule that matters is **when** they are asked for. Until [204] it was
 * from the switch on the settings page and nowhere else, because a permission
 * prompt that appears because a page loaded is the thing every reader has
 * learned to dismiss and a dismissal in Chrome is close to permanent — but an
 * owner who never opens the settings page was then never told anything at
 * all, which is most of them. So `askOnFirstVisit` asks for them, and what
 * keeps that honest is counting **answers** and not page loads: a browser
 * that has shown the reader a prompt, or had one of our two buttons pressed,
 * is never asked again by itself (`settle`, `localStorage`), while one that
 * refused to prompt without a gesture has asked nothing and is not counted
 * [217]. `sync` asks for nothing at all, ever.
 *
 * `state()` is what the card draws, and every honest case is one of its
 * values rather than a switch that does nothing:
 *
 *   'off'        — this browser can, and has not
 *   'on'         — this browser is listed
 *   'denied'     — the reader (or this browser) has said no; only they can undo it
 *   'unsupported'— no service worker or no push support at all
 *   'install'    — iOS Safari: push arrives only in a home-screen app (16.4+),
 *                  so the portal has to be installed before there is anything
 *                  to switch on
 *   'unavailable'— the server has no key pair; the card is not drawn
 */
export type PushState = 'off' | 'on' | 'denied' | 'unsupported' | 'install' | 'unavailable';

/** Where the worker is: beside index.html, so its scope covers every page of the app. */
const WORKER = 'portal-sw.js';

/**
 * That this browser has been asked once (`askOnFirstVisit`). Beside
 * `vetpal.theme`, and kept for the same reason: it is about the browser and
 * not about the account.
 */
const ASKED = 'vetpal.push.asked';

/**
 * And that the **installed app** has been asked once, which is a question of
 * its own [217]: adding the portal to a home screen is the plainest thing an
 * owner can do to say they want it, and on an iPhone it is the only thing
 * that makes a push possible at all. So an install earns the ask again,
 * whatever was answered in a browser tab before it.
 *
 * On iOS it changes nothing by itself — a home-screen app has its own storage
 * and would not have read the tab's answer anyway — and on Android, where the
 * app and the tab share it, it is the whole of the difference.
 */
const ASKED_APP = 'vetpal.push.asked.app';

@Injectable({ providedIn: 'root' })
export class Push {
  private api = inject(Api);
  private auth = inject(PortalAuth);

  /** What the card draws; undefined until it has been worked out. */
  readonly state = signal<PushState | undefined>(undefined);

  /** How many devices the account has listed in all, this one among them. */
  readonly devices = signal(0);

  /**
   * Why the last `enable()` did not end in 'on', for the card to say — and ''
   * where there is nothing to say, which includes the commonest case of all:
   * the reader was asked and dismissed the prompt, which is an answer and not
   * a fault. It exists because the failures here are the **browser's** and
   * not the server's, and `apiErrors` would otherwise report «a database
   * error» for a service worker that would not start.
   */
  readonly problem = signal('');

  /**
   * Whether to draw the one-line ask in the portal's own page
   * (`portal/portal-shell.ts`) — see `askOnFirstVisit`. Two cases, and the
   * difference between them is what is **spent** [221]: where the browser
   * would not prompt without a gesture (Safari, Firefox) the reader has been
   * asked nothing, so nothing is spent and the bar is drawn again on the next
   * start; where a prompt was shown and waved away (Chrome) that answer is
   * spent the moment it is given (`settle`), and the bar is the one gentler
   * second chance, in that visit and in no later one.
   */
  readonly offer = signal(false);

  /** Whether this browser could ever do it, server and all. */
  supported(): boolean {
    return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
  }

  /**
   * Work out where this device stands, and — if it is already listed and
   * permitted — tell the server about it again.
   *
   * That second half is the whole reason this is called on every portal page
   * load (portal/portal-shell.ts). A subscription outlives our row in two
   * ways: the browser may rotate it by itself, and a password set or reset
   * drops every row of the account on purpose (App\Services\PortalAuthService).
   * Re-sending what the worker already holds puts both right with no prompt
   * and nothing to press — the browser is asked for nothing it has not
   * already granted.
   */
  async sync(): Promise<void> {
    this.state.set(await this.look());
    if (this.state() === 'on') {
      await this.keep();
    }
  }

  /**
   * Ask the **first time** an owner opens the portal in this browser, so that
   * being told is what happens by default rather than something to go and
   * find in the settings [204].
   *
   * Answers whether the asking is **ours** to do: true where the browser would
   * not ask and so has told the reader nothing, which is the one case the
   * portal puts the question itself (`portal/portal-shell.ts`, [224]).
   *
   * Asked **once per browser, for every answer given**, and that is the whole
   * of what makes this safe to do on a page load. A prompt is the kind of
   * thing a reader dismisses by reflex, and in Chrome a dismissal sticks —
   * «denied» outlives the tab and only they can undo it in the browser's own
   * settings. Asking again after that would spend that one answer for
   * nothing. The switch on the settings page stays the way back in.
   *
   * Two browsers will not prompt from a page load at all: Safari (and so
   * every browser on an iPhone) and Firefox both require a **user gesture**,
   * and answer by throwing or by doing nothing. That is not a case to give up
   * on — it is most of the owners — so the ask is drawn in the page instead
   * (`offer`), and its button is the gesture. Chrome needs no such thing and
   * gets the browser's own prompt directly.
   *
   * What is spent is an **answer** and not a page load [217]. A browser that
   * prompted has had its one go, dismissal included, and `settle` is where
   * that is written down. A browser that asked the reader nothing spends
   * nothing, and the bar is drawn again on the next start until one of its two
   * buttons answers it — that is the difference between a reader who said no
   * and an app that was opened, had a line at the top of it, and was closed
   * again.
   *
   * There are two ways of asking nothing, and only one of them can be seen
   * afterwards [221]. Safari **throws**, so the `catch` below is the whole of
   * it, and that is the installed app on an iPhone, which is where this
   * feature is read. Firefox does the same thing in silence: it wants the
   * gesture just as much, and answers a page-load ask by resolving 'default'
   * with no prompt shown — which is the very answer Chrome gives for a prompt
   * the reader dismissed, and so is indistinguishable from it once given. It
   * has to be known **before** the ask, which is what `needsGesture` is for;
   * asking anyway would have reached `settle` and spent this browser's one go
   * on a question nobody was put, leaving the bar never to return — the same
   * failure [217] fixed for Safari.
   */
  async askOnFirstVisit(): Promise<boolean> {
    if (this.asked() || this.state() !== 'off') {
      return false;
    }
    if (needsGesture()) {
      // Nothing asked and nothing spent: a button of ours is the gesture.
      this.offer.set(true);

      return true;
    }
    try {
      // Granted, and the device is subscribed by the same call: on by default.
      if (await this.enable() === 'off' && !this.refused()) {
        // The prompt was shown and waved away. `settle` has written that
        // answer down, so the bar is this visit's second chance and not a
        // standing one — and not a question of ours on top of the browser's,
        // which would be asking twice.
        this.offer.set(true);
      }
    } catch {
      // It refused to prompt at all and threw: the reader has not been asked,
      // and `settle` was never reached, so this browser's ask is still unspent.
      this.offer.set(true);

      return true;
    }

    return false;
  }

  /** «Not now»: an answer, so the ask goes and does not come back by itself. */
  dismissOffer(): void {
    this.remember();
    this.offer.set(false);
  }

  /**
   * Yes: register the worker, ask the reader, subscribe, and tell the server.
   * From a click, or from `askOnFirstVisit` on a browser that allows a prompt
   * without one. Answers what the card should now say.
   */
  async enable(): Promise<PushState> {
    this.problem.set('');
    const key = this.auth.user()?.push_key;
    if (!key || !this.supported()) {
      return this.settle(await this.look());
    }
    const permission = await Notification.requestPermission();
    if (permission !== 'granted') {
      // 'default' is a prompt dismissed rather than refused; either way there
      // is nothing listed, and the card says which of the two it was.
      return this.settle(permission === 'denied' ? 'denied' : 'off');
    }
    try {
      const registration = await this.worker();
      const subscription = await registration.pushManager.subscribe({
        // Required by Chrome, and true of us: every push shows a notification.
        userVisibleOnly: true,
        applicationServerKey: keyBytes(key),
      });
      await this.api.post('portal/push', subscription.toJSON());
    } catch {
      // The browser's own machinery, not the server's: a worker that would not
      // start, a push service that would not answer. Said as that, since the
      // one thing a reader can do about it is try again.
      this.problem.set('This browser could not turn notifications on. Reload the page and try again.');

      return this.settle(this.refused() ? 'denied' : 'off');
    }

    return this.settle('on');
  }

  /**
   * No: the browser's own subscription goes **and** our row does, in that
   * order — a row kept for a subscription the browser has dropped is a push
   * sent into nothing, while a subscription the server has forgotten simply
   * never fires. The endpoint is read before unsubscribing, since there is
   * nothing left to read it from afterwards.
   */
  async disable(): Promise<PushState> {
    const registration = await this.existing();
    const subscription = await registration?.pushManager.getSubscription();
    const endpoint = subscription?.endpoint;
    await subscription?.unsubscribe().catch(() => undefined);
    if (endpoint) {
      await this.api.post('portal/push/off', { endpoint });
    }

    return this.settle(this.refused() ? 'denied' : 'off');
  }

  /* ------------------------------------------------------------- inside */

  /** Said no, by the reader or by the browser's own settings. */
  private refused(): boolean {
    return 'Notification' in window && Notification.permission === 'denied';
  }

  /** Where this device stands, asking the browser for nothing it would prompt about. */
  private async look(): Promise<PushState> {
    if (!this.auth.user()?.push_key) {
      return 'unavailable';
    }
    if (!this.supported()) {
      // An iPhone that is not running the portal from its home screen *could*
      // do this, and the card says how — which is worth more than «your
      // browser cannot», because theirs can.
      return iosSafari() && !installed() ? 'install' : 'unsupported';
    }
    if (this.refused()) {
      return 'denied';
    }
    const subscription = await (await this.existing())?.pushManager.getSubscription();

    return subscription && Notification.permission === 'granted' ? 'on' : 'off';
  }

  /** Send the subscription this browser already holds, so the server's row matches it. */
  private async keep(): Promise<void> {
    const subscription = await (await this.existing())?.pushManager.getSubscription();
    if (subscription) {
      await this.api.post('portal/push', subscription.toJSON()).catch(() => undefined);
      await this.count();
    }
  }

  private async settle(state: PushState): Promise<PushState> {
    this.state.set(state);
    // Whatever came of it, the ask in the page has had its answer.
    this.offer.set(false);
    // And so has this browser: everything that reaches here has either shown
    // the reader a prompt or been pressed by them, which is the one thing
    // `askOnFirstVisit` will not do a second time by itself [217].
    this.remember();
    await this.count();

    return state;
  }

  /**
   * Whether this browser has been asked before. Kept here and not on the
   * account, like the theme: a permission belongs to the browser it was given
   * in, and the same owner on their phone and on the surgery's computer is
   * two devices with two answers.
   *
   * A browser that will not keep it (private mode, site data blocked) answers
   * «not asked» every time, and the ask is then once per visit rather than
   * once ever — which is the right way for this to fail, since the reader can
   * still dismiss it and nothing is stored about them anywhere.
   *
   * The installed app keeps its own answer (`ASKED_APP`), so installing the
   * portal asks once more [217].
   */
  private asked(): boolean {
    try {
      return localStorage.getItem(this.answerKey()) === '1';
    } catch {
      return false;
    }
  }

  private remember(): void {
    try {
      localStorage.setItem(this.answerKey(), '1');
    } catch {
      // Nothing to do: see asked().
    }
  }

  /** Which of the two answers this is — the app's own, or the browser's. */
  private answerKey(): string {
    return installed() ? ASKED_APP : ASKED;
  }

  /** How many devices in all; a failure here is no reason to say anything. */
  private async count(): Promise<void> {
    try {
      this.devices.set((await this.api.get<{ devices: number }>('portal/push', {}, true)).devices);
    } catch {
      this.devices.set(0);
    }
  }

  /**
   * The worker, registered if it is not yet, and **active**.
   *
   * The second half is the whole of why this is a method. `register()`
   * resolves as soon as the registration exists, whose worker may still be
   * installing — and `pushManager.subscribe()` on a registration with no
   * *active* worker fails outright, which on the very first click is every
   * time. `navigator.serviceWorker.ready` is the promise that it has
   * activated, and it is the registration covering this page's scope, which
   * is the one just registered.
   *
   * `updateViaCache: 'none'` because the build does not content-hash this
   * file: without it a browser may keep a copy for up to a day and go on
   * running the worker a new build replaced.
   */
  private async worker(): Promise<ServiceWorkerRegistration> {
    await navigator.serviceWorker.register(new URL(WORKER, document.baseURI).href,
      { updateViaCache: 'none' });

    return navigator.serviceWorker.ready;
  }

  /** The worker if it is already registered — asking for nothing, registering nothing. */
  private async existing(): Promise<ServiceWorkerRegistration | undefined> {
    if (!this.supported()) {
      return undefined;
    }
    try {
      return await navigator.serviceWorker.getRegistration(new URL('.', document.baseURI).href);
    } catch {
      return undefined;
    }
  }
}

/**
 * The server's key, base64url as it travels, as the bytes `subscribe` wants.
 * It is handed over as a raw P-256 point (65 bytes) and the browser will
 * refuse anything else, so the padding and the two substituted characters are
 * put back before decoding.
 */
function keyBytes(key: string): Uint8Array<ArrayBuffer> {
  const padded = (key + '='.repeat((4 - (key.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/');
  const raw = atob(padded);
  const bytes = new Uint8Array(new ArrayBuffer(raw.length));
  for (let i = 0; i < raw.length; i++) {
    bytes[i] = raw.charCodeAt(i);
  }

  return bytes;
}

/**
 * Firefox, where a permission prompt needs a user gesture and asking without
 * one is answered by **silence** rather than by an error [221]: the promise
 * resolves 'default' and the reader is shown nothing at all. Safari's refusal
 * throws and so needs no detecting; this one cannot be told from a dismissal
 * after the fact, so it is told from the browser beforehand.
 *
 * `Firefox/` and not `FxiOS`, which is the Firefox-badged Safari on an iPhone:
 * that one throws like the rest of the platform, and `iosSafari` is what the
 * card already reads it by.
 */
function needsGesture(): boolean {
  return /Firefox\//.test(navigator.userAgent);
}

/**
 * An iPhone or iPad: every browser on one is Safari's engine, so this is
 * about the platform and not about a brand of browser. iPadOS reports itself
 * as a Mac, which the touch points give away.
 */
function iosSafari(): boolean {
  return /iPad|iPhone|iPod/.test(navigator.userAgent)
    || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
}

/** Running from the home screen rather than in a browser tab. */
function installed(): boolean {
  return window.matchMedia('(display-mode: standalone)').matches
    || (window.navigator as { standalone?: boolean }).standalone === true;
}
