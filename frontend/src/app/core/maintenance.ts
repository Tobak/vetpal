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
 */
@Injectable({ providedIn: 'root' })
export class Maintenance {
  private api = inject(Api);
  /** Undefined until asked; the page is never held up by a second request. */
  readonly on = signal<boolean | undefined>(undefined);
  private asked: Promise<boolean> | null = null;

  async check(): Promise<boolean> {
    this.asked ??= this.api
      .get<{ maintenance: boolean }>('status')
      // Unreachable or broken: let people through rather than lock them out of a working site.
      .then(r => !!r.maintenance, () => false)
      .then(on => {
        this.on.set(on);
        return on;
      });

    return this.asked;
  }

  /** After an administrator switches it, so the guard doesn't use a stale answer. */
  set(on: boolean): void {
    this.asked = Promise.resolve(on);
    this.on.set(on);
  }
}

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
