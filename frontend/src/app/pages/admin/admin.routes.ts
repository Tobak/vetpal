import { Routes } from '@angular/router';
import { AdminShell } from './admin-shell';

/**
 * The administration section. Loaded as one lazy chunk by app.routes.ts, behind
 * adminGuard, so none of it is in the bundle a clinic downloads.
 *
 * Every page of it is a child of AdminShell, which draws the links and reads
 * the constants once. `/admin` itself is the accounts list for now; it becomes
 * the overview when there is one, and the redirect is the one line that moves.
 */
export const ADMIN_ROUTES: Routes = [
  {
    path: '',
    component: AdminShell,
    children: [
      { path: '', pathMatch: 'full', redirectTo: 'accounts' },
      { path: 'accounts', loadComponent: () => import('./admin-accounts').then(m => m.AdminAccounts), title: 'VetPal' },
      { path: 'accounts/:id', loadComponent: () => import('./admin-account').then(m => m.AdminAccount), title: 'VetPal' },
      { path: 'users', loadComponent: () => import('./admin-users').then(m => m.AdminUsers), title: 'VetPal' },
      { path: 'messages', loadComponent: () => import('./admin-messages').then(m => m.AdminMessages), title: 'VetPal' },
      { path: 'system', loadComponent: () => import('./admin-system').then(m => m.AdminSystem), title: 'VetPal' },
      { path: '**', redirectTo: 'accounts' },
    ],
  },
];
