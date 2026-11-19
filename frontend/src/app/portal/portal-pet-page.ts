import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { toSignal } from '@angular/core/rxjs-interop';
import { Api, apiErrors } from '../core/api';
import { Flash } from '../core/flash';
import { I18n, onLanguageChange } from '../core/i18n';
import { Section } from '../shared/section';
import { PortalMedication, PortalMedicine, PortalPetPayload, ROUTE, SEX, dayAndTime, daysFromToday, longDate, petPhotoUrl } from './portal-data';
import { PortalFiles } from './portal-files';
import { PortalRequestDialog } from './portal-request';
import { PortalRequests } from './portal-requests';
import { PortalWhen } from './portal-when';
import { watchPortalPage } from './portal-watch';

/**
 * /portal/pets/:clinic/:id — one animal, at one practice: who it is, what is
 * coming, what has happened, and the documents its vet has shared.
 *
 * The parts fold, as a record's card does in the clinic's app
 * (shared/section.ts) — but **open**, not folded: a reader who has just
 * pressed their pet's name came to read it, and there are only five parts.
 *
 * The clinic is in the address because a code alone is not a pet: every
 * practice numbers from P001. The server checks it against the clinics that
 * list this reader, so anything that is not theirs is a 404 like any other
 * unknown code.
 */
