/**
 * **No flash between signing in or out and the page after it** [371].
 *
 * Both are a page load (the login is a real form post, for password managers;
 * signing out lands on the login with a page load, for the same reason), so
 * the page that comes next starts from nothing. Just before leaving, the page
 * says so here; `public/boot.js` reads it on the next page before the first
 * frame and puts `arriving` on `<html>`, which keeps the whole app unseen —
 * nothing contentful, so the browser goes on showing the page that was left
 * (Chrome's paint holding) — while it starts and fetches what it shows. Then
 * `arrived()` lets it fade in. Kept in `sessionStorage` (this tab only) with
 * the time, so a leaving that never happened is forgotten within seconds.
 * boot.js reads the same key: change them together.
 *
 * **Leaving a login screen, its bar and ground stay** [372]: the note says so
 * (`|login`), boot.js adds `login-cover`, and the stylesheet draws the login's
 * green, its bar and its logo under the hidden page — so if the browser stops
 * holding the old page before the new one is ready, what shows is the same
 * screen, not the next page's empty ground — fading out as the page fades in.
 * The same **arriving at** a login screen (signing out) and on **a refresh**
 * [375], which boot.js tells from the navigation's own type; and the page
 * left is crossfaded into the first frame by the browser itself (the
 * stylesheet's `@view-transition`), so signing out fades the app into the
 * login rather than cutting to it.
 */
const KEY = 'vetpal.arriving';
/** How long the fade-in takes; the stylesheet's `arrive` says the same. */
const FADE_MS = 300;

/**
 * **Signing out, the page goes at once** [384]: the moment it is pressed the
 * page is covered by the login's own cover — its green, its bar and logo, the
 * picture the login's first frame draws (`html.signing-out::after`) — so
 * nothing of the page is left to fade, the login page that follows starts
 * from the same picture, and the login fades in over it when ready. ([379]
 * took the menu and bars out of the browser's picture; [383] kept the
 * content standing until the login was ready. Both gone.)
 */
let signingOut = false;

/** Just before a sign-in or sign-out (`out`) takes this tab to another page. */
export function leaving(out = false): void {
  signingOut = out;
  if (out) document.documentElement.classList.add('signing-out');
  const login = document.documentElement.classList.contains('login-address');
  try {
    sessionStorage.setItem(KEY, `${Date.now()}${login ? '|login' : out ? '|out' : ''}`);
  } catch {
    // storage shut: the next page simply draws as it loads
  }
}

/** Where a page leaves a copy of its frame for the next one [376][377]. */
const FRAME = 'vetpal.cover';
/**
 * The parts of a page that stay on screen while the next one loads: the main
 * menu, the bar (with what stands under it), the footer, the portal's bar,
 * the portal login's bar, and a login screen's card.
 */
const PIECES = ['.sidebar', '.app-top', '.app-footer', '.portal-top', '.login-bar', '.card.login-screen'];

/**
 * **The frame stays until the next page fades in** [376][377]. A stylesheet
 * can draw a login's bar and ground [372], but not a menu, a bar with a
 * clinic's name in it, or a form with what was typed in it — so as a page
 * goes (`pagehide`) it leaves a copy of each of `PIECES` that is on screen:
 * its markup, where it stood and its size. boot.js puts them over the next
 * page before its first frame — **on a refresh** of the same address, and
 * **leaving a login screen** (a sign-in, a wrong password) — and they go when
 * the page is ready (the stylesheet's `#vp-cover-card`).
 *
 * What a copy carries is what was on screen, read by this tab's next page and
 * cleared by it: an email typed, a search typed — and **never a password**:
 * a password box is made one again whatever the eye had it showing, with as
 * many dots as there were letters. No hidden field (the CSRF token among
 * them), and no `id`, `name`, `for` or `autofocus`, so nothing takes a copy
 * for the real thing. A flash message is left out: a refresh does not repeat it.
 */
