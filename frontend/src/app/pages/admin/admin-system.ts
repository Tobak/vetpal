import { Component, computed, inject, signal } from '@angular/core';
import { apiErrors } from '../../core/api';
import { Maintenance } from '../../core/maintenance';
import { AdminApi } from './admin-api';

/**
 * /admin/system — the site itself rather than any one account.
 *
 * Maintenance lives here: it is the one switch that is about VetPal and not
 * about a clinic, and it sat on top of the accounts table because there was
 * nowhere else to put it.
 *
 * The rest of the system picture — which disk the attachments are on, whether
 * every outgoing message is still being redirected to one address, the table
 * sizes, the audit trail, the owners' portal accounts — is the next thing to
 * land here, and is read from GET /admin/system when it does.
 */
@Component({
  selector: 'app-admin-system',
  template: `
    @for (e of errors(); track $index) { <div class="alert alert-danger">{{ e }}</div> }

    <div class="card card-body mb-3">
      <div class="form-check form-switch mb-0">
        <input class="form-check-input" type="checkbox" role="switch" id="maintenance-switch"
               [checked]="on() === true" [disabled]="switching()"
               (change)="setMaintenance($any($event.target).checked)">
        <label class="form-check-label" for="maintenance-switch">
          <strong>Maintenance</strong>
          <span class="muted ms-2">
            {{ on() === true ? 'The site is closed to everyone but administrators.' : 'The site is open.' }}
          </span>
        </label>
      </div>
      <small class="muted mt-1">
        While it is on, every clinic and every owner in the portal gets a 503 and is held at the maintenance
        page. Administrators keep working — otherwise nobody could switch it off again. Signing in stays open,
        and a clinic that signs in lands on that page.
      </small>
    </div>

    <div class="card card-body">
      <h2 class="h6">What the panel knows so far</h2>
      <dl class="admin-facts mb-0">
        <dt>Plans</dt>
        <dd>
          @for (p of admin.bootstrap().plans; track p) {
            <span class="tag">{{ p }} · {{ admin.bootstrap().plan_storage_gb[p] ?? 0 }} GB ·
              €{{ admin.bootstrap().plan_price_eur[p] ?? 0 }}</span>
          }
        </dd>
        <dt>Extra space</dt>
        <dd>€{{ admin.bootstrap().block_price_eur }} a month per {{ admin.bootstrap().block_gb }} GB,
          up to {{ admin.bootstrap().self_serve_blocks }} blocks a clinic may add itself</dd>
        <dt>SMS packages</dt>
        <dd>
          @for (p of admin.bootstrap().sms_packages; track p.sms) {
            <span class="tag">{{ p.sms }} · €{{ p.price_eur }}</span>
          }
        </dd>
        <dt>Kept after an ending</dt>
        <dd>{{ admin.bootstrap().grace_days }} days, then <code>php artisan vetpal:purge-ended</code></dd>
      </dl>
    </div>
  `,
})
export class AdminSystem {
  protected admin = inject(AdminApi);
  private maintenance = inject(Maintenance);

  protected switching = signal(false);
  protected errors = signal<string[]>([]);
  /** The app's own answer, so the navbar's bar and this switch can never disagree. */
  protected on = computed(() => this.maintenance.on());

  protected async setMaintenance(on: boolean): Promise<void> {
    this.switching.set(true);
    try {
      const r = await this.admin.maintenance(on);
      this.maintenance.set(r.maintenance);
      this.admin.setMaintenance(r.maintenance);
      this.errors.set([]);
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.switching.set(false);
    }
  }
}
