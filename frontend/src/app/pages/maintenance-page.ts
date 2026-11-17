import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { RouterLink } from '@angular/router';
import { I18n } from '../core/i18n';

/**
 * /maintenance — shown while an administrator has the site closed
 * (core/maintenance.ts). Everyone but an administrator lands here, signed in
 * or not; the sign-in link stays so an administrator can get in and switch
 * maintenance off again.
 */
@Component({
  selector: 'app-maintenance-page',
  imports: [RouterLink],
  template: `
    <div class="login-box card card-body text-center">
      <h1 class="h4 mb-3"><img class="logo" src="favicon.svg?v=3" alt="" width="32" height="32">VetPal</h1>
      <p class="h6 mb-2">{{ i18n.t('VetPal is being maintained right now.') }}</p>
      <p class="muted mb-0">{{ i18n.t('The clinic is closed for a short while. Your data is safe; please try again shortly.') }}</p>
      <p class="text-center small mt-3 mb-0"><a routerLink="/login">{{ i18n.t('Sign in') }}</a></p>
    </div>
  `,
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class MaintenancePage {
  protected i18n = inject(I18n);
}
