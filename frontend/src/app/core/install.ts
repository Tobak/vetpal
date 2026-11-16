import { Injectable, signal } from '@angular/core';

/**
 * Adding VetPal to a phone's home screen, from a button in the portal's own
 * top (`portal/portal-shell.ts`) [207].
 *
 * It is worth a button rather than being left to the browser's menu because
 * **installing is what makes notifications possible at all on an iPhone**:
 * iOS 16.4+ delivers a push only to a home-screen app, so an owner reading
 * the portal in a Safari tab can be told nothing (see `core/push.ts`). It also
 * gives them the app without the address bar, which is the point of the
 * manifest.
 *
 * **On a phone or a tablet only** [208]. Installing is a thing you do to a
 * device you carry; on a desktop the offer is noise beside a window that is
 * already an app's size. `(pointer: coarse)` is what asks that — the
 * **primary** pointer being a finger — rather than a width, which says
 * nothing about the device, or a user-agent string, which lies.
 *
 * **And it is always there** [208], not only while the browser happens to be
 * offering. The browsers divide in two and the button must not:
 *
 *   **Chrome, Edge, Android** fire `beforeinstallprompt` when the page is
 *     installable, and hand over an event that can be `prompt()`ed later —
 *     from a click of ours, which is the whole reason to keep it. But it is
 *     spent the moment it is answered: a second `prompt()` throws, and Chrome
 *     will not fire another until the page is loaded again. A button that
 *     disappeared with it left a reader who had dismissed the prompt by
 *     accident with no way back.
 *   **Safari, and so every browser on an iPhone**, never fires it at all and
 *     has no way to install from script.
 *
 * So the event is an optimisation and never the reason the button exists:
 * where there is one it is spent, and where there is not the button says
 * **how** instead. Either way it does something.
 *
 * It is **not drawn in the installed app itself**, where it would offer to do
 * a thing already done: `installed()` reads the display mode the app is
 * running in, which is `standalone` exactly when it was opened from the home
 * screen (and iOS's own `navigator.standalone` for the versions that predate
 * the media query). Nor after an install done from the button in this very
 * tab (`appinstalled`) — a tab does not become the app, so nothing else would
 * notice.
 */
@Injectable({ providedIn: 'root' })
export class Install {
  /**
   * The browser's own offer, kept until the reader asks for it. Null where
   * the browser has none — which is Safari always, and Chrome until the page
   * counts as installable or once it already is.
   */
  private offer: BeforeInstallPromptEvent | null = null;

  /**
   * Whether `install()` can do it here, rather than only explain it. It is
   * **not** what decides whether the button is drawn (see `offered`): the
   * button is always there on a phone, and this only decides what pressing it
   * does.
   */
  readonly canPrompt = signal(false);

  /** Installed from this very tab, which is the one case a tab always knows of. */
  private readonly done = signal(false);

  /**
   * The app is **already on this device**, read in a browser tab [209].
   *
   * `navigator.getInstalledRelatedApps()` is the only way to ask that, and it
   * only answers about apps the manifest claims as its own — hence the
   * `related_applications` entries in `public/manifest.webmanifest`, which
   * point the manifest at itself. Without them Chrome reports nothing and
   * every tab goes on offering an app the phone already has.
   *
   * **Chrome and Android only.** Safari has no such API and no substitute, so
   * on an iPhone a browser tab cannot be told the app is on the home screen;
   * the button goes on being offered there, which is the one case this does
   * not cover and cannot.
   */
  private readonly alreadyThere = signal(false);

  constructor() {
    if (typeof window === 'undefined') {
      return;
    }
    window.addEventListener('beforeinstallprompt', event => {
      // Chrome's own banner is suppressed by this; the button below replaces it,
      // which is the point — it appears where the reader is already looking.
      event.preventDefault();
      this.offer = event as BeforeInstallPromptEvent;
      this.canPrompt.set(true);
    });
    // Installed from our button or from the browser's menu: there is nothing
    // left to offer in this tab either way.
    window.addEventListener('appinstalled', () => {
      this.offer = null;
      this.canPrompt.set(false);
      this.done.set(true);
    });
    void this.askWhetherItIsAlreadyThere();
  }