@Component({
  selector: 'app-portal-pet-page',
  imports: [PortalFiles, PortalRequestDialog, PortalRequests, PortalWhen, RouterLink, Section],
  // Printing one prescription prints that prescription: while the class is on
  // the page, the stylesheet holds back every other part of it and every other
  // prescription (printOne() below, `.portal-printing` in styles.css).
  host: { '[class.portal-printing]': 'printing() !== null' },
  template: `
    @if (errors().length) {
      <div class="alert alert-danger"><ul class="mb-0">
        @for (e of errors(); track $index) { <li>{{ i18n.t(e) }}</li> }
      </ul></div>
      <p><a routerLink="/portal">{{ i18n.t('My animals') }}</a></p>
    }

    @if (data(); as d) {
      <div class="portal-pet-head">
        @if (d.pet.photo_id) {
          <img class="portal-pet-photo big" [src]="photo()" alt="" width="120" height="120">
        }
        <div>
          <h1 class="h3 mb-1">{{ d.pet.name }}</h1>
          <p class="muted mb-0">{{ about() }}</p>
          <p class="muted mb-0">{{ d.clinic.name }}</p>
          @if (d.pet.died_on) {
            <p class="muted mb-0">{{ i18n.t('Died on %s', longDate(d.pet.died_on, i18n.lang())) }}</p>
          }
        </div>
      </div>

      <!-- **In hospital now** [367], above every part: it is the one thing on
           the page that is happening at this moment. Since when, why, when the
           clinic expects it home and who is looking after it — what the stay
           itself carries for an owner, and never where in the building. -->
      @if (d.pet.in_hospital; as stay) {
        <div class="portal-stay" role="status">
          <strong>{{ i18n.t('In hospital since %s', dayAndTime(stay.admitted_at, i18n.lang())) }}</strong>
          @if (stay.reason) { <span>{{ stay.reason }}</span> }
          @if (stay.expected_discharge) {
            <span>{{ i18n.t('Expected home on %s', longDate(stay.expected_discharge, i18n.lang())) }}</span>
          }
          @if (stay.vet) { <span class="muted">{{ i18n.t('Vet in charge: %s', stay.vet) }}</span> }
        </div>
      }

      <!-- **The page is a list of its parts, folded** [293], exactly as a
           record's card is: eight headlines with what is behind each of them
           counted, and the reader opens what they came for instead of
           scrolling past everything to find it. Each of them unfolds and
           brings itself into view the way a card's parts do — the same
           component, so by construction.
           **This** one stays open: it is four lines and it is what the page
           is about, as Details is on a card that holds little else.
           The key is the animal: the router keeps one component for the whole
           portal, so without it a part left unfolded on one animal would be
           unfolded on the next, with the next animal's rows in it. -->
      <app-section [heading]="i18n.t('About %s', d.pet.name)" [key]="petKey()" [open]="true">
        <dl class="portal-facts">
          @if (d.pet.sex) { <div><dt>{{ i18n.t('Sex') }}</dt><dd>{{ i18n.t(sexOf(d.pet.sex)) }}</dd></div> }
          @if (d.pet.date_of_birth) { <div><dt>{{ i18n.t('Date of birth') }}</dt><dd>{{ longDate(d.pet.date_of_birth, i18n.lang()) }}</dd></div> }
          @if (d.pet.color) { <div><dt>{{ i18n.t('Colour') }}</dt><dd>{{ d.pet.color }}</dd></div> }
          @if (d.pet.microchip) { <div><dt>{{ i18n.t('Microchip') }}</dt><dd>{{ d.pet.microchip }}</dd></div> }
          @if (d.pet.passport_number) { <div><dt>{{ i18n.t('Passport number') }}</dt><dd>{{ d.pet.passport_number }}</dd></div> }
          @if (d.pet.sterilized) { <div><dt>{{ i18n.t('Sterilized') }}</dt><dd>{{ d.pet.sterilized === 'yes' ? i18n.t('Yes') : i18n.t('No') }}</dd></div> }
          @if (d.pet.rabies_vaccinated_on) {
            <div><dt>{{ i18n.t('Last rabies vaccination') }}</dt><dd>{{ longDate(d.pet.rabies_vaccinated_on, i18n.lang()) }}</dd></div>
          }
        </dl>
      </app-section>

      <app-section [heading]="i18n.t('Next appointments')" [count]="d.appointments.length" [key]="petKey()">
        @if (d.appointments.length) {
          <div class="data-table table-responsive">
            <table class="table table-sm align-middle">
              <thead><tr>
                <th>{{ i18n.t('When') }}</th>
                <th>{{ i18n.t('Reason') }}</th>
                <th class="d-none d-md-table-cell">{{ i18n.t('Vet') }}</th>
              </tr></thead>
              <tbody>
                @for (a of d.appointments; track a.id) {
                  <tr>
                    <td class="text-nowrap">
                      <app-portal-when [at]="a.start_time" [withTime]="true" />
                      @if (badge(a.start_time); as b) { <span class="badge" [class]="b.css">{{ b.text }}</span> }
                    </td>
                    <td>{{ a.reason }}</td>
                    <td class="d-none d-md-table-cell">{{ a.vet }}</td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
        } @else {
          <p class="muted mb-0">{{ i18n.t('No appointment is booked at the moment.') }}</p>
        }
        <!-- Asking for one. It is in this section and not a heading of its own
             because an ask and a booking answer the same question: when am I
             seeing the vet? — and because the reader who finds nothing booked
             above is exactly the reader who wants the button. -->
        @if (!d.pet.died_on) {
          <button type="button" class="btn btn-sm btn-primary mt-3" (click)="asking.set(true)">
            {{ i18n.t('Request an appointment') }}
          </button>
        }
      </app-section>

      <!-- What has been asked for this animal and not yet been given. -->
      @if (d.requests.length) {
        <app-section [heading]="i18n.t('Your requests')" [count]="d.requests.length" [key]="petKey()">
          <app-portal-requests [requests]="d.requests" (withdrawn)="reload()" />
        </app-section>
      }

      <!-- One animal's page, so the plural of the first page («What your animals
           are due») would be wrong here: the clinic's own word for them. -->
      <app-section [heading]="i18n.t('Reminders')" [count]="d.reminders.length" [key]="petKey()">
        @if (d.reminders.length) {
          <div class="data-table table-responsive">
            <table class="table table-sm align-middle">
              <thead><tr><th>{{ i18n.t('When') }}</th><th>{{ i18n.t('What') }}</th></tr></thead>
              <tbody>
                @for (r of d.reminders; track r.id) {
                  <tr>
                    <td class="text-nowrap">
                      <app-portal-when [at]="r.due_date" />
                      @if (badge(r.due_date); as b) { <span class="badge" [class]="b.css">{{ b.text }}</span> }
                    </td>
                    <td>{{ r.title }}</td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
          <p class="muted small mb-0">{{ i18n.t('The next seven days. Your clinic writes to you when one of these comes up.') }}</p>
        } @else {
          <p class="muted mb-0">{{ i18n.t('Nothing is due in the next seven days.') }}</p>
        }
      </app-section>


      <!-- What the animal is taking at home today. Between what is **due** and
           what has **happened**, because that is what it is: not a record of a
           visit but the thing the reader has to do this evening. The clinic's
           own card asks the same question of the same rows (shared/
           current-medications.ts) — started by today, and no end or an end
           still to come. -->
      <app-section [heading]="i18n.t('Current medications')" [count]="d.medications.length" [key]="petKey()">
        @if (d.medications.length) {
          <div class="data-table table-responsive">
            <table class="table table-sm align-middle">
              <thead><tr>
                <th>{{ i18n.t('Medicine') }}</th>
                <th>{{ i18n.t('How it is given') }}</th>
                <th class="d-none d-md-table-cell">{{ i18n.t('Until') }}</th>
              </tr></thead>
              <tbody>
                @for (m of d.medications; track m.id) {
                  <tr>
                    <td><strong>{{ m.drug }}</strong></td>
                    <td>{{ given(m) }}</td>
                    <!-- No end: it is simply going on, and the day it began is
                         what there is to say about it. -->
                    <td class="d-none d-md-table-cell">
                      {{ m.end_date ? longDate(m.end_date, i18n.lang())
                                    : i18n.t('ongoing, since %s', longDate(m.start_date, i18n.lang())) }}
                    </td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
        } @else {
          <p class="muted mb-0">{{ i18n.t('No current medications.') }}</p>
        }
      </app-section>
      <app-section [heading]="i18n.t('Visits')" [count]="d.visits.length" [key]="petKey()">
        @if (d.visits.length) {
          <div class="data-table table-responsive">
            <table class="table table-sm align-middle">
              <thead><tr>
                <th>{{ i18n.t('When') }}</th>
                <th>{{ i18n.t('Why') }}</th>
                <th>{{ i18n.t('What the vet found') }}</th>
                <th class="d-none d-md-table-cell">{{ i18n.t('What was done') }}</th>
                <th class="d-none d-lg-table-cell">{{ i18n.t('Weight') }}</th>
              </tr></thead>
              <tbody>
                @for (v of d.visits; track v.id) {
                  <tr>
                    <td class="text-nowrap"><app-portal-when [at]="v.visit_date" /></td>
                    <td>{{ v.complaint }}</td>
                    <td>{{ v.diagnosis }}</td>
                    <td class="d-none d-md-table-cell">{{ v.treatment }}</td>
                    <td class="d-none d-lg-table-cell text-nowrap">{{ v.weight_kg ? v.weight_kg + ' kg' : '' }}</td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
        } @else {
          <p class="muted mb-0">{{ i18n.t('No visit has been recorded yet.') }}</p>
        }
        <!-- The whole of it as the practice's own sheet, to print or to hand to
             another vet: this table is the week's reading, the sheet is the
             animal's record — the visits, the stays, every medication and the
             prescriptions, on the practice's letterhead. In this section
             because the visits are what a history is mostly made of. -->
        <a class="btn btn-sm btn-outline-secondary mt-3"
           [routerLink]="['/portal/pets', d.pet.clinic_id, d.pet.id, 'history']">
          {{ i18n.t('Print the clinical history') }}
        </a>
      </app-section>

      <!-- The prescriptions their vet wrote: the one thing here an owner is
           not merely shown but entitled to hold, so each is read in full and
           can be printed on its own (printOne() below). -->
      <app-section class="rx-section" [heading]="i18n.t('Prescriptions')" [count]="d.prescriptions.length" [key]="petKey()">
        @if (d.prescriptions.length) {
          <ul class="portal-rx-list">
            @for (p of d.prescriptions; track p.id) {
              <li class="portal-rx" [class.printing]="printing() === p.id">
                <div class="portal-rx-head">
                  <strong><app-portal-when [at]="p.issued_on" /></strong>
                  @if (p.valid_until) {
                    @if (expired(p.valid_until)) {
                      <span class="badge text-bg-secondary">{{ i18n.t('Expired') }}</span>
                    } @else {
                      <span class="badge text-bg-success">{{ i18n.t('Valid until') }} {{ longDate(p.valid_until, i18n.lang()) }}</span>
                    }
                  }
                  @if (p.vet) { <span class="muted">{{ p.vet }}</span> }
                  <button type="button" class="btn btn-outline-secondary btn-sm ms-auto no-print" (click)="printOne(p.id)">
                    {{ i18n.t('Print') }}
                  </button>
                </div>
                <ul class="portal-rx-medicines">
                  @for (m of p.medicines; track m.id) {
                    <li>
                      <strong>{{ m.medicine }}{{ m.strength ? ' ' + m.strength : '' }}</strong>
                      @if (what(m); as rest) { <span class="muted"> — {{ rest }}</span> }
                      @if (how(m); as dosage) { <div>{{ dosage }}</div> }
                      @if (m.warnings) { <div class="portal-rx-warn">{{ m.warnings }}</div> }
                      @if (m.withdrawal_period) {
                        <div class="muted">{{ i18n.t('Withdrawal period') }}: {{ m.withdrawal_period }}</div>
                      }
                    </li>
                  }
                </ul>
                @if (p.cascade_use === 'yes') {
                  <p class="muted mb-0">{{ i18n.t('Prescribed under the cascade (Reg. (EU) 2019/6, art. 112–114), on the responsibility of the prescribing veterinarian.') }}</p>
                }
              </li>
            }
          </ul>
        } @else {
          <p class="muted mb-0">{{ i18n.t('No prescription has been written for this animal yet.') }}</p>
        }
      </app-section>

      <!-- No count beside the headline: a DICOM study is one line and many
           images, so a number of files would say 162 of a list of two — and
           the clinic's own Files part carries no count either. -->
      <app-section [heading]="i18n.t('Shared with you')" [key]="petKey()">
        <!-- Read the way the clinic reads its own: a picture over the page, a
             DICOM study in the viewer, anything else in a new tab. -->
        <app-portal-files [files]="d.files" [kinds]="d.kinds"
                          [empty]="i18n.t('Your vet has not shared any document about this animal.')" />
      </app-section>

      <app-section [heading]="i18n.t('Appointments that have been')" [count]="d.past_appointments.length" [key]="petKey()">
        @if (d.past_appointments.length) {
          <div class="data-table table-responsive">
            <table class="table table-sm align-middle">
              <thead><tr>
                <th>{{ i18n.t('When') }}</th>
                <th>{{ i18n.t('Reason') }}</th>
                <th class="d-none d-md-table-cell">{{ i18n.t('Vet') }}</th>
              </tr></thead>
              <tbody>
                @for (a of d.past_appointments; track a.id) {
                  <tr>
                    <td class="text-nowrap"><app-portal-when [at]="a.start_time" [withTime]="true" /></td>
                    <td>{{ a.reason }}</td>
                    <td class="d-none d-md-table-cell">{{ a.vet }}</td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
        } @else {
          <p class="muted mb-0">{{ i18n.t('Nothing yet.') }}</p>
        }
      </app-section>

      <p class="mt-3"><a routerLink="/portal">{{ i18n.t('My animals') }}</a></p>

      @if (asking()) {
        <app-portal-request [pets]="[d.pet]" [clinics]="{ }" (asked)="asked($event)" (closed)="asking.set(false)" />
      }
    }
  `,
})
export class PortalPetPage {
  protected i18n = inject(I18n);
  private api = inject(Api);
  private flash = inject(Flash);
  private route = inject(ActivatedRoute);

