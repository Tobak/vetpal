import { Routes } from '@angular/router';
import { maintenanceGuard } from '../core/maintenance';
import { portalGuard } from '../core/portal-auth';
import { PortalHome } from './portal-home';
import { PortalLoginPage } from './portal-login-page';
import { PortalPasswordPage } from './portal-password-page';
import { PortalPetPage } from './portal-pet-page';
import { PortalSettingsPage } from './portal-settings-page';
import { PortalShell } from './portal-shell';

/**
 * The owners' portal, below /portal: a world of its own beside the clinic's
 * app, with its own session (core/portal-auth.ts), its own top
 * (portal-shell.ts) and nothing of the clinic's menu — every entry of which
 * would be a door painted on a wall for a reader who is a client.
 *
 * Every route says `bare: true` of itself rather than leaving it to the
 * group: app.ts reads the **deepest** route's data, and Angular only passes
 * data down to a child whose own path is empty, so a page with parameters
 * (`pets/:clinic/:id`) would otherwise be drawn inside the clinic's navbar.
 *
 * The two public pages are outside the shell: there is nobody to draw a top
 * for until a password has been set.
 */
export const PORTAL_ROUTES: Routes = [
  { path: 'login', component: PortalLoginPage, data: { bare: true }, title: 'VetPal' },
  { path: 'password/:token', component: PortalPasswordPage, data: { bare: true }, title: 'VetPal' },
  {
    path: '',
    component: PortalShell,
    // maintenanceGuard first, as in the clinic's routes: while the site is being
    // maintained nobody but an administrator is let in, and an owner never is.
    canActivate: [maintenanceGuard, portalGuard],
    children: [
      { path: '', component: PortalHome, data: { bare: true }, title: 'VetPal' },
      { path: 'pets/:clinic/:id', component: PortalPetPage, data: { bare: true }, title: 'VetPal' },
      // The animal's history as the practice's own sheet, to print or to hand
      // to another vet: a page of its own, for the reason the clinic's is one
      // (§4 in `skills/ui.md`), and lazy — the sheet is read once in a while
      // and has no business in the bundle every reader downloads.
      {
        path: 'pets/:clinic/:id/history', data: { bare: true }, title: 'VetPal',
        loadComponent: () => import('./portal-history-page').then(m => m.PortalHistoryPage),
      },
      { path: 'settings', component: PortalSettingsPage, data: { bare: true }, title: 'VetPal' },
      // Ordering from the clinic, to collect and pay for there. Lazy: most
      // owners' clinics sell nothing here, and the page is opened from a button
      // on the first page or a push saying an order is ready.
      {
        path: 'shop', data: { bare: true }, title: 'VetPal',
        loadComponent: () => import('./portal-shop-page').then(m => m.PortalShopPage),
      },
      // How the portal is used, in the owner's words (core/portal-help.ts).
      // Lazy: read once in a while, and four languages of prose.
      {
        path: 'help', data: { bare: true }, title: 'VetPal',
        loadComponent: () => import('./portal-help-page').then(m => m.PortalHelpPage),
      },
      // The clinic's own DICOM viewer, reading a study the vet shared: the same
      // page, told by `portal` that the images come from the portal's API and
      // that closing it goes back into the portal. Lazy, as it is for a clinic —
      // the parser and the decoders stay out of both bundles until one is opened.
      {
        path: 'viewer', data: { bare: true, portal: true }, title: 'VetPal',
        loadComponent: () => import('../pages/dicom-viewer-page').then(m => m.DicomViewerPage),
      },
      { path: '**', redirectTo: '' },
    ],
  },
];
