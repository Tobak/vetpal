import { Injectable } from '@angular/core';
import { portalHost } from './portal-host';

/**
 * Beside index.html, which is where the link in it used to point. The `?v=`
 * is bumped whenever the file itself changes — it is copied as it is and a
 * browser holds on to an installed app's manifest — which [227] did, the
 * `theme_color` being the brand's own orange and that having moved.
 */
const MANIFEST = 'manifest.webmanifest?v=6';

/**
 * The two that make a copy on a home screen run as an **app** rather than open
 * a browser tab: the modern one, and Apple's, which is what an iPhone reads
 * when «Add to Home Screen» is chosen.
 */
const STANDALONE = ['mobile-web-app-capable', 'apple-mobile-web-app-capable'];

/**
 * Which of the two apps may be installed [226]: the owners' **portal**, and
 * never the clinic's app.
 *
 * They are one checkout and one `index.html`, so until now they were one
 * installable thing as well — the manifest and the two metas were in the head
 * of every page, and a vet's browser offered «Install app» on the calendar
 * exactly as an owner's offers it on the portal. Installed, it opened the
 * clinic's app in a window with no address bar: a thing nobody asked for and
 * nothing in the app ever offered (the «Install the app» button is the
 * portal's alone [207]), which the clinic would then have to keep up to date
 * on a phone that is not where any of that work is done. The portal is the
 * opposite case and the reason the manifest exists: on an iPhone a push
 * arrives **only** in an installed app [201], so for an owner, installing is
 * the feature.
 *
 * The decision cannot be the scope's, which would have been the tidy way:
 * narrowing `scope` to the portal would make a clinic page uninstallable by
 * itself, but at `portal.vetpal.net` the portal's own addresses are the short
 * ones (`/settings`, not `/portal/settings`, §1), so every page of the
 * installed app would then be **outside** its scope and open in a browser tab.
 * So the scope stays the whole app and the **link** is what moves: it is in
 * the head while the address is the portal's and nowhere else, which is one
 * rule for all three layouts, because the router's own url is in the route
 * table's terms on every one of them — `portal.vetpal.net`'s serializer gives
 * `/portal/...` back whatever the address bar says.
 *
 * `start_url` is `portal` in the manifest for the same reason: an install
 * begun from a portal page must open the **portal** and not the app's root,
 * which is the clinic's login. It is read on every layout — `/vetpal/portal`
 * here, `/portal` live — and on the portal's own name the router takes that
 * longer form too and tidies the address afterwards.
 *
 * **Only once an owner is signed in**: the login and the page a link opens to
 * choose a password are portal addresses too, but with the manifest in their
 * head Chrome offered its own «Install» banner there — `core/install.ts`, which
 * holds that banner back for the shell's button, is only created by the
 * signed-in shell — and an app installed from the login is an app the owner
 * then signs in to a second time. So those two pages carry no manifest and the
 * offer comes after signing in, from the shell's «Install the app».
 */
@Injectable({ providedIn: 'root' })
export class Installable {
  /**
   * Before the **first** navigation, from the address itself. A page asks the
   * browser whether this app is already on the device as it is created
   * (`core/install.ts`, once and never again), and that question is answered
   * out of the manifest's `related_applications` — so it has to be asked with
   * the manifest already in the head, which is a moment earlier than the
   * router's first `NavigationEnd`. The address is read here and the router's
   * url everywhere after it, the two differing only at `portal.vetpal.net`,
   * where the host answers for both.
   */
  constructor() {
    this.set((portalHost || isPortalAddress()) && !signingIn(addressInPortal()));
  }

  /** Called on every navigation (app.ts): the address decides. */
  forUrl(url: string): void {
    this.set((portalHost || isPortal(url)) && !signingIn(url.split(/[?#]/)[0].replace(/^\/portal\/?/, '')));
  }

  /**
   * A browser works out whether a page can be installed from what is in the
   * head **now**, so adding and removing it is enough; nothing has to be
   * reloaded. A `beforeinstallprompt` that has already been handed to
   * `core/install.ts` is spent either way, which is why that class never
   * depends on having one.
   */
  private set(installable: boolean): void {
    const head = document.head;
    const link = head.querySelector<HTMLLinkElement>('link[rel="manifest"]');
    if (installable && !link) {
      const added = document.createElement('link');
      added.rel = 'manifest';
      // Against the page's own base href, so the one line serves every layout.
      added.href = new URL(MANIFEST, document.baseURI).href;
      head.appendChild(added);
    } else if (!installable && link) {
      link.remove();
    }
    for (const name of STANDALONE) {
      const meta = head.querySelector<HTMLMetaElement>(`meta[name="${name}"]`);
      if (installable && !meta) {
        const added = document.createElement('meta');
        added.name = name;
        added.content = 'yes';
        head.appendChild(added);
      } else if (!installable && meta) {
        meta.remove();
      }
    }
  }
}

/**
 * Whether this is a page of the portal. The **router's** url, not the address
 * bar's: at `portal.vetpal.net` the two differ by exactly this segment, and it
 * is the router's form that both carry inside the app.
 */
function isPortal(url: string): boolean {
  const path = url.split(/[?#]/)[0];

  return path === '/portal' || path.startsWith('/portal/');
}

/**
 * The portal's two pages read before signing in, given a path below the
 * portal (`login`, `password/…`).
 */
function signingIn(path: string): boolean {
  return path === 'login' || path.startsWith('password/');
}

/**
 * The address bar's path below the portal, before the router has said
 * anything: below the base href on the portal's own name, where the portal is
 * the root, and below `portal/` under it everywhere else.
 */
function addressInPortal(): string {
  const base = new URL(document.baseURI).pathname;
  const path = location.pathname.startsWith(base)
    ? location.pathname.slice(base.length)
    : location.pathname.replace(/^\//, '');

  return portalHost ? path : path.replace(/^portal\/?/, '');
}

/**
 * The same question of the **address bar**, for the one moment before the
 * router has said anything: what is below this layout's base href, which is
 * `/vetpal/` here and `/` live. The portal's own name never reaches this —
 * `portalHost` has answered already — which is exactly why it can be this
 * simple.
 */
export function isPortalAddress(): boolean {
  const base = new URL(document.baseURI).pathname;
  const path = location.pathname.startsWith(base)
    ? location.pathname.slice(base.length)
    : location.pathname.replace(/^\//, '');

  return path === 'portal' || path.startsWith('portal/');
}
