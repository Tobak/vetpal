/**
 * VetPal's service worker — a **push receiver and nothing else**.
 *
 * There is deliberately no `fetch` handler here, and VetPal is not an offline
 * app: every page and every answer still goes to the network exactly as it
 * always has, and nothing of a clinic's or an owner's records is ever cached
 * by a worker. A worker exists only because a browser will not hand a push
 * notification to a page — it hands it to this, which may be woken with every
 * tab closed, which is the whole point (App\Services\PortalPushService).
 *
 * It is registered by the owners' portal alone (src/app/core/push.ts). Its
 * scope is its own folder, which is "/" at portal.vetpal.net and "/vetpal/"
 * in the local checkout, and both of those cover the portal's pages. The
 * clinic's app falls inside the second one and is untouched by it: with no
 * fetch handler, a controlled page behaves as an uncontrolled one.
 *
 * The file is copied by the build without a content hash, so `.htaccess`
 * keeps it `no-cache` and the registration asks for `updateViaCache: 'none'`
 * — a stale worker would otherwise outlive the build that replaced it.
 */

/** What the server sends (PortalPushService::payload), and what we do without. */
function news(event) {
  try {
    return event.data ? event.data.json() : {};
  } catch {
    return {};
  }
}

self.addEventListener('push', event => {
  const what = news(event);
  const title = what.title || 'VetPal';
  event.waitUntil(
    self.registration.showNotification(title, {
      body: what.body || '',
      // The app's own mark. A raster icon on purpose: an SVG is not drawn by
      // every platform's notification tray, and this one is already shipped.
      icon: new URL('apple-touch-icon.png', self.registration.scope).href,
      badge: new URL('apple-touch-icon.png', self.registration.scope).href,
      // What the news is *about*, so that «booked», «moved» and «off» about one
      // appointment replace one another instead of stacking up — an owner must
      // never be left reading an hour that has since changed beside the new one.
      tag: what.tag || 'vetpal',
      renotify: !!what.tag,
      data: { url: what.url || self.registration.scope },
    }),
  );
});

self.addEventListener('notificationclick', event => {
  event.notification.close();
  const url = (event.notification.data && event.notification.data.url) || self.registration.scope;
  event.waitUntil(openIt(url));
});

/**
 * Bring the portal up at that page: a tab of this site that is already open is
 * reused and brought forward — an owner with the portal open in the background
 * should not be given a second copy of it — and otherwise one is opened.
 */
async function openIt(url) {
  const target = new URL(url, self.registration.scope);
  const open = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
  for (const client of open) {
    if (new URL(client.url).origin === target.origin) {
      await client.focus();
      if ('navigate' in client) {
        await client.navigate(target.href).catch(() => undefined);
      }
      return;
    }
  }
  if (self.clients.openWindow) {
    await self.clients.openWindow(target.href);
  }
}

// A new build's worker takes over at once rather than waiting for every tab of
// the old one to close: there is no cached state for the two to disagree about.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', event => event.waitUntil(self.clients.claim()));