  private params = toSignal(this.route.paramMap, { requireSync: true });
  protected clinicId = computed(() => Number(this.params().get('clinic') ?? 0));
  protected petId = computed(() => this.params().get('id') ?? '');
  /** Which animal's page this is: what folds every part back when it changes. */
  protected petKey = computed(() => `${this.clinicId()}|${this.petId()}`);

  protected data = signal<PortalPetPayload | null>(null);
  protected errors = signal<string[]>([]);
  protected readonly longDate = longDate;
  protected readonly dayAndTime = dayAndTime;

  /** Whether the «Request an appointment» dialog is open. */
  protected asking = signal(false);

  constructor() {
    // The pet in the address is the whole of what this page is about, so it is
    // read again whenever that changes (untracked: the load is not a dependency).
    effect(() => {
      const [clinic, pet] = [this.clinicId(), this.petId()];
      untracked(() => void this.load(clinic, pet));
    });
    watchPortalPage(() => this.data(), () => this.reread(), () => `${this.clinicId()}|${this.petId()}`);
    // The species and breed are the server's words in the reader's language.
    onLanguageChange(() => void this.reread());
  }

  protected photo(): string {
    const pet = this.data()!.pet;

    return petPhotoUrl(pet);
  }

  /** The species and breed as the clinic wrote them: data, never translated. */
  protected about(): string {
    const pet = this.data()!.pet;

    return [pet.species, pet.breed, pet.breed_note].filter(Boolean).join(' · ');
  }

