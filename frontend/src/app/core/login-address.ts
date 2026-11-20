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
  return path === 'login' || path === 'portal/login' || path === 'contact'
    || path === 'forgot-password' || path.startsWith('reset-password/');
}

/** The portal's pages: on its own host every one, elsewhere those below `portal`. */
function isPortalUrl(url: string): boolean {
  const path = url.split(/[?#]/)[0].replace(/^\/+/, '');

  return portalHost || path === 'portal' || path.startsWith('portal/');
}

/** Puts the two classes on or takes them off for this route-table address. */
export function markLoginAddress(url: string): void {
  const html = document.documentElement.classList;
  html.toggle('login-address', isLoginUrl(url));
  html.toggle('portal-address', isPortalUrl(url));
}

/** As the page starts: the address the browser opened, below the base href. */
export function startLoginAddress(): void {
  const base = new URL(document.baseURI).pathname;
  markLoginAddress(location.pathname.startsWith(base) ? location.pathname.slice(base.length) : location.pathname);
}
