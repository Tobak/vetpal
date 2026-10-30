import { Component, HostListener, inject, signal } from '@angular/core';
import { Api, apiErrors } from '../core/api';
import { Auth } from '../core/auth';
import { offerToSavePassword } from '../core/credentials';
import { Dialog } from '../core/dialog';
import { I18n, LANGS, Lang } from '../core/i18n';
import { Bill, BillTable, money } from '../shared/bill-table';
import { Icon } from '../shared/icons';
import { fileSize, gigabytes } from '../shared/sizes';

/** How full the clinic is, and the room it may add to its plan by itself. */
interface Storage {
  used: number; limit: number; percent: number; warn: boolean; full: boolean;
  /** GB: what the plan comes with, and the range the clinic may choose. */
  plan_gb: number; min_gb: number; max_gb: number;
  /** Room is added in blocks of this many GB, at this price a month — not charged yet. */
  block_gb: number; block_price_eur: number; blocks: number;
  /** What the plan itself costs a month, so the clinic sees its total (plans.txt). */
  plan_price_eur: number;
}

/** One of the packages of SMS we sell (plans.txt), as the server offers them. */
interface SmsPackage { sms: number; price_eur: number }

/**
 * The clinic's SMS: how many it has left to send, and what a package costs.
 * How many it has sent is not here — only we see that.
 */
interface Sms { left: number; packages: SmsPackage[] }

/** Someone who can sign in to this clinic: its owner, or a colleague invited into it. */
interface Person { id: number; name: string; email: string; is_owner: boolean; joined_at: string }

/** An address asked to join, still waiting for an answer. */
interface Invitation { id: number; email: string; sent_at: string; expired: boolean }

/** What a section of the page says after saving: done, or what went wrong. */
interface Outcome { ok?: string; errors?: string[] }

/**
 * /profile — the signed-in user's settings: name and email (a new email
 * needs the current password), password (other devices are signed out),
 * the language, which the account keeps for every device, the room its
 * files may take — the slider adds blocks on top of what the plan comes with
 * and never goes below it — and the SMS it has left to send, which it orders
 * in packages. Nothing is charged for the extra room or the SMS yet.
 */
