import { HttpErrorResponse, HttpInterceptorFn } from '@angular/common/http';
import { inject } from '@angular/core';
import { Router } from '@angular/router';
import { catchError, finalize, throwError } from 'rxjs';
import { Auth, goToLogin, signedOutReason } from './auth';
import { I18n } from './i18n';
import { BACKGROUND, Loading } from './loading';
import { Maintenance } from './maintenance';

/**
 * Every API call: JSON, the UI language (so server messages match), the
 * loading screen while it runs (unless marked BACKGROUND), on 401
 * (session ended) back to the login page, and on 503 (an administrator closed
 * the site while the tab was open) to the maintenance page.
 *
 * A 401 carries **why** where the server knows why [285]: `reason` on the
 * body — «elsewhere», the account signed in on another device while the site
 * is set to one login each — and it travels to the login page as `?expired=`,
 * which is the one place a reader is in a position to read it. Anything else,
 * and a session that merely ran out, is the plain `?expired=1` it always was.
 */
export const apiInterceptor: HttpInterceptorFn = (req, next) => {
  const i18n = inject(I18n);
  const auth = inject(Auth);
  const router = inject(Router);
  const loading = inject(Loading);
  const maintenance = inject(Maintenance);
  const request = req.clone({
    setHeaders: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-Locale': i18n.lang() },
  });
  const foreground = !req.context.get(BACKGROUND);
  // The screen is the foreground's; the count is **every** request's [293] —
  // see `Loading.busy` for what the difference is for.
  loading.began();
  if (foreground) loading.start();
  return next(request).pipe(
    catchError((err: HttpErrorResponse) => {
      const quiet = req.url.endsWith('/api/user') || req.url.endsWith('/api/login');
      if ((err.status === 401 || err.status === 419) && !quiet && auth.user()) {
        auth.user.set(null);
        goToLogin({ return: router.url, expired: signedOutReason(err) ?? '1' });
      }
      // Maintenance was switched on under an open tab: the clinic API now answers 503.
      if (err.status === 503) {
        maintenance.set(true);
        router.navigateByUrl('/maintenance');
      }
      return throwError(() => err);
    }),
    finalize(() => {
      loading.ended();
      if (foreground) loading.stop();
    }),
  );
};
