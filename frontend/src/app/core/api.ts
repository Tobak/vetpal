import { HttpClient, HttpContext, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable, firstValueFrom, takeUntil } from 'rxjs';
import { BACKGROUND } from './loading';

/**
 * Where the Laravel backend is served, below the app's own base href, so one
 * build of the code serves both layouts: under "/vetpal/" (XAMPP) and at "/"
 * (vetpal.net, the live site) — see package.json's build:root. In development
 * the base href is "/" and ng serve proxies that path to `php artisan serve`
 * (see proxy.conf.json). Being same-origin is what lets Sanctum's cookie login
 * and CSRF protection work.
 */
const base = new URL(document.baseURI).pathname;

export const BACKEND = `${base.replace(/\/+$/, '')}/backend/public`;

export type Params = Record<string, string | number | undefined | null>;

/** Thin promise-based wrapper around the backend's JSON API. */
@Injectable({ providedIn: 'root' })
export class Api {
  private http = inject(HttpClient);

  /** With `background`, the request doesn't show the loading screen (prefetching, "load more"). */
  get<T>(path: string, params: Params = {}, background = false): Promise<T> {
    return firstValueFrom(this.http.get<T>(`${BACKEND}/api/${path}`, {
      params: toParams(params),
      context: new HttpContext().set(BACKGROUND, background),
    }));
  }

  /**
   * With `cancel`, the request is dropped as soon as that fires and the
   * promise rejects — so a long upload can be stopped part way. With
   * `background` it doesn't show the loading screen (an upload has a progress
   * bar of its own).
   */
  post<T>(path: string, body: unknown = {}, cancel?: Observable<unknown>, background = false): Promise<T> {
    const request = this.http.post<T>(`${BACKEND}/api/${path}`, body,
      { context: new HttpContext().set(BACKGROUND, background) });

    return firstValueFrom(cancel ? request.pipe(takeUntil(cancel)) : request);
  }

  put<T>(path: string, body: unknown): Promise<T> {
    return firstValueFrom(this.http.put<T>(`${BACKEND}/api/${path}`, body));
  }

  patch<T>(path: string, body: unknown): Promise<T> {
    return firstValueFrom(this.http.patch<T>(`${BACKEND}/api/${path}`, body));
  }

  /**
   * `params` carry what goes with the delete (notify=sms,email: telling the
   * owner it is off). With `background` it doesn't show the loading screen.
   */
  delete<T>(path: string, params: Params = {}, background = false): Promise<T> {
    return firstValueFrom(this.http.delete<T>(`${BACKEND}/api/${path}`,
      { params: toParams(params), context: new HttpContext().set(BACKGROUND, background) }));
  }

  /** Sets the XSRF-TOKEN cookie that Angular echoes back on every change request. */
  csrfCookie(): Promise<unknown> {
    return firstValueFrom(this.http.get(`${BACKEND}/sanctum/csrf-cookie`));
  }

  /**
   * The token the login form posts in a hidden field (see LoginController). A web
   * route, not /api: the session it belongs to is always started there.
   */
  loginToken(): Promise<{ token: string }> {
    return firstValueFrom(this.http.get<{ token: string }>(`${BACKEND}/csrf-token`,
      { context: new HttpContext().set(BACKGROUND, true) }));
  }
}

function toParams(params: Params): HttpParams {
  let p = new HttpParams();
  for (const [k, v] of Object.entries(params)) {
    if (v !== undefined && v !== null && v !== '') {
      p = p.set(k, String(v));
    }
  }
  return p;
}

/** The user-facing message of a failed API call (validation errors first). */
export function apiStatus(err: unknown): number | undefined {
  return (err as { status?: number } | null)?.status;
}

export function apiErrors(err: unknown): string[] {
  const e = err as { status?: number; error?: { errors?: unknown; message?: string } };
  const errors = e?.error?.errors;
  if (Array.isArray(errors)) {
    return errors.map(String);
  }
  if (errors && typeof errors === 'object') {
    return Object.values(errors as Record<string, string[]>).flat().map(String); // Laravel field => messages
  }
  if (e?.error?.message) {
    return [e.error.message];
  }
  return [e?.status === 0 ? 'Could not reach the server.' : 'A database error occurred. Please try again.'];
}
