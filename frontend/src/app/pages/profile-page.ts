import { Component, HostListener, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { Auth } from '../core/auth';
import { offerToSavePassword } from '../core/credentials';
import { Dialog } from '../core/dialog';
import { glideToTop } from '../core/fold';
import { I18n, LANGS, Lang } from '../core/i18n';
import { Loading } from '../core/loading';
import { Bill, BillTable, money } from '../shared/bill-table';
import { Icon } from '../shared/icons';
import { QrCode } from '../shared/qr-code';
import { PlanCards } from '../shared/plan-cards';
import { ClinicStorage as Storage, PLAN_NAMES } from '../shared/plans';
import { fileSize, gigabytes } from '../shared/sizes';

/** One of the packages of SMS we sell (plans.txt), as the server offers them. */
interface SmsPackage { sms: number; price_eur: number }

/**
 * The clinic's SMS: how many it has left to send, and what a package costs.
 * How many it has sent is not here — only we see that.
 */
interface Sms { left: number; packages: SmsPackage[] }

/** Someone who can sign in to this clinic: its owner, or a colleague invited into it. */
interface Person { id: number; name: string; email: string; is_owner: boolean; joined_at: string;
  /** The vet they sign in as, by the card's name [441]; null: none. */
  vet: string | null }

/** An address asked to join, still waiting for an answer. */
interface Invitation { id: number; email: string; sent_at: string; expired: boolean }

/** What a section of the page says after saving: done, or what went wrong. */
interface Outcome { ok?: string; errors?: string[] }

/**
 * The cards the address may name, so the page opens on the one that was asked
 * for (`show()`). Written out rather than taken from the fragment, because
 * what is being looked for is an id of this page's own: anything else in an
 * address is somebody else's and scrolls nowhere.
 */
const CARDS = ['people', 'plan', 'space', 'sms', 'bills'];

/**
 * How `show()` waits for the card the address named. It asks every
 * `LOOK_EVERY_MS` and gives up after `MAX_WAIT_MS` whatever happens — the
 * four requests this page makes, on a line having a bad morning. `HOLDS` is
 * how many **quiet** goes end it: the counting starts over whenever anything
 * is still being fetched (`core/loading.ts`'s `busy`), so what it waits for
 * is the page to have stopped growing and not a number of milliseconds
 * somebody guessed. The reader's own scroll ends it before any of that.
 */
const LOOK_EVERY_MS = 50;
const MAX_WAIT_MS = 8000;
const HOLDS = 6;
/** How long the glide to the card takes [389]. */
const GLIDE_MS = 900;
/** The page's own fade-in as it opens (app.ts's `fadeInPage`, [387]): the glide waits it out. */
const PAGE_FADE_MS = 900;

/**
 * /profile — the signed-in user's settings: name and email (a new email
 * needs the current password), what to call them — theirs alone, and what the
 * dashboard greets them by — what the practice itself is called and the
 * letterhead it prints (the account holder's to write, a colleague's to read
 * [330]), password (other devices are signed out),
 * the language, which the account keeps for every device, the plan it is on
 * and the ones it can move to, the room its files may take — the slider adds
 * blocks on top of what the plan comes with and never goes below it — and the
 * SMS it has left to send, which it orders in packages. None of the three is
 * saved here: each makes an order and goes to the payment page, and only
 * paying changes anything (pages/pay-page).
 */
@Component({
  selector: 'app-profile-page',
  imports: [Icon, BillTable, PlanCards, QrCode, RouterLink],
  template: `
    <h1 class="h3">{{ i18n.t('Profile') }}</h1>
    <div class="profile">
      <!-- Name and email -->
      <form class="card card-body mb-3" (submit)="saveDetails($event, name.value, nickname.value)">
        <h2 class="h5">{{ i18n.t('Your details') }}</h2>
        @if (details().ok) { <div class="alert alert-success">{{ i18n.t(details().ok!) }}</div> }
        @for (e of details().errors ?? []; track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
        <div class="mb-3">
          <label class="form-label" for="profile-name">{{ i18n.t('Your name or the clinic’s') }}</label>
          <input #name class="form-control" id="profile-name" autocomplete="name" maxlength="100" required [value]="auth.user()?.name ?? ''">
        </div>
        <!-- What to call the reader, which the box above can't be: it is the
             practice's name as often as a person's, and prints as one. Yours
             alone — a colleague invited into the clinic has their own — and
             meant to be left empty, the greeting then falling back to the name. -->
        <div class="mb-3">
          <label class="form-label" for="profile-nickname">{{ i18n.t('What should we call you?') }}</label>
          <input #nickname class="form-control" id="profile-nickname" autocomplete="nickname" maxlength="50"
                 [value]="auth.user()?.nickname ?? ''">
          <div class="form-text">{{ i18n.t('Your first name, for the greeting on your dashboard. Left empty, we use the name above.') }}</div>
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

      <!-- The practice's letterhead. The owner's card, like the money and the
           people: these are the clinic's details, and everyone working in it
           prints the same ones. -->
      @if (owner()) {
        <form class="card card-body mb-3" (submit)="savePractice($event, clinicName.value, address.value, town.value, postal.value, phone.value, vat.value)">
          <h2 class="h5">{{ i18n.t('The practice') }}</h2>
          <p class="muted">{{ i18n.t('What the practice is called, where it is and how it is reached. This heads every prescription you print, which by law must carry it.') }}</p>
          @if (practice().ok) { <div class="alert alert-success">{{ i18n.t(practice().ok!) }}</div> }
          @for (e of practice().errors ?? []; track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
          <!-- The clinic's own name [330], the account holder's to write and
               every colleague's to read: it stands under whoever is signed in
               at the foot of the rail, heads the conversation and heads what is
               printed. Empty is the name above, which is what every clinic
               that opened an account before this box typed where the one name
               was — so nothing is filled in here on anybody's behalf. -->
          <div class="mb-3">
            <label class="form-label" for="practice-name">{{ i18n.t('Clinic name') }}</label>
            <input #clinicName class="form-control" id="practice-name" autocomplete="organization" maxlength="100"
                   [value]="auth.user()?.practice?.clinic_name ?? ''">
            <div class="form-text">{{ i18n.t('What this practice is called. Left empty, we use your name above.') }}</div>
          </div>
          <div class="row g-3">
            <div class="col-md-8">
              <label class="form-label" for="practice-address">{{ i18n.t('Address') }}</label>
              <input #address class="form-control" id="practice-address" autocomplete="street-address" maxlength="150"
                     [value]="auth.user()?.practice?.address ?? ''">
            </div>
            <div class="col-md-4">
              <label class="form-label" for="practice-postal">{{ i18n.t('Postal code') }}</label>
              <input #postal class="form-control" id="practice-postal" autocomplete="postal-code" maxlength="20"
                     [value]="auth.user()?.practice?.postal_code ?? ''">
            </div>
            <div class="col-md-4">
              <label class="form-label" for="practice-town">{{ i18n.t('Town') }}</label>
              <input #town class="form-control" id="practice-town" autocomplete="address-level2" maxlength="100"
                     [value]="auth.user()?.practice?.town ?? ''">
            </div>
            <div class="col-md-4">
              <label class="form-label" for="practice-phone">{{ i18n.t('Phone') }}</label>
              <input #phone class="form-control" id="practice-phone" type="tel" inputmode="numeric" pattern="[0-9]*" maxlength="20"
                     [value]="auth.user()?.practice?.phone ?? ''">
            </div>
            <div class="col-md-4">
              <label class="form-label" for="practice-vat">{{ i18n.t('VAT number') }}</label>
              <input #vat class="form-control" id="practice-vat" inputmode="numeric" maxlength="9"
                     [value]="auth.user()?.practice?.vat_number ?? ''">
              <div class="form-text">{{ i18n.t('9 digits') }}</div>
            </div>
          </div>
          <div class="mt-3">
            <button class="btn btn-primary" type="submit" [disabled]="busy() === 'practice'">{{ i18n.t('Save') }}</button>
          </div>
        </form>
      } @else {
        <!-- A colleague reads the clinic's name and does not type it [330]:
             they work in the practice, they print its letterhead and it is
             over their conversation, so leaving them with no idea where it
             comes from would be the odd thing. Drawn as text where the box
             would be (§4), which is how this app says «read, not yours to
             change»; the rest of the letterhead is the owner's card and is on
             what they print. -->
        <div class="card card-body mb-3">
          <h2 class="h5">{{ i18n.t('The practice') }}</h2>
          <label class="form-label" for="practice-name">{{ i18n.t('Clinic name') }}</label>
          <output class="form-control-plaintext" id="practice-name">{{ auth.user()?.clinic }}</output>
          <div class="form-text">{{ i18n.t('Only the account holder can change what the practice is called.') }}</div>
        </div>
      }

      <!-- The owners' portal on paper: the code that opens it, and a poster
           around it for the waiting room. Everybody's, colleague and holder:
           it changes nothing, and it is the same link for every clinic. -->
      @if (auth.user()?.portal_url; as link) {
        <div class="card card-body mb-3" id="portal">
          <h2 class="h5">{{ i18n.t('Owners’ portal') }}</h2>
          <div class="portal-qr">
            <app-qr-code class="portal-qr-code" [text]="link" [label]="i18n.t('Owners’ portal')" />
            <div>
              <p class="muted">{{ i18n.t('Your clients read their pets’ appointments, reminders, vaccinations and the files you share with them, and ask you for appointments. Put the code where they wait: they sign up with the email address you have for them.') }}</p>
              <a class="btn btn-outline-secondary btn-sm" routerLink="/portal-poster">{{ i18n.t('Poster to print') }}</a>
            </div>
          </div>
        </div>
      }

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
                    @if (p.vet) { <span class="muted">{{ i18n.t('Signs in as the vet %s', p.vet) }}</span> }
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

      <!-- The plan. Picking one makes an order and the payment is what changes
           it, as with space and SMS — and the change starts a charging period
           of its own, which is why the whole of that period is what is paid.
           The cards themselves are shared/plan-cards.ts: a paused clinic is
           shown the very same ones on the page it is held to. -->
      @if (owner() && storage(); as s) {
        <div class="card card-body mb-3" id="plan">
          <h2 class="h5">{{ i18n.t('Plan') }}</h2>

          <p class="mb-1">
            <strong>{{ i18n.t('You are on %s.', planName(auth.user()?.plan ?? '')) }}</strong>
            <span class="muted">{{ i18n.t('%d GB, €%d a month', s.plan_gb, s.plan_price_eur) }}</span>
          </p>
          @if (s.blocks > 0) {
            <p class="muted small mb-2">
              {{ i18n.t('With the %d GB of extra space you have taken on, your monthly rate is €%d.',
                        s.blocks * s.block_gb, s.plan_price_eur + s.blocks * s.block_price_eur) }}
            </p>
          }

          <app-plan-cards [storage]="s" />
        </div>
      }

      <!-- File space: added in blocks on top of the plan, never below it. -->
      @if (owner() && storage(); as s) {
        <div class="card card-body mb-3" id="space">
          <h2 class="h5">{{ i18n.t('Space') }}</h2>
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
              {{ i18n.t('Taking space on opens the payment page: you pay the rest of this period now, and it is in your monthly rate from the next one.') }}
            } @else {
              {{ i18n.t('The space your plan comes with. Drag the slider to ask for more.') }}
            }
          </p>
          <div>
            <button class="btn btn-primary" type="button" [disabled]="busy() === 'space' || !changed(s) || !takingOn(s)"
                    (click)="saveSpace(s)">{{ i18n.t('Take on the space') }}</button>
          </div>
        </div>
      }

      <!-- SMS to the owners: outside the plan, ordered in packages that never
           expire (plans.txt). The clinic is told how many it has left — never how
           many it has sent, which is ours to see. -->
      @if (owner() && sms(); as m) {
        <div class="card card-body mb-3" id="sms">
          <h2 class="h5">SMS</h2>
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
            {{ i18n.t('Prices without VAT.') }}
            {{ i18n.t('Choosing a package opens the payment page. Nothing is added until the payment goes through.') }}
          </p>
        </div>
      }

      <!-- What the charging periods come to: the one running as it is heading, and
           the ones before it over the page. A period is a month from the day a plan
           was entered; the space in it is charged by whole months. -->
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
            <!-- And the month after it, which there is none of once the subscription
                 is ending (App\Services\BillingService::next answers null). -->
            @if (nextBill(); as n) {
              <p class="mb-1">
                {{ i18n.t('What you will be charged next month:') }}
                <strong>{{ money(n.total_eur) }}</strong>
              </p>
            }
            <p class="muted small mb-2">{{ i18n.t('Your charging period starts the day you enter a plan and lasts a month. The plan is charged whole, or for the days you used it when you change plan during the period; your extra space a whole month at a time, and SMS in the period you order them.') }}</p>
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
          <app-bill-table [months]="bills() ?? []" [next]="nextBill()" />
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
  protected practice = signal<Outcome>({});
  protected password = signal<Outcome>({});
  protected language = signal<Outcome>({});
  protected space = signal<Outcome>({});
  protected smsSaved = signal<Outcome>({});
  protected peopleSaved = signal<Outcome>({});
  protected busy = signal<'details' | 'practice' | 'password' | 'space' | 'sms' | 'people' | null>(null);

  private api = inject(Api);
  private dialog = inject(Dialog);
  private router = inject(Router);
  private route = inject(ActivatedRoute);
  private loading = inject(Loading);
  protected storage = signal<Storage | null>(null);
  /** The GB the slider is on, while it differs from what is saved. */
  protected chosen = signal<number | null>(null);
  /** How many SMS are left, and the packages on offer. */
  protected sms = signal<Sms | null>(null);
  /** The months, newest first (null while they are on their way), and the panel over the page. */
  protected bills = signal<Bill[] | null>(null);
  protected nextBill = signal<Bill | null>(null);
  protected billsFailed = signal<Outcome>({});
  protected showBills = signal(false);
  protected size = fileSize;
  protected gb = gigabytes;
  protected showPasswords = signal(false);

  /** Which ask for a card is the current one (`show`): a newer one takes over from the one before. */
  private showing = 0;
  /** When the page was opened: the glide waits for its fade-in to be over [389]. */
  private readonly openedAt = Date.now();

  /** Who can sign in to this clinic, and the addresses still being waited on (the owner's card only). */
  protected people = signal<Person[] | null>(null);
  protected invitations = signal<Invitation[]>([]);

  constructor() {
    void this.loadPeople();
    void this.loadStorage();
    void this.loadSms();
    void this.loadBills();
    // The card the address asks for, brought into view (`show` below).
    this.route.fragment.pipe(takeUntilDestroyed()).subscribe(id => this.show(id));
  }

  /**
   * **The address names a card, and that card is what the page opens on.**
   *
   * Every way into this page carries one: the payment page coming back
   * (#sms, #space, #plan), the dashboard's «Ask for more space», the «Your
   * plan» button on the leaving bar, and the bar's own two meters [326].
   *
   * It was two `location.hash` tests before, one inside each of the two loads
   * that happened to be waited for — so #plan, #people and #bills scrolled
   * nowhere, and nothing happened at all when the fragment changed under a
   * page already open, which is what a second press of a meter is. One
   * watcher on the address answers all of it.
   *
   * The card goes to the **top** of the page and not the middle of it
   * (`core/fold.ts`'s `toTop`): what the reader came for is the form in it,
   * and a form read from its first line downwards wants the screen under it,
   * not half a screen of the card above. The top of the **page** rather than
   * of the window, since the navbar is stuck over the latter.
   *
   * **It waits for the whole page, and then glides** [389]: the card's place
   * is final only once the cards under it have come (the page is a screen
   * shorter until then, and the browser can only scroll as far as the page
   * goes), so nothing is moved until nothing has been fetched for a moment
   * and the page's fade-in is over — and then the card is brought up slowly,
   * where it used to be put there at once and held while the page grew.
   *
   * Two things end it early: a newer ask (`showing`, so two fragments in a
   * row never fight), and the reader scrolling — from that moment it is
   * their page and not ours [290].
   */
  private show(id: string | null): void {
    if (id === null || !CARDS.includes(id)) {
      return;
    }
    // **The page loads first, then it glides to the card** [389] — where it
    // used to jump to the card at once and hold it there while the rest came
    // in. Nothing is moved until the card is drawn, nothing has been fetched
    // for `HOLDS` looks (the page has stopped growing, so the card's place is
    // final) and the page's own fade-in is over; then one slow glide. A newer
    // ask, or the reader scrolling meanwhile or during it, ends it.
    const mine = ++this.showing;
    const until = Date.now() + MAX_WAIT_MS;
    const notBefore = this.openedAt + PAGE_FADE_MS;
    const startY = window.scrollY;
    let quiet = 0;
    const look = (): void => {
      if (mine !== this.showing || Math.abs(window.scrollY - startY) > 1) {
        return;
      }
      const card = document.getElementById(id);
      quiet = card !== null && !this.loading.busy() ? quiet + 1 : 0;
      if ((quiet >= HOLDS && Date.now() >= notBefore) || (card !== null && Date.now() >= until)) {
        glideToTop(card!, GLIDE_MS, () => mine === this.showing);
        return;
      }
      if (Date.now() < until) {
        setTimeout(look, LOOK_EVERY_MS);
      }
    };
    look();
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
      const bills = await this.api.get<{ data: Bill[]; next: Bill | null }>('user/bills');
      this.bills.set(bills.data);
      this.nextBill.set(bills.next);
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
   * Pick a package, which makes an order and takes the clinic to the page it is
   * paid at. Nothing is added here and nothing is asked here either: the
   * payment page is where there is still something to think again about, and it
   * carries the warning that SMS ordered are not the clinic's to give back.
   */
  protected async orderSms(p: SmsPackage): Promise<void> {
    this.busy.set('sms');
    this.smsSaved.set({});
    try {
      const picked = await this.api.post<{ order: { token: string } }>('user/sms', { sms: p.sms });
      await this.router.navigate(['/pay', picked.order.token]);
    } catch (e) {
      // A refusal is read here — the account being full, say — since there is no
      // payment page to read it on yet.
      this.smsSaved.set({ errors: apiErrors(e) });
    } finally {
      this.busy.set(null);
    }
  }

  private async loadStorage(): Promise<void> {
    try {
      this.storage.set((await this.api.get<{ storage: Storage }>('user/storage')).storage);
    } catch (e) {
      this.space.set({ errors: apiErrors(e) });
    }
  }

  /** A plan by the name we sell it under — never translated (shared/plans.ts). */
  protected planName(plan: string): string {
    return PLAN_NAMES[plan] ?? plan;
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
   * Take on the space the slider is on. Nothing is added here and nothing is
   * asked here either: it makes an order and goes to the page that order is
   * paid at (pages/pay-page), which is where the figures are and where there
   * is still something to think again about.
   *
   * What is paid there is the rest of this charging period; the blocks are in
   * the monthly rate from the next one (App\Services\BillingService).
   */
  protected async saveSpace(s: Storage): Promise<void> {
    this.busy.set('space');
    this.space.set({});
    try {
      const picked = await this.api.post<{ order: { token: string } }>('user/storage', { gb: this.chosenGb(s) });
      await this.router.navigate(['/pay', picked.order.token]);
    } catch (e) {
      // A refusal is read here — asking for no more than it already has, say
      // — since there is no payment page to read it on yet.
      this.space.set({ errors: apiErrors(e) });
    } finally {
      this.busy.set(null);
    }
  }

  protected async saveDetails(event: Event, name: string, nickname: string): Promise<void> {
    event.preventDefault();
    this.busy.set('details');
    try {
      this.details.set({ ok: await this.auth.updateDetails(name, nickname) });
    } catch (e) {
      this.details.set({ errors: apiErrors(e) });
    } finally {
      this.busy.set(null);
    }
  }

  /**
   * The practice's name and letterhead. Every box may be left empty — a
   * practice that has not filled them in can still write a prescription, and
   * the sheet simply says less, with the card that prints it saying what is
   * missing; an empty name is the account's own [330], and the answer carries
   * `user.clinic` worked out again, so the rail and the chat's head follow
   * what was just typed without a reload.
   */
  protected async savePractice(event: Event, clinicName: string, address: string, town: string,
    postalCode: string, phone: string, vatNumber: string): Promise<void> {
    event.preventDefault();
    this.busy.set('practice');
    try {
      this.practice.set({
        ok: await this.auth.updatePractice({
          clinic_name: clinicName, address, town, postal_code: postalCode, phone, vat_number: vatNumber,
        }),
      });
    } catch (e) {
      this.practice.set({ errors: apiErrors(e) });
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