@Component({
  selector: 'app-profile-page',
  imports: [Icon, BillTable],
  template: `
    <h1 class="h3">{{ i18n.t('Profile') }}</h1>
    <div class="profile">
      <!-- Name and email -->
      <form class="card card-body mb-3" (submit)="saveDetails($event, name.value)">
        <h2 class="h5">{{ i18n.t('Your details') }}</h2>
        @if (details().ok) { <div class="alert alert-success">{{ i18n.t(details().ok!) }}</div> }
        @for (e of details().errors ?? []; track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
        <div class="mb-3">
          <label class="form-label" for="profile-name">{{ i18n.t('Your name or the clinic’s') }}</label>
          <input #name class="form-control" id="profile-name" autocomplete="name" maxlength="100" required [value]="auth.user()?.name ?? ''">
        </div>
        <!-- Shown, never changed: it is what the account signs in with. -->
        <div class="mb-3">
          <label class="form-label" for="profile-email">Email</label>
          <input class="form-control" id="profile-email" type="email" autocomplete="username" readonly
                 [value]="auth.user()?.email ?? ''">
          <div class="form-text">{{ i18n.t('The email you sign in with can’t be changed here. Write to us and we will change it for you.') }}</div>
        </div>
        <div><button class="btn btn-primary" type="submit" [disabled]="busy() === 'details'">{{ i18n.t('Save') }}</button></div>
      </form>

      <!-- Password -->
      <form #passwordForm class="card card-body mb-3" (submit)="savePassword($event, current, next, again, passwordForm)">
        <h2 class="h5">{{ i18n.t('Password') }}</h2>
        @if (password().ok) { <div class="alert alert-success">{{ i18n.t(password().ok!) }}</div> }
        @for (e of password().errors ?? []; track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
        <!-- A hidden username so password managers know which account the new password is for. -->
        <input type="email" class="visually-hidden" autocomplete="username" tabindex="-1" aria-hidden="true" [value]="auth.user()?.email ?? ''">
        <div class="mb-3">
          <label class="form-label" for="profile-current">{{ i18n.t('Current password') }}</label>
          <!-- All three boxes are born type="password" (a plain attribute, never a
               binding): browsers offer to fill in and to save only what was a password
               box from the start. The eye button switches them to text, and back. -->
          <input #current class="form-control" id="profile-current" type="password"
                 autocomplete="current-password" autocapitalize="off" spellcheck="false" required>
        </div>
        <div class="mb-3">
          <label class="form-label" for="profile-new">{{ i18n.t('New password') }}</label>
          <div class="input-group">
            <input #next class="form-control" id="profile-new" type="password"
                   autocomplete="new-password" autocapitalize="off" spellcheck="false" minlength="10" maxlength="72" required>
            <button type="button" class="btn btn-outline-secondary password-toggle" aria-controls="profile-new"
                    [attr.aria-pressed]="showPasswords()"
                    [attr.aria-label]="showPasswords() ? i18n.t('Hide password') : i18n.t('Show password')"
                    [title]="showPasswords() ? i18n.t('Hide password') : i18n.t('Show password')"
                    (mousedown)="$event.preventDefault()" (click)="showAsText(!showPasswords(), current, next, again)">
              <app-icon [name]="showPasswords() ? 'eye-off' : 'eye'" />
            </button>
          </div>
          <div class="form-text">{{ i18n.t('At least 10 characters, with upper and lower case and a number') }}</div>
        </div>
        <div class="mb-3">
          <label class="form-label" for="profile-again">{{ i18n.t('Password again') }}</label>
          <input #again class="form-control" id="profile-again" type="password"
                 autocomplete="new-password" autocapitalize="off" spellcheck="false" minlength="10" maxlength="72" required>
        </div>
        <p class="form-text mt-0">{{ i18n.t('Changing it signs you out on every other device.') }}</p>
        <div><button class="btn btn-primary" type="submit" [disabled]="busy() === 'password'">{{ i18n.t('Change password') }}</button></div>
      </form>

      <!-- Language -->
      <div class="card card-body mb-3">
        <h2 class="h5">{{ i18n.t('Language') }}</h2>
        @for (e of language().errors ?? []; track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
        <label class="form-label" for="profile-language">{{ i18n.t('VetPal opens in this language on any device you sign in on.') }}</label>
        <select class="form-select profile-language" id="profile-language" (change)="saveLanguage($any($event.target).value)">
          @for (l of langs; track l.code) {
            <option [value]="l.code" [selected]="l.code === i18n.lang()">{{ l.name }}</option>
          }
        </select>
      </div>

      <!-- Who can sign in to this clinic. The owner's alone: a colleague invited
           into a clinic can't hand out access to it (EnsureClinicOwner on the server). -->
      @if (owner()) {
        <div class="card card-body mb-3" id="people">
          <h2 class="h5">{{ i18n.t('People') }}</h2>
          <p class="muted">{{ i18n.t('Everyone who can sign in to this clinic. They see all of its records; only you can change the plan, the space and the SMS.') }}</p>
          @if (peopleSaved().ok) { <div class="alert alert-success">{{ i18n.t(peopleSaved().ok!) }}</div> }
          @for (e of peopleSaved().errors ?? []; track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }

          @if (people(); as list) {
            <ul class="people-list">
              @for (p of list; track p.id) {
                <li>
                  <span class="people-who">
                    <strong>{{ p.name }}</strong>
                    <span class="muted">{{ p.email }}</span>
                  </span>
                  @if (p.is_owner) {
                    <span class="tag">{{ i18n.t('Owner') }}</span>
                  } @else {
                    <button type="button" class="btn btn-sm btn-outline-danger" [disabled]="busy() === 'people'"
                            (click)="removePerson(p)">{{ i18n.t('Remove') }}</button>
                  }
                </li>
              }
              @for (inv of invitations(); track inv.id) {
                <li>
                  <span class="people-who">
                    <strong>{{ inv.email }}</strong>
                    <span class="muted">
                      {{ inv.expired ? i18n.t('The invitation has run out') : i18n.t('Invited, waiting for an answer') }}
                    </span>
                  </span>
                  <span class="d-flex gap-1">
                    <button type="button" class="btn btn-sm btn-outline-secondary" [disabled]="busy() === 'people'"
                            (click)="resend(inv)">{{ i18n.t('Send again') }}</button>
                    <button type="button" class="btn btn-sm btn-outline-danger" [disabled]="busy() === 'people'"
                            (click)="cancelInvitation(inv)">{{ i18n.t('Take back') }}</button>
                  </span>
                </li>
              }
            </ul>
          } @else {
            <p class="muted mb-0">{{ i18n.t('Loading…') }}</p>
          }

          <form class="people-invite" (submit)="invite($event, invited)">
            <label class="form-label" for="profile-invite">{{ i18n.t('Ask someone to join this clinic') }}</label>
            <div class="input-group">
              <input #invited class="form-control" id="profile-invite" type="email" name="email"
                     autocomplete="off" maxlength="255" placeholder="colleague@example.com" required>
              <button class="btn btn-primary" type="submit" [disabled]="busy() === 'people'">
                {{ busy() === 'people' ? i18n.t('Sending…') : i18n.t('Send invitation') }}
              </button>
            </div>
            <div class="form-text">{{ i18n.t('They get a one-time link, good for 7 days, and choose their own password.') }}</div>
          </form>
        </div>
      }

      <!-- File space: added in blocks on top of the plan, never below it. Nothing is charged yet. -->
      @if (owner() && storage(); as s) {
        <div class="card card-body mb-3" id="space">
          <h2 class="h5">{{ i18n.t('Space') }}</h2>
          @if (space().ok) { <div class="alert alert-success">{{ i18n.t(space().ok!) }}</div> }
          @for (e of space().errors ?? []; track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }

          <p class="mb-2">{{ i18n.t('Your files take %s of %s.', size(s.used), size(s.limit)) }}</p>
          <div class="progress mb-3" style="height: .5rem" role="progressbar" [attr.aria-valuenow]="s.percent"
               aria-valuemin="0" aria-valuemax="100" [attr.aria-label]="i18n.t('Space')">
            <div class="progress-bar" [class.bg-warning]="s.warn && !s.full" [class.bg-danger]="s.full"
                 [style.width.%]="s.percent"></div>
          </div>

          <label class="form-label" for="profile-space">{{ i18n.t('Room for your files') }}</label>
          <!-- Taking space on is ours to undo, not the clinic's: said once the
               slider is dragged into a sale, and asked again before it is saved. -->
          @if (changed(s) && takingOn(s)) {
            <div class="alert alert-warning py-2 mb-2">{{ i18n.t('Space you take on can’t be given up here. Write to us and we will take it off for you.') }}</div>
          } @else if (s.blocks > 0) {
            <div class="form-text mt-0">{{ i18n.t('Space you have already taken on stays with you — write to us to give it up.') }}</div>
          }
          <input class="form-range" id="profile-space" type="range" [min]="s.min_gb" [max]="s.max_gb" [step]="s.block_gb"
                 [value]="chosenGb(s)" [disabled]="busy() === 'space'"
                 (input)="chosen.set(+$any($event.target).value)">
          <div class="d-flex justify-content-between small muted">
            <span>{{ s.min_gb }} GB</span>
            <span>{{ s.max_gb }} GB</span>
          </div>

          <p class="mt-3 mb-1"><strong>{{ chosenGb(s) }} GB</strong></p>

          <!-- All three follow the slider, so what a drag would cost is plain before saving. -->
          <div class="space-rates mb-2">
            <div><span>{{ i18n.t('Plan') }}</span><span>€{{ s.plan_price_eur }}</span></div>
            <div>
              <span>{{ i18n.t('Extra space') }}
                @if (extraBlocks(s) > 0) {
                  <small class="muted">{{ i18n.t('%d GB on top of your plan’s %d GB.', extraBlocks(s) * s.block_gb, s.plan_gb) }}</small>
                }
              </span>
              <span>€{{ extraBlocks(s) * s.block_price_eur }}</span>
            </div>
            <div class="total">
              <span>{{ i18n.t('Monthly rate') }}</span>
              <span>€{{ s.plan_price_eur + extraBlocks(s) * s.block_price_eur }}</span>
            </div>
          </div>
          <p class="muted small mb-2">
            {{ i18n.t('Prices without VAT.') }}
            @if (extraBlocks(s) > 0) {
              {{ i18n.t('Nothing is charged yet — we will get in touch first.') }}
            } @else {
              {{ i18n.t('The space your plan comes with. Drag the slider to ask for more.') }}
            }
          </p>
          <div>
            <button class="btn btn-primary" type="button" [disabled]="busy() === 'space' || !changed(s)"
                    (click)="saveSpace(s)">{{ i18n.t('Save') }}</button>
          </div>
        </div>
      }

      <!-- SMS to the owners: outside the plan, ordered in packages that never
           expire (plans.txt). The clinic is told how many it has left — never how
           many it has sent, which is ours to see. -->
      @if (owner() && sms(); as m) {
        <div class="card card-body mb-3" id="sms">
          <h2 class="h5">SMS</h2>
          @if (smsSaved().ok) { <div class="alert alert-success">{{ i18n.t(smsSaved().ok!) }}</div> }
          @for (e of smsSaved().errors ?? []; track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }

          <p class="mb-1"><strong>{{ i18n.t('You have %d SMS left to send.', m.left) }}</strong></p>
          <p class="muted small mb-2">{{ i18n.t('SMS are not part of your plan. You pay only for the ones you order, and the ones you don’t send never expire.') }}</p>

          <div class="sms-packages mb-2">
            @for (p of m.packages; track p.sms) {
              <button type="button" class="btn btn-outline-primary" [disabled]="busy() === 'sms'" (click)="orderSms(p)">
                <span>{{ i18n.t('%d SMS', p.sms) }}</span>
                <strong>€{{ p.price_eur }}</strong>
                <small class="muted">{{ i18n.t('€%s each', perSms(p)) }}</small>
              </button>
            }
          </div>
          <p class="muted small mb-0">
            {{ i18n.t('Prices without VAT.') }} {{ i18n.t('Nothing is charged yet — we will get in touch first.') }}
          </p>
        </div>
      }

      <!-- What the charging periods come to: the one running as it is heading, and
           the ones before it over the page. A period is a month from the day a plan
           was entered; the space in it counts for as long as it was held. -->
      <!-- An account of ours is not charged, so it has no periods and no card. -->
      @if (owner() && bills(); as months) {
        @if (months.length || billsFailed().errors) {
        <div class="card card-body mb-3" id="bills">
          <h2 class="h5">{{ i18n.t('What you pay') }}</h2>
          @for (e of billsFailed().errors ?? []; track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
          @if (months.length) {
            <p class="mb-1">
              <strong class="bill-total">{{ money(months[0].total_eur) }}</strong>
              <span class="muted">{{ i18n.t('this period, if nothing changes') }}</span>
            </p>
            <p class="muted small mb-2">{{ i18n.t('Your charging period starts the day you enter a plan and lasts a month. The plan is charged whole, or for the days you used it when you change plan during the period; your space counts for as long as you have it, and SMS in the period you order them.') }}</p>
            <div>
              <a href="#bills" (click)="$event.preventDefault(); showBills.set(true)">{{ i18n.t('See every period') }} →</a>
            </div>
          }
        </div>
        }
      }
    </div>

    <!-- Every month, over the page. Esc or a click outside closes. -->
    @if (showBills()) {
      <div class="dialog-backdrop" (click)="showBills.set(false)">
        <div class="bill-panel" role="dialog" aria-modal="true" aria-labelledby="bills-title" (click)="$event.stopPropagation()">
          <div class="bill-head">
            <h2 class="h5 mb-0" id="bills-title">{{ i18n.t('What you pay') }}</h2>
            <button type="button" class="btn-close" [attr.aria-label]="i18n.t('Close')" (click)="showBills.set(false)"></button>
          </div>
          <app-bill-table [months]="bills() ?? []" />
        </div>
      </div>
    }
  `,
})
export class ProfilePage {
  protected i18n = inject(I18n);
  protected auth = inject(Auth);
  protected readonly langs = LANGS;

