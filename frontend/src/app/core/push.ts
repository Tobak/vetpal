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
 * three are asked for, in that order and **only from a click**. Nothing here
 * runs by itself except `sync`, which asks for nothing.
 *
 * The one rule that matters: `enable()` is called from the switch on the
 * settings page and nowhere else. A permission prompt that appears because a
 * page loaded is the thing every reader has learned to dismiss, and a
 * dismissal in Chrome is close to permanent — «denied» survives the tab, and
 * an owner who has never heard of the feature would have refused it for good
 * before reading what it was.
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
   * Yes: register the worker, ask the reader, subscribe, and tell the server.
   * **Only ever from a click.** Answers what the card should now say.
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
    await this.count();

    return state;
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