  protected sexOf(code: string): string {
    return SEX[code] ?? code;
  }

  /**
   * The ask went: the dialog closes, the bar says so in the **server's** own
   * words — which promise a confirmation and never a booking — and the page
   * reads itself again, so the new row is in «Your requests».
   */
  protected asked(sent: { message: string }): void {
    this.asking.set(false);
    this.flash.next(sent.message);
    void this.reread();
  }

  /** After a withdraw: read again, so the row says what it now is. */
  protected reload(): void {
    void this.reread();
  }

  /* -------------------------------------------------------- prescriptions */

  /** Which prescription is being printed, so that only it is on the paper. */
  protected printing = signal<string | null>(null);

  /**
   * Print one prescription. The class goes on the page first — the print view
   * is built from the DOM as it stands — and comes off again when the dialog
   * is done with, so the page is itself again whether the owner printed or
   * thought better of it.
   */
  protected printOne(id: string): void {
    this.printing.set(id);
    setTimeout(() => {
      window.addEventListener('afterprint', () => this.printing.set(null), { once: true });
      window.print();
    });
  }

  /** Whether a prescription's day has gone by: Y-m-d compares as text. */
  protected expired(validUntil: string): boolean {
    return validUntil < new Date().toISOString().slice(0, 10);
  }

  /** What the medicine is, after its name: «δισκία, 20 δισκία». */
  protected what(m: PortalMedicine): string {
    return [m.form, m.quantity].filter(Boolean).join(', ');
  }