  protected details = signal<Outcome>({});
  protected password = signal<Outcome>({});
  protected language = signal<Outcome>({});
  protected space = signal<Outcome>({});
  protected smsSaved = signal<Outcome>({});
  protected peopleSaved = signal<Outcome>({});
  protected busy = signal<'details' | 'password' | 'space' | 'sms' | 'people' | null>(null);

  private api = inject(Api);
  private dialog = inject(Dialog);
  protected storage = signal<Storage | null>(null);
  /** The GB the slider is on, while it differs from what is saved. */
  protected chosen = signal<number | null>(null);
  /** How many SMS are left, and the packages on offer. */
  protected sms = signal<Sms | null>(null);
  /** The months, newest first (null while they are on their way), and the panel over the page. */
  protected bills = signal<Bill[] | null>(null);
  protected billsFailed = signal<Outcome>({});
  protected showBills = signal(false);
  protected size = fileSize;
  protected gb = gigabytes;
  protected showPasswords = signal(false);

  /** Who can sign in to this clinic, and the addresses still being waited on (the owner's card only). */
  protected people = signal<Person[] | null>(null);
  protected invitations = signal<Invitation[]>([]);

  constructor() {
    void this.loadPeople();
    void this.loadStorage();
    void this.loadSms();
    void this.loadBills();
  }

