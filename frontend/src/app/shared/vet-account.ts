import { Component, computed, effect, inject, input, output, signal, untracked } from '@angular/core';
import { Api, apiErrors } from '../core/api';
import { Auth } from '../core/auth';
import { Dialog } from '../core/dialog';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';

/**
 * What a vet's card says about signing in [441]
 * (GET /veterinarians/{id}/account, App\Services\ClinicUserService::vetAccount).
 */
export interface VetAccountState {
  state: 'linked' | 'no_email' | 'member' | 'taken' | 'invited' | 'expired' | 'none';
  /** Who signs in (linked) or already could (member). */
  name?: string;
  email?: string;
  is_owner?: boolean;
  /** When the invitation went ('Y-m-d H:i'). */
  sent_at?: string;
}

/**
 * On a vet's own card, for the account holder alone [441][442]: whether the
 * vet signs in to the clinic, and the buttons for it — invite the address on
 * the card (and take the invitation back), or link the login that already
 * uses it. Who signs in is the holder's to decide (EnsureClinicOwner), so a
 * colleague is told one thing only [443]: whether the vet has an active login
 * here — not whether they are signed in now — and, if not, to ask the holder.
 * Read again whenever the card is saved (`stored`: the address may have changed).
 */
@Component({
  selector: 'app-vet-account-card',
  template: `
    <!-- A colleague [443][446]: whether the vet has a login here, has been invited
         and not answered yet, or neither, and then whom to ask. -->
    @if (!owner() && standing(); as st) {
      <div class="card card-body mb-3">
        <h2 class="h6">{{ i18n.t('Signing in') }}</h2>
        <p class="muted mb-0">
          @switch (st) {
            @case ('account') { {{ i18n.t('This vet has an account in the clinic.') }} }
            @case ('invited') { {{ i18n.t('This vet has been invited to the clinic and has not answered yet.') }} }
            @default { {{ i18n.t('This vet has no account in the clinic. Ask the clinic’s account holder to invite them.') }} }
          }
        </p>
      </div>
    }
    @if (owner() && state(); as s) {
      <div class="card card-body mb-3">
        <h2 class="h6">{{ i18n.t('Signing in') }}</h2>
        <p class="muted mb-2">
          @switch (s.state) {
            @case ('linked') {
              {{ s.is_owner ? i18n.t('You sign in as this vet (%s).', s.email ?? '') : i18n.t('%s signs in as this vet.', s.name ?? '') }}
            }
            @case ('member') {
              {{ s.is_owner ? i18n.t('The address on this card is the one you sign in with.') : i18n.t('%s already signs in to the clinic with this address.', s.name ?? '') }}
            }
            @case ('no_email') { {{ i18n.t('Write the vet’s email address on the card to invite them to sign in.') }} }
            @case ('taken') { {{ i18n.t('%s already signs in to VetPal elsewhere, so it cannot be invited here.', s.email ?? '') }} }
            @case ('invited') { {{ i18n.t('Invited at %s on %s, waiting for an answer.', s.email ?? '', s.sent_at ?? '') }} }
            @case ('expired') { {{ i18n.t('The invitation to %s has run out.', s.email ?? '') }} }
            @default { {{ i18n.t('This vet does not sign in to the clinic. Invite them at %s to give them their own login.', s.email ?? '') }} }
          }
        </p>
        @switch (s.state) {
          @case ('none') {
            <div>
              <button type="button" class="btn btn-sm btn-primary" [disabled]="busy()" (click)="ask('invite')">{{ i18n.t('Send invitation') }}</button>
            </div>
          }
          @case ('member') {
            <div>
              <button type="button" class="btn btn-sm btn-primary" [disabled]="busy()" (click)="ask('link')">
                {{ s.is_owner ? i18n.t('I am this vet') : i18n.t('Link to %s’s login', s.name ?? '') }}
              </button>
            </div>
          }
        }
        @if (s.state === 'invited' || s.state === 'expired') {
          <div class="d-flex gap-2 flex-wrap">
            <button type="button" class="btn btn-sm btn-outline-secondary" [disabled]="busy()" (click)="ask('invite')">{{ i18n.t('Send again') }}</button>
            <button type="button" class="btn btn-sm btn-outline-danger" [disabled]="busy()" (click)="cancel(s)">{{ i18n.t('Cancel the invitation') }}</button>
          </div>
        }
      </div>
    }
  `,
})
export class VetAccountCard {
  readonly vetId = input.required<string>();
  /** What the card has saved: a change reads the state again. */
  readonly stored = input('');
  /** An invitation sent or taken back, or a login linked: the card's address may have been held or freed [454]. */
  readonly changed = output<void>();

  protected i18n = inject(I18n);
  private api = inject(Api);
  private auth = inject(Auth);
  private dialog = inject(Dialog);
  private flash = inject(Flash);

  protected state = signal<VetAccountState | null>(null);
  protected busy = signal(false);
  /** What a colleague is told [443][446]: an active login here, an invitation waiting, or neither; null until read. */
  protected standing = signal<'account' | 'invited' | 'none' | null>(null);
  /** The account holder: the only one with the whole card and its buttons. */
  protected owner = computed(() => this.auth.user()?.is_owner !== false);

  constructor() {
    effect(() => {
      const id = this.vetId();
      this.stored();
      // A colleague is asked only the one word; the whole state is the holder's (403 to them).
      const owner = this.owner();
      untracked(() => (owner ? this.load(id) : this.loadStanding(id)));
    });
  }

  private async loadStanding(id: string): Promise<void> {
    try {
      const r = await this.api.get<{ standing: 'account' | 'invited' | 'none' }>(`veterinarians/${encodeURIComponent(id)}/standing`, {}, true);
      if (this.vetId() === id) this.standing.set(r.standing);
    } catch {
      // As above: the card is right without the part.
    }
  }

  private async load(id: string): Promise<void> {
    try {
      const r = await this.api.get<VetAccountState>(`veterinarians/${encodeURIComponent(id)}/account`, {}, true);
      if (this.vetId() === id) this.state.set(r);
    } catch {
      // Nothing the reader asked for: the vet's card is still right without the part.
    }
  }

  protected async ask(action: 'invite' | 'link' | 'cancel'): Promise<void> {
    this.busy.set(true);
    try {
      const r = await this.api.post<VetAccountState & { message: string }>(
        `veterinarians/${encodeURIComponent(this.vetId())}/account/${action}`);
      const { message, ...state } = r;
      this.state.set(state);
      this.flash.next(message);
      this.changed.emit();
    } catch (e) {
      this.flash.next(apiErrors(e)[0], 'danger');
    } finally {
      this.busy.set(false);
    }
  }

  /** Asked first, in the People card's own words: the link already sent stops working. */
  protected async cancel(s: VetAccountState): Promise<void> {
    const ok = await this.dialog.confirm({
      title: this.i18n.t('Take back the invitation to %s?', s.email ?? ''),
      message: this.i18n.t('The link already sent stops working. You can ask them again at any time.'),
      confirm: this.i18n.t('Take back'),
      danger: true,
    });
    if (ok) await this.ask('cancel');
  }
}
