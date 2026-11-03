import { inject } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { Auth, User } from './auth';

/**
 * The pages a clinic that has stopped working in VetPal may still open: its
 * own settings (where the plan, the bills and the way back are), the payment
 * page a purchase sends it to, writing to us, and the guide.
 *
 * The same list the server keeps, from the other end
 * (App\Http\Middleware\EnsureClinicOpen): everything else here answers 403, so
 * a page let through by mistake would draw itself empty and say nothing about
 * why. The first segment of the URL is what is compared — a page's query or
 * its `#` never changes what it is.
 */
const OPEN = ['profile', 'pay', 'support', 'how-to'];

/**
 * Whether the clinic has stopped: it cancelled its subscription and the period
 * it had paid for has run out. It is on the signed-in user's payload
 * (core/auth.ts), so this costs no request — and a cancellation that is still
 * pending is not stopping at all: the clinic works until the day.
 */
export function stopped(user: User | null | undefined): boolean {
  return !!user?.ended;
}

/**
 * Everything else goes to the page the clinic is held at. It runs after
 * authGuard, so who is signed in is already settled.
 *
 * An administrator is never held here — they have no clinic — and neither is
 * one viewing an account from the admin panel, so support can look inside a
 * stopped clinic without buying it a plan first. That is the server's rule too.
 */
export const stoppedGuard: CanActivateFn = (_route, state) => {
  const user = inject(Auth).user();
  if (!stopped(user) || user!.is_admin || user!.impersonator) {
    return true;
  }
  const first = state.url.replace(/^\/+/, '').split(/[/?#]/)[0];

  return OPEN.includes(first) ? true : inject(Router).createUrlTree(['/stopped']);
};

/**
 * That page itself: only for a clinic that has actually stopped. Anyone else —
 * a clinic at work that typed the address, an administrator — goes to their
 * own start page rather than reading that their subscription has stopped.
 */
export const whileStoppedGuard: CanActivateFn = () => {
  return stopped(inject(Auth).user()) ? true : inject(Router).createUrlTree(['/']);
};