  /** Whether this is the account the clinic belongs to: the money and its people are the owner's. */
  protected owner(): boolean {
    return this.auth.user()?.is_owner !== false;
  }

  private async loadPeople(): Promise<void> {
    if (!this.owner()) {
      return;
    }
    try {
      this.takePeople(await this.api.get<{ people: Person[]; invitations: Invitation[] }>('user/people'));
    } catch (e) {
      this.people.set([]);
      this.peopleSaved.set({ errors: apiErrors(e) });
    }
  }

  /** Every answer carries both lists back, so the card is never guessed at. */
  private takePeople(answer: { people: Person[]; invitations: Invitation[] }): void {
    this.people.set(answer.people);
    this.invitations.set(answer.invitations);
  }

  /** One request, with both lists and a message back; the card shows whichever came. */
  private async askPeople(work: () => Promise<{ message?: string; people: Person[]; invitations: Invitation[] }>): Promise<void> {
    this.busy.set('people');
    this.peopleSaved.set({});
    try {
      const answer = await work();
      this.takePeople(answer);
      this.peopleSaved.set({ ok: answer.message });
    } catch (e) {
      this.peopleSaved.set({ errors: apiErrors(e) });
    } finally {
      this.busy.set(null);
    }
  }

  protected async invite(event: Event, box: HTMLInputElement): Promise<void> {
    event.preventDefault();
    const email = box.value.trim();
    await this.askPeople(() => this.api.post('user/people', { email }));
    if (!this.peopleSaved().errors) {
      box.value = '';
    }
  }

