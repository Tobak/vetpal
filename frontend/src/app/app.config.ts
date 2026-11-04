import { provideHttpClient, withInterceptors, withXsrfConfiguration } from '@angular/common/http';
import { ApplicationConfig, provideBrowserGlobalErrorListeners, provideZoneChangeDetection } from '@angular/core';
import { UrlSerializer, provideRouter, withComponentInputBinding } from '@angular/router';

import { routes } from './app.routes';
import { apiInterceptor } from './core/http';
import { PortalHostUrlSerializer, portalHost } from './core/portal-host';

export const appConfig: ApplicationConfig = {
  providers: [
    provideBrowserGlobalErrorListeners(),
    provideZoneChangeDetection({ eventCoalescing: true }),
    provideRouter(routes, withComponentInputBinding()),
    // At the portal's own name (portal.vetpal.net) the portal is the whole
    // site, so its pages are read at the root while the route table keeps them
    // under /portal, as the clinics' name serves them: the addresses differ and
    // nothing else does (core/portal-host.ts). After provideRouter, which
    // provides Angular's own, and only at that name.
    ...(portalHost ? [{ provide: UrlSerializer, useClass: PortalHostUrlSerializer }] : []),
    provideHttpClient(
      withInterceptors([apiInterceptor]),
      // Laravel's CSRF cookie/header names; Angular sends the header on every change request.
      withXsrfConfiguration({ cookieName: 'XSRF-TOKEN', headerName: 'X-XSRF-TOKEN' }),
    ),
  ],
};
