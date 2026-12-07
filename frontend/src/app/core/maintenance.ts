import { Injectable, inject, signal } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { Api } from './api';
import { Auth } from './auth';

/**
 * Whether the site is closed for maintenance (an administrator sets it in the
 * administration pages). Asked of GET /status, which needs no login, so the
 * maintenance page can be shown to a visitor who never signs in. The answer is
 * kept for the life of the page: the guard runs on every route change and the
 * state only changes when an administrator switches it.
 *
 * The same answer says whether a new clinic may sign itself up — another of
 * the administrators' switches — so the login page's «Create an account» and
 * the /sign-up page cost no request of their own.
 */
@Injectable({ providedIn: 'root' })
export class Maintenance {
  private api = inject(Api);
  /** Undefined until asked; the page is never held up by a second request. */
  readonly on = signal<boolean | undefined>(undefined);
  /** Whether public sign-up is open; false until asked, and if the asking fails. */
  readonly registration = signal(false);
  private asked: Promise<boolean> | null = null;

  async check(): Promise<boolean> {
    // In the background: asked as a login screen opens, where the loading screen
    // would stand over a form that is already whole; a guard waiting on it is
    // under the start-up screen anyway, and it is asked once per page load.
    this.asked ??= this.api
      .get<{ maintenance: boolean; registration?: boolean }>('status', {}, true)
      .then(r => {
        this.registration.set(!!r.registration);
        return !!r.maintenance;
      // Unreachable or broken: let people through rather than lock them out of a working site.
      }, () => false)
      .then(on => {
        this.on.set(on);
        return on;
      });

    return this.asked;
  }

  /** After an administrator switches sign-up, so the login page says what is stored. */
  setRegistration(on: boolean): void {
    this.registration.set(on);
  }

  /** After an administrator switches it, so the guard doesn't use a stale answer. */
  set(on: boolean): void {
    this.asked = Promise.resolve(on);
    this.on.set(on);
  }
}

/**
 * /sign-up, only while an administrator has sign-up open; otherwise the login
 * form, which is the only door there is.
 */
export const registrationGuard: CanActivateFn = async () => {
  const maintenance = inject(Maintenance);
  const router = inject(Router); // before the await: see maintenanceGuard
  await maintenance.check();

  return maintenance.registration() ? true : router.createUrlTree(['/login']);
};

/**
 * The app's pages while the site is in maintenance: administrators carry on
 * (they have to, to switch it off again), everyone else gets the maintenance
 * page. Runs before authGuard, so a visitor who isn't signed in sees the page
 * instead of being sent to the login form.
 */
export const maintenanceGuard: CanActivateFn = async () => {
  const maintenance = inject(Maintenance);
  const auth = inject(Auth);
  // Taken before the await, and it has to be: inject() answers only while a
  // guard is running synchronously, so one called after an await is an NG0203
  // — and a thrown guard is a navigation that fails quietly instead of the
  // redirect it was written to be, which here is the whole of the feature.
  const router = inject(Router);
  if (!(await maintenance.check())) {
    return true;
  }
  // Only a signed-in administrator passes; check() is cached, so this costs nothing extra.
  const signedIn = await auth.check();

  return signedIn && auth.user()!.is_admin ? true : router.createUrlTree(['/maintenance']);
};