  protected async resend(invitation: Invitation): Promise<void> {
    await this.askPeople(() => this.api.post(`user/invitations/${invitation.id}/resend`, {}));
  }

  protected async cancelInvitation(invitation: Invitation): Promise<void> {
    const ok = await this.dialog.confirm({
      title: this.i18n.t('Take back the invitation to %s?', invitation.email),
      message: this.i18n.t('The link already sent stops working. You can ask them again at any time.'),
      confirm: this.i18n.t('Take back'),
      danger: true,
    });
    if (ok) {
      await this.askPeople(() => this.api.delete(`user/invitations/${invitation.id}`));
    }
  }

  protected async removePerson(person: Person): Promise<void> {
    const ok = await this.dialog.confirm({
      title: this.i18n.t('Remove %s from this clinic?', person.name),
      message: this.i18n.t('They are signed out at once and can no longer see any of its records. Nothing of the clinic’s is deleted, and you can ask them again later.'),
      confirm: this.i18n.t('Remove'),
      danger: true,
    });
    if (ok) {
      await this.askPeople(() => this.api.delete(`user/people/${person.id}`));
    }
  }

  private async loadBills(): Promise<void> {
    if (!this.owner()) {
      return;
    }
    try {
      this.bills.set((await this.api.get<{ data: Bill[] }>('user/bills')).data);
    } catch (e) {
      this.bills.set([]);
      this.billsFailed.set({ errors: apiErrors(e) });
    }
  }

  @HostListener('document:keydown.escape')
  protected escape(): void {
    this.showBills.set(false);
  }

  /** The month's figure in the card's own line. */
  protected money(eur: number): string {
    return money(eur, this.i18n.lang());
  }

  private async loadSms(): Promise<void> {
    try {
      this.sms.set((await this.api.get<{ sms: Sms }>('user/sms')).sms);
    } catch (e) {
      this.smsSaved.set({ errors: apiErrors(e) });
    }
  }

  /** What one message in the package comes to, to three decimals (plans.txt's own figures). */
  protected perSms(p: SmsPackage): string {
    return (p.price_eur / p.sms).toFixed(3);
  }

  /**
   * Order a package. Asked once more first: SMS ordered are not the clinic's
   * to give back — only we can take them off — so the question says so while
   * there is still nothing to undo.
   */
  protected async orderSms(p: SmsPackage): Promise<void> {
    const ok = await this.dialog.confirm({
      title: this.i18n.t('Order %d SMS for €%d?', p.sms, p.price_eur),
      message: this.i18n.t('SMS you order can’t be given back here. Write to us and we will take them off for you.'),
      confirm: this.i18n.t('Order the SMS'),
    });
    if (!ok) {
      return;
    }
    this.busy.set('sms');
    this.smsSaved.set({});
    try {
      const saved = await this.api.post<{ message: string; sms: Sms }>('user/sms', { sms: p.sms });
      this.sms.set(saved.sms);
      this.smsSaved.set({ ok: saved.message });
    } catch (e) {
      this.smsSaved.set({ errors: apiErrors(e) });
    } finally {
      this.busy.set(null);
    }
  }

