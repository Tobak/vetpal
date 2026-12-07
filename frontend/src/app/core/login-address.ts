import { portalHost } from './portal-host';

/**
 * **Is the page a login screen** [368] — the clinic's `/login` or the owners'
 * `/portal/login` — said as a class on `<html>` (`login-address`), so the
 * stylesheet can draw the screen's green before the screen itself exists.
 *
 * Both logins are a real form post (pages/login-page.ts), so checking the
 * password is a page load: the app starts again from nothing, and for that
 * moment there is no `.login-screen` for `:has()` to find. Read off the address
 * as the page starts (main.ts), as `theme.ts` reads the portal's, and again on
 * every navigation (app.ts), so it is off once the address is not a login.
 * `public/boot.js` sets both classes before the first frame [370], from a copy of
 * these rules: change them together.
 *
 * And beside it **whether it is the owners' portal** [369] (`portal-address`),
 * which never has the clinic's rail: the loading arrows, which stand right of
 * where the rail would be on the clinic's pages [352], stand in the middle there.
 */
export function isLoginUrl(url: string): boolean {
  const path = url.split(/[?#]/)[0].replace(/^\/+|\/+$/g, '');

  // On portal.vetpal.net the portal's login is `/login` too: a login all the same.
  // The contact form the clinics' login links to is drawn as one [394], and so
  // are the two pages of a forgotten password, which are reached from it.
  // And every page a message's link opens [444]: a colleague's invitation, an
  // owner's confirmation and an owner's password link (on the portal's own
  // host, read off the browser, that last is plain `password/…`). And the
  // sign-up, a sibling of the login it links to.
  return path === 'login' || path === 'portal/login' || path === 'contact' || path === 'sign-up'
    || path === 'forgot-password' || path.startsWith('reset-password/')
    || path.startsWith('join/') || path.startsWith('confirm-email/')
    || path.startsWith('portal/password/') || (portalHost && path.startsWith('password/'));
}

/**
 * **Whether this browser was last signed in** — kept by `Auth` whenever it
 * learns who is reading, and read where nobody has been asked yet: the FAQ is
 * drawn in the login's colours for a reader who is not signed in, and that
 * must be known before the first frame, as a login's address is, or the page
 * flashes white until the server has answered. Only a guess: `FaqPage` puts
 * the classes right once `Auth` knows, and the guess is then the truth again.
 * `public/boot.js` reads the same key: change them together.
 */
export const SIGNED_IN_KEY = 'vetpal.signed-in';

export function seemsSignedIn(): boolean {
  try {
    return localStorage.getItem(SIGNED_IN_KEY) === '1';
  } catch {
    return false; // storage shut: a stranger, as most readers without it are
  }
}

/**
 * Whether the reader **seems** not to be signed in, before anybody has asked:
 * the browser says so, or the page they are on now is in the login's colours
 * (a login, or the FAQ drawn as one) — which only a stranger reads, whatever
 * a stale key says. Arriving from a login the ground then stays green until
 * the server has answered, rather than going white for the length of the
 * question; `FaqPage` sets it right once `Auth` knows.
 */
export function seemsSignedOutHere(): boolean {
  const html = document.documentElement.classList;

  return !seemsSignedIn() || html.contains('login-address') || html.contains('faq-address');
}

/** The FAQ read by somebody who seems not to be signed in: the login's colours [faq-address]. */
function isPublicFaqUrl(url: string): boolean {
  return url.split(/[?#]/)[0].replace(/^\/+|\/+$/g, '') === 'faq' && seemsSignedOutHere();
}

/** The portal's pages: on its own host every one, elsewhere those below `portal`. */
function isPortalUrl(url: string): boolean {
  const path = url.split(/[?#]/)[0].replace(/^\/+/, '');

  return portalHost || path === 'portal' || path.startsWith('portal/');
}

/** Puts the two classes on or takes them off for this route-table address. */
export function markLoginAddress(url: string): void {
  const html = document.documentElement.classList;
  // Asked first: it reads the classes the page being left wears.
  const faq = isPublicFaqUrl(url);
  html.toggle('login-address', isLoginUrl(url));
  html.toggle('portal-address', isPortalUrl(url));
  html.toggle('faq-address', faq);
}

/** As the page starts: the address the browser opened, below the base href. */
export function startLoginAddress(): void {
  const base = new URL(document.baseURI).pathname;
  markLoginAddress(location.pathname.startsWith(base) ? location.pathname.slice(base.length) : location.pathname);
}
