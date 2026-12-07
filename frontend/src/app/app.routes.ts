import { Routes } from '@angular/router';
import { adminGuard, authGuard, clinicGuard } from './core/auth';
import { maintenanceGuard, registrationGuard } from './core/maintenance';
import { stoppedGuard, whileStoppedGuard } from './core/stopped';
import { metaResolver } from './core/meta';
import { unsavedGuard } from './core/unsaved';
import { DashboardPage } from './pages/dashboard-page';
import { ListPage } from './pages/list-page';
import { LoginPage } from './pages/login-page';
import { RegisterPage } from './pages/register-page';

/**
 * The record card, lazy: it is the app's largest page and brings the bill, the
 * prescription, the ward sheet and the QR library with it — eager, they put the
 * initial bundle over its 1 MB budget. Both card routes share the one chunk.
 */
const editPage = () => import('./pages/edit-page').then(m => m.EditPage);

export const routes: Routes = [
  { path: 'login', component: LoginPage, title: 'VetPal' },
  // Always reachable: it is what maintenanceGuard sends everyone else to.
  { path: 'maintenance', loadComponent: () => import('./pages/maintenance-page').then(m => m.MaintenancePage), title: 'VetPal' },
  // Where a clinic that has stopped working is held — paused, or its cancelled
  // subscription run out (core/stopped.ts). Signed in — it is its own account
  // it is looking at — but outside the shell below, so it waits for no table
  // definitions it isn't allowed to read, and drawn bare: a menu whose every
  // entry came straight back here would be a door painted on a wall.
  {
    path: 'stopped', canActivate: [maintenanceGuard, authGuard, whileStoppedGuard], data: { bare: true },
    loadComponent: () => import('./pages/stopped-page').then(m => m.StoppedPage), title: 'VetPal',
  },
  // Public sign-up: a new clinic of its own, only while an administrator has it
  // open (/admin/system); closed, the guard sends the reader to the login form
  // and POST /api/register is a 404.
  {
    path: 'sign-up', canActivate: [registrationGuard],
    loadComponent: () => import('./pages/sign-up-page').then(m => m.SignUpPage), title: 'VetPal',
  },
  // The public contact form (for the landing page; no account).
  { path: 'contact', loadComponent: () => import('./pages/contact-page').then(m => m.ContactPage), title: 'VetPal' },
  // The terms of use, linked from the footer at the foot of the dashboard.
  // Public like the contact form, and for the same kind of reason: terms are
  // what somebody is asked to agree to, so they have to be readable without
  // an account. A reader who has one still sees them inside the app's frame
  // (app.ts's rail() asks who is signed in, not where the route sits).
  { path: 'terms', loadComponent: () => import('./pages/terms-page').then(m => m.TermsPage), title: 'VetPal' },
  // The frequently asked questions, from the footer and the guide: public like
  // the terms, since what a practice asks before it has an account (what it
  // costs, whose the records are) is what most needs answering.
  { path: 'faq', loadComponent: () => import('./pages/faq-page').then(m => m.FaqPage), title: 'VetPal' },
  // An animal's owner confirming their email address, out of the message their
  // vet sent them: public, since they have no account here, and the token in the
  // address is the whole of it.
  { path: 'confirm-email/:token', loadComponent: () => import('./pages/confirm-email-page').then(m => m.ConfirmEmailPage), title: 'VetPal' },
  // The owners' portal: an animal's owner reading their own pets' records, at
  // every clinic that lists their email address. Outside the guarded shell
  // below, because its reader is in no clinic and has none of the table
  // definitions; its own session, its own top, and lazy, so none of it is in
  // the bundle a clinic loads.
  { path: 'portal', loadChildren: () => import('./portal/portal.routes').then(m => m.PORTAL_ROUTES) },
  // Someone a clinic has asked to work in it, out of the message it sent them:
  // public, since the account is what the link is for, and the token is the
  // whole of it. They are signed in once they have filled the form in.
  { path: 'join/:token', loadComponent: () => import('./pages/join-page').then(m => m.JoinPage), title: 'VetPal' },
  // A phone lent to a desktop as its scanner [455], out of the QR code the
  // desktop shows: public, because the phone signs in to nothing — with «one
  // login per account» a phone signed in would put the desktop out — and the
  // token is the whole of it. Bare: the phone is a scanner, not a screen of the app.
  { path: 'phone-scan/:token', data: { bare: true }, loadComponent: () => import('./pages/phone-scan-page').then(m => m.PhoneScanPage), title: 'VetPal' },
  // A forgotten password, from the login page: public, whoever is here being
  // unable to sign in. The second is the page the emailed link opens, and the
  // token in the address is the whole of it (App\Services\PasswordResetService).
  { path: 'forgot-password', loadComponent: () => import('./pages/forgot-password-page').then(m => m.ForgotPasswordPage), title: 'VetPal' },
  { path: 'reset-password/:token', loadComponent: () => import('./pages/reset-password-page').then(m => m.ResetPasswordPage), title: 'VetPal' },
  {
    // Everything else needs a signed-in user and the table definitions.
    path: '',
    // stoppedGuard after authGuard: it reads the plan and the subscription off
    // the signed-in user.
    canActivate: [maintenanceGuard, authGuard, stoppedGuard],
    resolve: { meta: metaResolver },
    runGuardsAndResolvers: 'always',
    children: [
      { path: '', component: DashboardPage, canActivate: [clinicGuard], title: 'VetPal' },
      // Administrators: the accounts, one page per account, the messages and
      // the site itself. A section of its own (pages/admin/), lazy as one chunk,
      // so none of it is in the bundle a clinic downloads.
      { path: 'admin', canActivate: [adminGuard], loadChildren: () => import('./pages/admin/admin.routes').then(m => m.ADMIN_ROUTES) },
      { path: 'support', loadComponent: () => import('./pages/support-page').then(m => m.SupportPage), title: 'VetPal' },
      // The forum every account of the site shares [334]: boards, posts, one
      // level of replies and a vote on each idea. One lazy chunk, and inside
      // this group on purpose — signed in is its whole door, and it is the
      // one page here an administrator and a clinic both write on.
      { path: 'forum', loadChildren: () => import('./pages/forum/forum.routes').then(m => m.FORUM_ROUTES) },
      { path: 'calendar', loadComponent: () => import('./pages/calendar-page').then(m => m.CalendarPage), title: 'VetPal' },
      { path: 'stock/register', component: RegisterPage, title: 'VetPal' },
      // The books' two reports: big pages with a chart, opened now and then.
      { path: 'accounting/report', loadComponent: () => import('./pages/accounting-page').then(m => m.AccountingPage), title: 'VetPal' },
      { path: 'accounting/debtors', loadComponent: () => import('./pages/debtors-page').then(m => m.DebtorsPage), title: 'VetPal' },
      // Import from other software (loaded only when opened).
      { path: 'import', loadComponent: () => import('./pages/import-page').then(m => m.ImportPage), title: 'VetPal' },
      { path: 'profile', loadComponent: () => import('./pages/profile-page').then(m => m.ProfilePage), title: 'VetPal' },
      // The owners' portal on a poster, with the code that opens it.
      { path: 'portal-poster', loadComponent: () => import('./pages/portal-poster-page').then(m => m.PortalPosterPage), title: 'VetPal' },
      // A cage's printed code [449]: the cards themselves, and where scanning one lands.
      { path: 'cage-cards', loadComponent: () => import('./pages/cage-cards-page').then(m => m.CageCardsPage), title: 'VetPal' },
      { path: 'cage/:id', loadComponent: () => import('./pages/cage-scan-page').then(m => m.CageScanPage), title: 'VetPal' },
      // Paying for a package of SMS. Signed in and guarded like everything else
      // — it is the clinic's own money — but drawn bare (data.bare, read by
      // app.ts): it stands in for the card gateway the clinic is sent to, so the
      // app's navbar and bars are left off it.
      { path: 'pay/:token', data: { bare: true }, loadComponent: () => import('./pages/pay-page').then(m => m.PayPage), title: 'VetPal' },
      { path: 'how-to', loadComponent: () => import('./pages/how-to-page').then(m => m.HowToPage), title: 'VetPal' },
      // The prescription as it is handed over: one sheet, laid out for paper.
      // A page of its own and not the record's card — the card is a form the
      // clinic types into, this is the document the law describes — and loaded
      // only when one is printed.
      { path: 'prescriptions/:id', loadComponent: () => import('./pages/prescription-page').then(m => m.PrescriptionPage), title: 'VetPal' },
      // The other two sheets, each a document and not a form (§4 in
      // `skills/ui.md`) and lazy for the same reason: what an owner signs —
      // the GDPR information and consent, and the consents to treatment, to
      // anaesthesia and to euthanasia, which sheet being in the address — and
      // an animal's clinical history as it is handed to an owner or to the
      // colleague it is referred to. Neither stores anything.
      { path: 'statements/:id', loadComponent: () => import('./pages/statements-page').then(m => m.StatementsPage), title: 'VetPal' },
      { path: 'history/:id', loadComponent: () => import('./pages/history-page').then(m => m.HistoryPage), title: 'VetPal' },
      // And one hospitalization read whole — the stay, its monitoring sheet
      // drawn as diagrams and said in numbers. It was the fourth of the sheets
      // above and is an ordinary **page** since [275], built like the books'
      // two reports: a card is where a clinic works (the stay's card is a form
      // with the sheet's own writing row under it) and this is the stay read
      // in one go, printed from the page itself. Lazy for the reason the
      // sheets are: the chart is in nobody's bundle until a stay is opened.
      { path: 'hospitalizations/:id', loadComponent: () => import('./pages/hospital-report-page').then(m => m.HospitalReportPage), title: 'VetPal' },
      // Loaded only when opened: the DICOM parser and decoders stay out of the main bundle.
      { path: 'viewer', loadComponent: () => import('./pages/dicom-viewer-page').then(m => m.DicomViewerPage), title: 'VetPal' },
      { path: 'records/:table', component: ListPage, title: 'VetPal' },
      // A card that has been typed into asks before it is left (core/unsaved.ts).
      { path: 'records/:table/new', loadComponent: editPage, canDeactivate: [unsavedGuard], title: 'VetPal' },
      { path: 'records/:table/:id', loadComponent: editPage, canDeactivate: [unsavedGuard], title: 'VetPal' },
    ],
  },
  { path: '**', redirectTo: '' },
];