  private async loadStorage(): Promise<void> {
    try {
      this.storage.set((await this.api.get<{ storage: Storage }>('user/storage')).storage);
      // Arriving from an "Ask for more space" link: the card is the last on the
      // page and only in it once its numbers are here, so bring it into view
      // after Angular has drawn it.
      if (location.hash === '#space') {
        setTimeout(() => document.getElementById('space')?.scrollIntoView({ block: 'center' }));
      }
    } catch (e) {
      this.space.set({ errors: apiErrors(e) });
    }
  }

  /** The GB the slider shows: what is being dragged, else the space the clinic has. */
  protected chosenGb(s: Storage): number {
    return this.chosen() ?? this.gb(s.limit);
  }

  /**
   * Blocks asked for on top of the plan's own space — what would be charged,
   * counted from the plan as the server counts it (StorageService::blocksFor),
   * so the rate shown here is the rate saving would set.
   */
  protected extraBlocks(s: Storage): number {
    return Math.max(0, Math.ceil((this.chosenGb(s) - s.plan_gb) / s.block_gb));
  }

  /** Whether the slider is somewhere other than the space the clinic has. */
  protected changed(s: Storage): boolean {
    return this.chosenGb(s) !== this.gb(s.limit);
  }

  /** Whether saving would take on space the clinic isn't charged for yet. */
  protected takingOn(s: Storage): boolean {
    return this.extraBlocks(s) > s.blocks;
  }

  /**
   * Save the space the slider is on. Taking more space on is asked once more
   * first: the clinic can't give it up again by itself — only we can take it
   * off — so the question says so while there is still nothing to undo.
   */
  protected async saveSpace(s: Storage): Promise<void> {
    const gb = this.chosenGb(s);
    if (this.takingOn(s)) {
      const ok = await this.dialog.confirm({
        title: this.i18n.t('Take on %d GB for €%d a month?', gb, s.plan_price_eur + this.extraBlocks(s) * s.block_price_eur),
        message: this.i18n.t('Space you take on can’t be given up here. Write to us and we will take it off for you.'),
        confirm: this.i18n.t('Take on the space'),
      });
      if (!ok) {
        return;
      }
    }
    this.busy.set('space');
    this.space.set({});
    try {
      const saved = await this.api.put<{ message: string; storage: Storage }>('user/storage', { gb });
      this.storage.set(saved.storage);
      this.chosen.set(null);
      this.space.set({ ok: saved.message });
    } catch (e) {
      this.space.set({ errors: apiErrors(e) });
    } finally {
      this.busy.set(null);
    }
  }

  protected async saveDetails(event: Event, name: string): Promise<void> {
    event.preventDefault();
    this.busy.set('details');
    try {
      this.details.set({ ok: await this.auth.updateDetails(name) });
    } catch (e) {
      this.details.set({ errors: apiErrors(e) });
    } finally {
      this.busy.set(null);
    }
  }

  /** The eye button, and the submit putting it back: the boxes' own type, so they start out masked. */
  protected showAsText(show: boolean, ...inputs: HTMLInputElement[]): void {
    this.showPasswords.set(show);
    for (const input of inputs) input.type = show ? 'text' : 'password';
  }

  protected async savePassword(event: Event, currentBox: HTMLInputElement, nextBox: HTMLInputElement, againBox: HTMLInputElement,
    form: HTMLFormElement): Promise<void> {
    event.preventDefault();
    this.showAsText(false, currentBox, nextBox, againBox); // never leave a password readable on screen
    // Read while the boxes still hold them: the form is emptied once it goes through.
    const [current, next, again] = [currentBox.value, nextBox.value, againBox.value];
    if (next !== again) {
      this.password.set({ errors: ['The two passwords are not the same.'] });
      return;
    }
    this.busy.set('password');
    try {
      this.password.set({ ok: await this.auth.changePassword(current, next, again) });
      form.reset();
      await offerToSavePassword(this.auth.user()?.email ?? '', next, this.auth.user()?.name); // update what the browser saved
    } catch (e) {
      this.password.set({ errors: apiErrors(e) });
    } finally {
      this.busy.set(null);
    }
  }

  protected async saveLanguage(code: Lang): Promise<void> {
    this.i18n.lang.set(code); // straight away; the account keeps it for other devices
    try {
      await this.auth.saveLocale(code);
      this.language.set({});
    } catch (e) {
      this.language.set({ errors: apiErrors(e) });
    }
  }
}
