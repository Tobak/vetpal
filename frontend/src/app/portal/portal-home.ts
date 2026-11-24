import { Component, computed, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { PORTAL_HOME_KEY, takeEarly } from '../core/early';
import { I18n, onLanguageChange } from '../core/i18n';
import { PortalAuth } from '../core/portal-auth';
import { Flash } from '../core/flash';
import { PortalClinic, PortalHomePayload, PortalPet, dayAndTime, longDate, petPhotoUrl } from './portal-data';
import { PortalFiles } from './portal-files';
import { PortalRequestDialog } from './portal-request';
import { PortalRequests } from './portal-requests';
import { PortalWhen } from './portal-when';
import { watchPortalPage } from './portal-watch';

/**
 * /portal — what an owner sees first: their animals at every practice that
 * lists them, what is coming for all of them together, and the documents
 * their vets have shared.
 *
 * It is grouped by nothing and labelled by clinic, which is the honest shape:
 * a pet belongs to one practice's records, and two practices' records are not
 * one list. Where an owner is a client of a single clinic — most of them — the
 * clinic's name is still on each card, because it is the answer to "who do I
 * ring about this?".
 */
@Component({
  selector: 'app-portal-home',
  imports: [PortalFiles, PortalRequestDialog, PortalRequests, PortalWhen, RouterLink],
  template: `
    <h1 class="h3 mb-3">{{ i18n.t('My animals') }}</h1>

    @if (errors().length) {
      <div class="alert alert-danger"><ul class="mb-0">
        @for (e of errors(); track $index) { <li>{{ i18n.t(e) }}</li> }
      </ul></div>
    }

    @if (data(); as d) {
      @if (!d.pets.length) {
        <div class="alert alert-warning">
          {{ i18n.t('There are no animals on your record yet. Your vet adds them.') }}
        </div>
      }

      <div class="portal-pets">
        @for (pet of d.pets; track pet.clinic_id + pet.id) {
          <a class="portal-pet" [routerLink]="['/portal/pets', pet.clinic_id, pet.id]">
            @if (pet.photo_id) {
              <img class="portal-pet-photo" [src]="photo(pet)" alt="" width="72" height="72">
            } @else {
              <span class="portal-pet-photo empty" aria-hidden="true">🐾</span>
            }
            <span class="portal-pet-what">
              <strong>{{ pet.name }}</strong>
              <small class="muted">{{ about(pet) }}</small>
              <small class="muted">{{ clinicName(pet.clinic_id) }}</small>
              @if (pet.died_on) { <small class="muted">{{ i18n.t('Died on %s', longDate(pet.died_on, i18n.lang())) }}</small> }
              <!-- In hospital now [367]: said on the card, where the owner looks
                   first; the pet's own page says since when and why. -->
              @if (pet.in_hospital) { <span class="badge portal-stay-badge">{{ i18n.t('In hospital') }}</span> }
            </span>
          </a>
        }
      </div>

      <!-- The one thing on this page an owner writes, and the one action the
           page is for: its own row **above** what is coming, and not tucked
           into that heading [205]. Inside .section-head it was also being
           stripped to bare text — that rule is written for a folding
           section's own heading-button (background: none; border: 0) and
           matched this one by being a child of the same element, so the
           owner was offered a link where a button was meant.
           Drawn only where there is an animal to ask about: a button that
           could do nothing isn't drawn (SKILLS §4), as the notify icons
           aren't. -->
      @if (d.pets.length) {
        <p class="portal-ask">
          <button type="button" class="btn btn-primary" (click)="asking.set(true)">
            {{ i18n.t('Request an appointment') }}
          </button>
          <!-- Only where one of their clinics sells something here. -->
          @if (d.shop) {
            <a class="btn btn-outline-primary" routerLink="/portal/shop">{{ i18n.t('Order food and supplies') }}</a>
          }
        </p>
      }

      <h2 class="h5 section-head">
        <span class="section-plain">{{ i18n.t('Next appointments') }}</span>
      </h2>
      @if (d.appointments.length) {
        <div class="data-table table-responsive">
          <table class="table table-sm align-middle">
            <thead><tr>
              <th>{{ i18n.t('When') }}</th>
              <th>{{ i18n.t('Animal') }}</th>
              <th class="d-none d-md-table-cell">{{ i18n.t('Reason') }}</th>
              <th class="d-none d-md-table-cell">{{ i18n.t('Vet') }}</th>
              <!-- Only where the owner is a client of more than one practice: for
                   everybody else it is the same name in every row, and on a phone
                   it was a fifth of the width of it. Their clinic is on each
                   animal's card and under «Your clinics» either way. -->
              @if (manyClinics()) { <th>{{ i18n.t('Clinic') }}</th> }
            </tr></thead>
            <tbody>
              @for (a of d.appointments; track a.clinic_id + a.id) {
                <tr>
                  <td class="text-nowrap"><app-portal-when [at]="a.start_time" [withTime]="true" /></td>
                  <td><a [routerLink]="['/portal/pets', a.clinic_id, a.patient_id]">{{ a.patient }}</a></td>
                  <td class="d-none d-md-table-cell">{{ a.reason }}</td>
                  <td class="d-none d-md-table-cell">{{ a.vet }}</td>
                  @if (manyClinics()) { <td>{{ clinicName(a.clinic_id) }}</td> }
                </tr>
              }
            </tbody>
          </table>
        </div>
      } @else {
        <p class="muted">{{ i18n.t('No appointment is booked at the moment.') }}</p>
      }

      <!-- What they have asked for and not yet been given: the other half of
           «what is coming», and only drawn when there is something in it, so
           the page gains nothing on an owner who has never asked. -->
      @if (d.requests.length) {
        <h2 class="h5 section-head"><span class="section-plain">{{ i18n.t('Your requests') }}</span></h2>
        <app-portal-requests [requests]="d.requests" [withPatient]="true" (withdrawn)="reload()" />
      }

      <h2 class="h5 section-head"><span class="section-plain">{{ i18n.t('What your animals are due') }}</span></h2>
      @if (d.reminders.length) {
        <div class="data-table table-responsive">
          <table class="table table-sm align-middle">
            <thead><tr>
              <th>{{ i18n.t('When') }}</th>
              <th>{{ i18n.t('Animal') }}</th>
              <th>{{ i18n.t('What') }}</th>
              @if (manyClinics()) { <th>{{ i18n.t('Clinic') }}</th> }
            </tr></thead>
            <tbody>
              @for (r of d.reminders; track r.clinic_id + '-' + r.id) {
                <tr>
                  <td class="text-nowrap"><app-portal-when [at]="r.due_date" /></td>
                  <td><a [routerLink]="['/portal/pets', r.clinic_id, r.patient_id]">{{ r.patient }}</a></td>
                  <td>{{ r.title }}</td>
                  @if (manyClinics()) { <td>{{ clinicName(r.clinic_id) }}</td> }
                </tr>
              }
            </tbody>
          </table>
        </div>
        <p class="muted small">{{ i18n.t('The next seven days. Your clinic writes to you when one of these comes up.') }}</p>
      } @else {
        <p class="muted">{{ i18n.t('Nothing is due in the next seven days.') }}</p>
      }

      @if (d.files.length) {
        <h2 class="h5 section-head"><span class="section-plain">{{ i18n.t('Shared with you') }}</span></h2>
        <!-- Read the way the clinic reads its own: a picture over the page, a
             DICOM study in the viewer, anything else in a new tab. -->
        <app-portal-files [files]="d.files" [kinds]="d.kinds" [withPatient]="true" />
      }

      @if (d.clinics.length) {
        <h2 class="h5 section-head"><span class="section-plain">{{ i18n.t('Your clinics') }}</span></h2>
        <ul class="portal-clinics">
          @for (c of d.clinics; track c.id) {
            <li>
              <strong>{{ c.name }}</strong>
              <!-- The phone under the name, on a line of its own: it is what an
                   owner reaches for first, and on a phone a tap rings the clinic. -->
              @if (c.phone) { <a class="portal-clinic-phone" [href]="'tel:' + c.phone">{{ c.phone }}</a> }
              @if (c.email) { <a [href]="'mailto:' + c.email">{{ c.email }}</a> }
              @if (where(c); as w) { <span class="muted">{{ w }}</span> }
            </li>
          }
        </ul>
        <p class="muted small">
          {{ i18n.t('Everything here is kept by your clinic. Ask them to change anything that is wrong.') }}
        </p>
      }

      @if (asking()) {
        <app-portal-request [pets]="d.pets" [clinics]="clinicNames()"
                            (asked)="asked($event)" (closed)="asking.set(false)" />
      }
    }
  `,
})
export class PortalHome {
  protected i18n = inject(I18n);
  private api = inject(Api);
  private auth = inject(PortalAuth);
  private flash = inject(Flash);

  protected data = signal<PortalHomePayload | null>(null);
  protected errors = signal<string[]>([]);
  protected readonly longDate = longDate;
  protected readonly dayAndTime = dayAndTime;

  private clinics = computed(() => new Map(this.data()?.clinics.map(c => [c.id, c.name]) ?? []));
  /**
   * Whether a row has to say which practice it is from: an owner listed by one
   * clinic reads its name in every row of both tables for nothing, and a phone
   * has not the width to spare. The animals' cards name it whatever happens.
   */
  protected manyClinics = computed(() => this.clinics().size > 1);

  /** The same names as a plain map, which is what the dialog's boxes want. */
  protected clinicNames = computed(() => Object.fromEntries(this.clinics()));

  /** Whether the «Request an appointment» dialog is open. */
  protected asking = signal(false);

  constructor() {
    void this.load();
    watchPortalPage(() => this.data(), () => this.reread());
    // The species and breed are the server's words in the reader's language.
    onLanguageChange(() => void this.reread());
  }

  protected clinicName(id: number): string {
    return this.clinics().get(id) ?? '';
  }

  /** Where the practice is, as its letterhead says it: «Street 1, 11111 Town». */
  protected where(c: PortalClinic): string {
    const town = [c.postal_code, c.town].filter(Boolean).join(' ');
    return [c.address, town].filter(Boolean).join(', ');
  }

  /** The species and breed as the clinic wrote them: data, never translated. */
  protected about(pet: PortalPet): string {
    return [pet.species, pet.breed].filter(Boolean).join(' · ');
  }

  protected photo(pet: PortalPet): string {
    return petPhotoUrl(pet);
  }

  /**
   * The ask went: the dialog closes, the bar says so — in the words the
   * **server** chose, which say the clinic will confirm the time and never
   * that anything is booked — and the page reads itself again so the new row
   * is in «Your requests» where the reader will look for it.
   */
  protected asked(sent: { message: string }): void {
    this.asking.set(false);
    this.flash.next(sent.message);
    void this.reread();
  }

  /** After a withdraw: the list is read again, so the row says what it now is. */
  protected reload(): void {
    void this.reread();
  }


  private async load(): Promise<void> {
    try {
      // Begun beside the sign-in check where a login landed here (core/early.ts).
      this.data.set(await (takeEarly<PortalHomePayload>(PORTAL_HOME_KEY) ?? this.api.get<PortalHomePayload>('portal/pets')));
      // The name in the top may have been corrected elsewhere since this tab opened.
      void this.auth.check();
    } catch (e) {
      this.errors.set(apiErrors(e));
    }
  }

  /**
   * The same read again, in the background: no loading screen, and a page left
   * standing where it fails — an owner's phone losing its signal for a moment
   * must not blank what they were reading. portal-watch.ts calls it.
   */
  private async reread(): Promise<void> {
    try {
      this.data.set(await this.api.get<PortalHomePayload>('portal/pets', {}, true));
    } catch {
      // A question nobody asked for: the page is still right, so it says nothing.
    }
  }
}
