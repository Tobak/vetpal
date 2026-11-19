import { Routes } from '@angular/router';

/**
 * The forum [334]: three pages and one lazy chunk, loaded by `app.routes.ts`
 * inside the signed-in group — whoever is using the site is who is writing,
 * and nobody who is not signed in reads any of it.
 *
 *   /forum              the boards
 *   /forum/post/:id     a post and what was answered under it
 *   /forum/:board       the posts of a board
 *
 * `post/:id` stands before `:board`, the router taking the first that fits:
 * «post» is then never read as a board's name.
 *
 * Every page says `ownLoader` [336]: it draws its own spinner where the list
 * will be, so the app's loading screen is never drawn over the forum
 * (`app.ts`'s `ownLoader()`).
 */
const OWN_LOADER = { ownLoader: true };

export const FORUM_ROUTES: Routes = [
  { path: '', pathMatch: 'full', data: OWN_LOADER, loadComponent: () => import('./forum-page').then(m => m.ForumPage), title: 'VetPal' },
  { path: 'post/:id', data: OWN_LOADER, loadComponent: () => import('./forum-post-page').then(m => m.ForumPostPage), title: 'VetPal' },
  { path: ':board', data: OWN_LOADER, loadComponent: () => import('./forum-board-page').then(m => m.ForumBoardPage), title: 'VetPal' },
];