export function keepFrame(): void {
  const pieces = [];
  // Signing out nothing of the page goes on [384]: it is gone already.
  for (const selector of signingOut ? [] : PIECES) {
    const real = document.querySelector<HTMLElement>(selector);
    if (!real) continue;
    const at = real.getBoundingClientRect();
    if (at.width === 0 || at.right <= 0 || at.left >= innerWidth) continue; // a closed drawer, say
    const copy = real.cloneNode(true) as HTMLElement;
    const typed = real.querySelectorAll('input');
    copy.querySelectorAll('input').forEach((input, i) => {
      const from = typed[i];
      if (from.type === 'hidden') {
        input.remove();
      } else if (from.name === 'password' || from.autocomplete.includes('password')) {
        input.type = 'password';
        input.setAttribute('value', '0'.repeat(Math.min(from.value.length, 64)));
      } else if (from.type === 'checkbox' || from.type === 'radio') {
        input.toggleAttribute('checked', from.checked);
      } else {
        input.setAttribute('value', from.value);
      }
    });
    // Nor the new-version bar: the reload is what it asked for, and a copy of
    // it drawn over the page while the new version builds read as the reload
    // not having happened.
    copy.querySelectorAll('.flash, .loading-screen, .update-bar').forEach(el => el.remove());
    for (const el of [copy, ...Array.from(copy.querySelectorAll('[id], [name], [for], [autofocus]'))]) {
      for (const attr of ['id', 'name', 'for', 'autofocus']) el.removeAttribute(attr);
    }
    // What the app set through `[style.x]` (a meter's width, say) is a `style`
    // attribute in the markup, and markup with one put back by `innerHTML` is
    // refused by the CSP (`style-src 'self'`) — once per attribute, on every
    // refresh. So it travels under another name and boot.js sets it through
    // the element's style object, which the CSP allows.
    for (const el of [copy, ...Array.from(copy.querySelectorAll('[style]'))]) {
      const css = el.getAttribute('style');
      el.removeAttribute('style');
      if (css) el.setAttribute('data-vp-style', css);
    }
    // The height too: the menu is a column whose list scrolls inside it, and
    // left to its content it would push the account off the bottom.
    pieces.push({ html: copy.outerHTML, x: at.left, y: at.top, w: at.width, h: at.height });
  }
  try {
    sessionStorage.setItem(FRAME, JSON.stringify({
      url: location.href,
      page: document.querySelector('.page')?.className ?? '',
      // A login's bar and footer are green by `.login-address .page …` [382]:
      // the next page is no login, so its copies bring the class with them.
      login: document.documentElement.classList.contains('login-address'),
      pieces,
    }));
  } catch {
    // storage shut, or too much to keep: the next page draws as it loads
  }
}

/** Whether this page was opened by one (boot.js has said so). */
export function arriving(): boolean {
  return document.documentElement.classList.contains('arriving');
}

/**
 * The app has started [381]: boot.js's 8s fallback is for an app that never
 * does, and left running it showed a page still fetching — at once, with no
 * fade — wherever a sign-in's requests add up to more (each is about a second
 * locally, and they come one after another). From here the app decides, and
 * its own limit is `LIMIT_MS`, which reveals with the same fade.
 */
const LIMIT_MS = 30000;
export function takeOver(): void {
  clearTimeout((window as Window & { vpArriveFallback?: number }).vpArriveFallback);
  setTimeout(() => arrived(), LIMIT_MS);
}

/** The page is ready: show it, fading in. */
export function arrived(): void {
  const root = document.documentElement.classList;
  if (!root.contains('arriving')) return;
  root.remove('arriving');
  // `revealed` stays: a login revealed this way has shown its logo all along,
  // on the cover, so it does not hide it again while its token comes [375].
  root.add('arrived', 'revealed');
  setTimeout(() => {
    root.remove('arrived', 'login-cover');
    document.getElementById('vp-cover-card')?.remove();
  }, FADE_MS + 100);
}