  /**
   * How a medication is given: «1 δισκίο, ανά 12 ώρες, από το στόμα». The same
   * sentence the prescribed medicine's `how()` builds, less the course — a
   * medication's own end is a column of its own.
   */
  protected given(m: PortalMedication): string {
    const route = m.route ? this.i18n.t(ROUTE[m.route] ?? m.route) : null;

    return [m.dose, m.frequency, route].filter(Boolean).join(', ');
  }
  /** And how to give it: «1 δισκίο, ανά 12 ώρες, από το στόμα, για 7 ημέρες». */
  protected how(m: PortalMedicine): string {
    const route = m.route ? this.i18n.t(ROUTE[m.route] ?? m.route) : null;

    return [m.dose, m.frequency, route, m.days ? this.i18n.t('for %d days', m.days) : null]
      .filter(Boolean).join(', ');
  }

  /**
   * Today, tomorrow, or within the week — the same words and the same colours
   * the clinic's dashboard puts on the very same dates, so an owner ringing
   * about one is looking at what the clinic is looking at.
   */
  protected badge(date: string): { text: string; css: string } | null {
    const days = daysFromToday(date);
    if (days < 0 || days > 7) {
      return null;
    }
    const text = days === 0 ? this.i18n.t('today')
      : days === 1 ? this.i18n.t('tomorrow') : this.i18n.t('in %d days', days);

    return { text, css: days === 0 ? 'text-bg-danger' : days <= 2 ? 'text-bg-warning' : 'text-bg-secondary' };
  }

  private async load(clinic: number, pet: string): Promise<void> {
    this.errors.set([]);
    try {
      this.data.set(await this.api.get<PortalPetPayload>(`portal/pets/${clinic}/${encodeURIComponent(pet)}`));
    } catch (e) {
      this.data.set(null);
      this.errors.set(apiErrors(e));
    }
  }

  /**
   * The same read again, in the background: no loading screen, and a page left
   * standing where it fails — an owner's phone losing its signal for a moment
   * must not blank what they were reading. portal-watch.ts calls it.
   */
  private async reread(): Promise<void> {
    const [clinic, pet] = [this.clinicId(), this.petId()];
    try {
      const data = await this.api.get<PortalPetPayload>(`portal/pets/${clinic}/${encodeURIComponent(pet)}`, {}, true);
      // Another animal may have been opened while the answer was on its way.
      if (clinic === this.clinicId() && pet === this.petId()) {
        this.data.set(data);
      }
    } catch {
      // A question nobody asked for: the page is still right, so it says nothing.
    }
  }
}
