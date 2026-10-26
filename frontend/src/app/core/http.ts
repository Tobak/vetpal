import { HttpErrorResponse, HttpInterceptorFn } from '@angular/common/http';
import { inject } from '@angular/core';
import { Router } from '@angular/router';
import { catchError, finalize, throwError } from 'rxjs';
import { Auth } from './auth';
import { I18n } from './i18n';
import { BACKGROUND, Loading } from './loading';

/**
 * Every API call: JSON, the UI language (so server messages match), the
 * loading screen while it runs (unless marked BACKGROUND), and on 401
 * (session ended) back to the login page.
 */
export const apiInterceptor: HttpInterceptorFn = (req, next) => {
  const i18n = inject(I18n);
  const auth = inject(Auth);
  const router = inject(Router);
  const loading = inject(Loading);
  const request = req.clone({
    setHeaders: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-Locale': i18n.lang() },
  });
  const foreground = !req.context.get(BACKGROUND);
  if (foreground) loading.start();
  return next(request).pipe(
    catchError((err: HttpErrorResponse) => {
      const quiet = req.url.endsWith('/api/user') || req.url.endsWith('/api/login');
      if ((err.status === 401 || err.status === 419) && !quiet && auth.user()) {
        auth.user.set(null);
        router.navigate(['/login'], { queryParams: { return: router.url, expired: 1 } });
      }
      return throwError(() => err);
    }),
    finalize(() => {
      if (foreground) loading.stop();
    }),
  );
};