  /**
   * Ask the browser, once, whether this app is already on the device — so a
   * tab opened on a phone that has it does not offer it again.
   *
   * Quiet in every way it can fail: the API is Chrome's alone, it rejects
   * outright on an insecure origin, and an empty answer is the ordinary case.
   */
  private async askWhetherItIsAlreadyThere(): Promise<void> {
    const ask = (navigator as NavigatorWithRelatedApps).getInstalledRelatedApps;
    if (typeof ask !== 'function') {
      return;
    }
    try {
      const apps = await ask.call(navigator);
      if (apps.some(app => app.platform === 'webapp')) {
        this.alreadyThere.set(true);
      }
    } catch {
      // Asked and not answered: the button stays, which is the safe way round.
    }
  }

  /** Running from the home screen, where the button has nothing to offer. */
  installed(): boolean {
    try {
      return window.matchMedia('(display-mode: standalone)').matches
        || (window.navigator as { standalone?: boolean }).standalone === true;
    } catch {
      return false;
    }
  }

  /**
   * An iPhone or iPad, where installing is by hand. Every browser on one is
   * Safari's engine, so this asks about the platform and not about a brand;
   * iPadOS reports itself as a Mac, which the touch points give away.
   */
  iosLike(): boolean {
    return /iPad|iPhone|iPod/.test(navigator.userAgent)
      || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  }

  /**
   * A phone or a tablet, which is the only place this is worth offering.
   *
   * The **primary** pointer being a finger is the question, not the screen's
   * width (a narrow window on a desktop is still a desktop) and not the
   * user-agent string. A laptop with a touchscreen answers `fine`, because
   * its primary pointer is still the trackpad; `any-pointer: coarse` would
   * have caught it and is the wrong question.
   */
  mobile(): boolean {
    try {
      return window.matchMedia('(pointer: coarse)').matches || this.iosLike();
    } catch {
      return false;
    }
  }

  /**
   * Whether to draw the button: on a phone or tablet, and not where the app
   * is already there. Deliberately **not** conditional on there being a live
   * `beforeinstallprompt` — that comes and goes, and the button must not
   * (see the note at the top). Pressing it always does something.
   */
  offered(): boolean {
    return this.mobile() && !this.installed() && !this.done() && !this.alreadyThere();
  }

  /**
   * Ask the browser to install, and say which of three things happened —
   * because only one of them means the reader should be told **how**:
   *
   *   'installed'   — the browser did it.
   *   'dismissed'   — the browser asked and they said no. They have just
   *                   answered the question, so following it with a dialog of
   *                   ours saying «here is another way» is asking twice.
   *   'unavailable' — there was nothing to ask with: Safari always, and
   *                   Chrome once its one offer has been spent. **This** is
   *                   when the button explains itself instead.
   */
  async install(): Promise<'installed' | 'dismissed' | 'unavailable'> {
    const offer = this.offer;
    if (!offer) {
      return 'unavailable';
    }
    // Spent either way: a second prompt() on the same event throws.
    this.offer = null;
    this.canPrompt.set(false);
    try {
      await offer.prompt();

      return (await offer.userChoice).outcome === 'accepted' ? 'installed' : 'dismissed';
    } catch {
      return 'unavailable';
    }
  }
}

/**
 * Chrome's own event, which TypeScript's DOM library does not describe
 * because it is in no standard — written out here rather than cast to `any`
 * at the two places that touch it.
 */
interface BeforeInstallPromptEvent extends Event {
  prompt(): Promise<void>;
  readonly userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>;
}

/** Likewise `getInstalledRelatedApps`, which is Chrome's and in no standard either. */
interface NavigatorWithRelatedApps extends Navigator {
  getInstalledRelatedApps?: () => Promise<{ platform?: string; id?: string; url?: string }[]>;
}
