/*
 * Before the first frame [370]: the page's classes and theme, read off the
 * address and the browser's stored choice, so a page load — a wrong password,
 * signing in, signing out — never shows a frame in the wrong colours while the
 * app downloads. A file of its own, loaded blocking in the head, because the
 * CSP forbids an inline script. It repeats, in miniature, what the app does
 * again once it starts: core/login-address.ts (the two classes) and
 * core/theme.ts's storedTheme() (the theme). Change them together.
 */
(function () {
  var root = document.documentElement;
  try {
    var base = new URL(document.baseURI).pathname;
    var path = location.pathname.indexOf(base) === 0 ? location.pathname.slice(base.length) : location.pathname;
    path = path.replace(/^\/+|\/+$/g, '');
    var portalHost = location.hostname.split('.')[0] === 'portal';
    var portal = portalHost || path === 'portal' || path.indexOf('portal/') === 0;
    if (path === 'login' || path === 'portal/login' || path === 'contact'
      || path === 'forgot-password' || path.indexOf('reset-password/') === 0 || path === 'sign-up'
      // Every page a message's link opens [444], the portal's password link
      // plain password/… on its own host.
      || path.indexOf('join/') === 0 || path.indexOf('confirm-email/') === 0
      || path.indexOf('portal/password/') === 0 || (portalHost && path.indexOf('password/') === 0)) root.classList.add('login-address'); // [394]
    if (portal) root.classList.add('portal-address');
    // A login's bar shows its logo from its first frame (styles.css), so the
    // picture is asked for with the page there — and only there: every other
    // page draws its logo with the page, as it always has. And so does the
    // portal's login opened from the FAQ (pages/faq-page.ts, `from=faq`): it
    // arrives the way the FAQ itself did, the bar first and the logo after.
    var late = /[?&]from=faq(&|$)/.test(location.search);
    if (late) root.classList.add('logo-late');
    if (root.classList.contains('login-address') && !late) {
      var logo = document.createElement('link');
      logo.rel = 'preload';
      logo.as = 'image';
      logo.href = 'logo2.png?v=6';
      logo.setAttribute('fetchpriority', 'high');
      document.head.appendChild(logo);
    }
    // The FAQ for a reader who seems not to be signed in: the login's colours
    // from the first frame (core/login-address.ts's seemsSignedIn).
    var signedIn = false;
    try { signedIn = localStorage.getItem('vetpal.signed-in') === '1'; } catch (e) { /* storage shut: a stranger */ }
    if (path === 'faq' && !signedIn) root.classList.add('faq-address');

    var theme = portal ? 'dark' : 'light';
    try {
      var saved = localStorage.getItem('vetpal.theme');
      if (saved === 'light' || saved === 'dark') theme = saved;
      else if (saved === 'auto') theme = matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    } catch (e) { /* storage shut: the default */ }
    root.setAttribute('data-theme', theme);
    root.setAttribute('data-bs-theme', theme);

    // Opened by a sign-in or sign-out [371] (core/arrive.ts), **or by a
    // refresh** [375]: unseen until the app says it is ready, so the page left
    // stays on screen meanwhile — and shown regardless after a while, should
    // the app never get that far.
    var note = [];
    try {
      note = String(sessionStorage.getItem('vetpal.arriving') || '').split('|');
      sessionStorage.removeItem('vetpal.arriving');
    } catch (e) { /* storage shut: only a refresh is told */ }
    var left = Number(note[0]);
    var reload = false;
    try {
      var nav = performance.getEntriesByType('navigation')[0];
      reload = !!nav && nav.type === 'reload';
    } catch (e) { /* no timing: not a refresh as far as we know */ }
    // **And the portal's login opened from the FAQ** (`from=faq`, read above):
    // a page load to another name live (portal.vetpal.net), so no note of ours
    // reaches it — the address carries it instead. Held unseen under the
    // login's cover and faded in when ready, as a sign-in is.
    if ((left && Date.now() - left < 30000) || reload || (late && root.classList.contains('login-address'))) {
      root.classList.add('arriving');
      // The login's bar and ground drawn over the page while it builds [372]:
      // leaving a login screen, or arriving at one (signing out, a refresh).
      if (note[1] === 'login' || root.classList.contains('login-address')) root.classList.add('login-cover');
      // **Signing in, the login does not fade out**: the browser's own
      // crossfade (styles.css's @view-transition) is skipped, so the login
      // stands as it was — its cover and the copies of its card — until the
      // page is ready and fades in over it. Signing out keeps its crossfade.
      if (note[1] === 'login') {
        window.addEventListener('pagereveal', function (e) {
          if (e.viewTransition) e.viewTransition.skipTransition();
        }, { once: true });
      }
      // Only for an app that never starts: once it has, it takes this over
      // (core/arrive.ts's takeOver) and waits for the page itself [381].
      window.vpArriveFallback = setTimeout(function () {
        root.classList.remove('arriving', 'login-cover');
        var stale = document.getElementById('vp-cover-card');
        if (stale) stale.remove();
      }, 8000);
    }

    // And the page left's frame where it stood [376][377] — its menu, bar,
    // footer, a login's card: the copies core/arrive.ts's keepFrame() made.
    // Read once and cleared, used or not; used on a refresh of the same
    // address and leaving a login screen. Put on <html> itself — there is no
    // <body> yet — in a holder wearing the page's classes, so the rules said
    // of `.page …` still hold; positioned by script, the CSP refusing a style
    // attribute.
    var frame = null;
    try {
      frame = JSON.parse(sessionStorage.getItem('vetpal.cover') || 'null');
      sessionStorage.removeItem('vetpal.cover');
    } catch (e) { /* none */ }
    var fromLogin = note[1] === 'login' && left && Date.now() - left < 30000;
    if (frame && frame.pieces && frame.pieces.length && root.classList.contains('arriving')
        && ((reload && frame.url === location.href) || fromLogin)) {
      // Two levels: the outer one carries `login-address` when the copies are a
      // login's [382] — its bar and footer are green only under that class, and
      // the page they cover is no login — and the inner one the page's classes.
      var holder = document.createElement('div');
      holder.id = 'vp-cover-card';
      if (frame.login) holder.className = 'login-address';
      holder.setAttribute('aria-hidden', 'true');
      holder.inert = true;
      var pageBox = document.createElement('div');
      pageBox.className = String(frame.page || '');
      holder.appendChild(pageBox);
      for (var i = 0; i < frame.pieces.length; i++) {
        var piece = frame.pieces[i];
        var box = document.createElement('div');
        box.innerHTML = piece.html;
        var copy = box.firstElementChild;
        if (!copy) continue;
        // The copy's own styles, kept out of the markup by keepFrame (arrive.ts):
        // set through the style object, which the CSP allows where an attribute
        // is refused.
        var styled = box.querySelectorAll('[data-vp-style]');
        for (var s = 0; s < styled.length; s++) {
          styled[s].style.cssText = styled[s].getAttribute('data-vp-style');
          styled[s].removeAttribute('data-vp-style');
        }
        copy.style.position = 'fixed';
        copy.style.margin = '0';
        copy.style.left = piece.x + 'px';
        copy.style.top = piece.y + 'px';
        copy.style.right = 'auto';
        copy.style.bottom = 'auto';
        copy.style.width = piece.w + 'px';
        if (piece.h) copy.style.height = piece.h + 'px';
        copy.style.transform = 'none';
        pageBox.appendChild(copy);
      }
      root.appendChild(holder);
    }
  } catch (e) { /* the app settles all of it again as it starts */ }
})();
