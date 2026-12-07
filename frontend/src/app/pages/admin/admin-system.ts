import { Component, computed, inject, signal } from '@angular/core';
import { apiErrors } from '../../core/api';
import { Maintenance } from '../../core/maintenance';
import { AdminApi, ChannelDelivery } from './admin-api';

/**
 * /admin/system — the site itself rather than any one account.
 *
 * The two switches live here: they are what is about VetPal rather than about
 * any one clinic — maintenance, which sat on top of the accounts table because
 * there was nowhere else to put it, and **one login per account** [285], which
 * decides whether signing in somewhere ends the session before it — and a
 * third, **sign-up**, which opens /sign-up to anyone wanting a clinic account.
 *
 * And **what leaves** [354]: whether emails and SMS are sent at all, and to the
 * owners' own addresses and mobiles or to the one test address and number
 * `.env` names (App\Services\DeliveryService). `.env` says where test
 * messages go; these switches say whether they go there.
 *
 * The rest of the system picture — which disk the attachments are on, the table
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

    <div class="card card-body mb-3">
      <div class="form-check form-switch mb-0">
        <input class="form-check-input" type="checkbox" role="switch" id="single-session-switch"
               [checked]="single()" [disabled]="switchingSingle()"
               (change)="setSingleSession($any($event.target).checked)">
        <label class="form-check-label" for="single-session-switch">
          <strong>One login per account</strong>
          <span class="muted ms-2">
            {{ single() ? 'Signing in anywhere ends the session before it.' : 'An account may be signed in on several devices.' }}
          </span>
        </label>
      </div>
      <small class="muted mt-1">
        While it is on, each account works on one device at a time: the newest sign-in wins and the device
        signed in before is told why at its next request. Nobody is ever refused at the door, so a clinic can
        always get back in from wherever they are. Administrators are outside it, as they are outside
        maintenance, and so is an admin viewing an account (&ldquo;log in as&rdquo;). Switching it on puts
        nobody out by itself.
      </small>
    </div>

    <div class="card card-body mb-3">
      <div class="form-check form-switch mb-0">
        <input class="form-check-input" type="checkbox" role="switch" id="registration-switch"
               [checked]="registration()" [disabled]="switchingRegistration()"
               (change)="setRegistration($any($event.target).checked)">
        <label class="form-check-label" for="registration-switch">
          <strong>Clinic sign-up</strong>
          <span class="muted ms-2">
            {{ registration() ? 'Anyone can create a clinic account.' : 'Closed: accounts come by invitation or from here.' }}
          </span>
        </label>
      </div>
      <small class="muted mt-1">
        While it is on, the login page offers &ldquo;Create an account&rdquo; and <code>/sign-up</code> makes a new,
        empty clinic signed in straight away. Off, the page sends visitors to the login form and the API answers
        404. Switching it off touches no account already made, and colleagues invited into a clinic join either way.
      </small>
    </div>

    <!-- What leaves [354]: one block per channel, the same two switches in each. -->
    <div class="card card-body mb-3">
      <h2 class="h6">Messages</h2>
      @for (c of channels; track c.key) {
        @let d = delivery()[c.key];
        <div class="delivery-channel">
          <div class="form-check form-switch mb-1">
            <input class="form-check-input" type="checkbox" role="switch" [id]="'delivery-on-' + c.key"
                   [checked]="d.on" [disabled]="busy() === c.key" (change)="setDelivery(c.key, { on: $any($event.target).checked })">
            <label class="form-check-label" [for]="'delivery-on-' + c.key">
              <strong>Send {{ c.plural }}</strong>
              <span class="muted ms-2">{{ d.on ? 'On.' : 'Off — nothing leaves.' }}</span>
            </label>
          </div>
          <div class="delivery-to" role="radiogroup" [attr.aria-label]="'Where ' + c.plural + ' go'">
            <div class="form-check">
              <input class="form-check-input" type="radio" [name]="'delivery-to-' + c.key" [id]="'delivery-real-' + c.key"
                     [checked]="d.to === 'real'" [disabled]="busy() === c.key || !d.on" (change)="setDelivery(c.key, { to: 'real' })">
              <label class="form-check-label" [for]="'delivery-real-' + c.key">To the real {{ c.whose }}</label>
            </div>
            <div class="form-check">
              <input class="form-check-input" type="radio" [name]="'delivery-to-' + c.key" [id]="'delivery-test-' + c.key"
                     [checked]="d.to === 'test'" [disabled]="busy() === c.key || !d.on" (change)="setDelivery(c.key, { to: 'test' })">
              <label class="form-check-label" [for]="'delivery-test-' + c.key">
                All to the test {{ c.one }}
                @if (d.test_destination) { <code>{{ d.test_destination }}</code> }
                @else { <span class="muted">— none set (<code>{{ c.env }}</code> in .env)</span> }
              </label>
            </div>
          </div>
          @if (d.on && d.blocked) {
            <div class="alert alert-warning mb-0 mt-2">
              Nothing is sent: «test» is chosen but <code>{{ c.env }}</code> is empty in .env.
            </div>
          }
          @if (!d.chosen && d.on) {
            <small class="muted d-block mt-1">Not chosen yet: following .env (test while {{ c.env }} is set).</small>
          }
        </div>
      }
      <small class="muted mt-2">
        Every email of the app — owners' notices, password links, invitations — and every SMS passes through
        these. While a channel is off, or set to «test» with no test destination, the app goes on as if the
        message had gone (the row is marked, an SMS is counted) and only the server log says it did not.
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

  /** The two channels and how the card names their parts. */
  protected readonly channels = [
    { key: 'email' as const, plural: 'emails', whose: 'addresses', one: 'address', env: 'MAIL_TO_ADDRESS' },
    { key: 'sms' as const, plural: 'SMS', whose: 'mobiles', one: 'number', env: 'SMS_TO_NUMBER' },
  ];
  protected delivery = computed(() => this.admin.bootstrap().delivery);
  /** Which channel's switches are on their way to the server. */
  protected busy = signal<'email' | 'sms' | null>(null);

  protected switching = signal(false);
  protected switchingSingle = signal(false);
  protected switchingRegistration = signal(false);
  protected registration = computed(() => this.admin.bootstrap().registration);
  protected errors = signal<string[]>([]);
  /** One login per account: the panel's own copy, as every other constant of the bootstrap is. */
  protected single = computed(() => this.admin.bootstrap().single_session);
  /** The app's own answer, so the navbar's bar and this switch can never disagree. */
  protected on = computed(() => this.maintenance.on());

  /** One channel's switch or destination [354]; the card then draws what the server stored. */
  protected async setDelivery(channel: 'email' | 'sms', values: Partial<Pick<ChannelDelivery, 'on' | 'to'>>): Promise<void> {
    this.busy.set(channel);
    try {
      this.admin.setDelivery((await this.admin.delivery(channel, values)).delivery);
      this.errors.set([]);
    } catch (e) {
      this.errors.set(apiErrors(e));
      // The switch the reader moved goes back to what is stored.
      this.admin.setDelivery({ ...this.delivery() });
    } finally {
      this.busy.set(null);
    }
  }

  protected async setSingleSession(on: boolean): Promise<void> {
    this.switchingSingle.set(true);
    try {
      this.admin.setSingleSession((await this.admin.singleSession(on)).single_session);
      this.errors.set([]);
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.switchingSingle.set(false);
    }
  }

  protected async setRegistration(on: boolean): Promise<void> {
    this.switchingRegistration.set(true);
    try {
      const r = await this.admin.registration(on);
      this.admin.setRegistration(r.registration);
      this.maintenance.setRegistration(r.registration);
      this.errors.set([]);
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.switchingRegistration.set(false);
    }
  }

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
