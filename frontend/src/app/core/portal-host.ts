import { DefaultUrlSerializer, UrlTree } from '@angular/router';

/**
 * The owners' portal at a name of its own (portal.vetpal.net), as well as
 * below /portal on the clinics' name.
 *
 * The route table has one shape: the portal's pages live under `portal`
 * (app.routes.ts, portal/portal.routes.ts), which is what every link in
 * portal/ is written against. At the portal's own name the portal is the whole
 * site, so its pages are read at the root — portal.vetpal.net/settings, not
 * .../portal/settings — and what differs there is the **address** and nothing
 * else.
 *
 * So the one thing that differs is the URL serializer: the segment is put back
 * when an address is read and taken off when one is written, and the routes,
 * every routerLink, every guard and every `?return=` carry on in terms of
 * /portal. It can be neither a base href, which only ever *prefixes* an
 * address the router writes (the wrong direction: here the address is the
 * shorter of the two), nor Apache, which has no say in what the router reads
 * off the address bar — the vhost serves index.html for every path of this
 * name and leaves the reading of it to us.
 *
 * `parse` takes the short and the full form alike, which is what carries
 * everything written in terms of /portal over to the short address with no
 * second navigation: the router writes back whatever `serialize` gives it. So
 * the backend's own redirect after a sign-in (LoginController::portal lands on
 * /portal), the link in an owner's message (App\Support\AppUrl, built from
 * whichever name asked for it) and a bookmark of either form all open, and the
 * address then corrects itself.
 */

/** The segment the portal's pages live under in the route table. */
const PORTAL = 'portal';

/** Whether this page is served at the portal's own name, whose first label it is. */
export const portalHost = location.hostname.split('.')[0] === PORTAL;

/** An address as the route table has it: below `portal`, whichever name served the page. */
export function portalRoute(url: string): string {
  const [path, rest] = ends(url);
  const segments = path.split('/').filter(segment => segment !== '');

  return segments[0] === PORTAL ? url : `/${[PORTAL, ...segments].join('/')}${rest}`;
}

/** A page of the portal, relative to the app's base href — for a real page load. */
export function portalPage(page: string): string {
  return portalHost ? page : `${PORTAL}/${page}`;
}

/** The same address as the portal's own name shows it: without the segment. */
function portalAddress(url: string): string {
  const [path, rest] = ends(url);
  if (path !== `/${PORTAL}` && !path.startsWith(`/${PORTAL}/`)) {
    return url;
  }

  // "/portal" is the portal's own first page, which at this name is "/".
  return (path.slice(PORTAL.length + 1) || '/') + rest;
}

/** A URL's path, and the query and fragment neither of the two above touches. */
function ends(url: string): [string, string] {
  const at = url.search(/[?#]/);

  return at < 0 ? [url, ''] : [url.slice(0, at), url.slice(at)];
}

/**
 * Provided in place of Angular's own at the portal's own name (app.config.ts),
 * and nowhere else: off that name the app reads and writes its addresses
 * exactly as it always has.
 */
export class PortalHostUrlSerializer extends DefaultUrlSerializer {
  override parse(url: string): UrlTree {
    return super.parse(portalRoute(url));
  }

  override serialize(tree: UrlTree): string {
    return portalAddress(super.serialize(tree));
  }
}
