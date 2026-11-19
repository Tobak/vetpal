import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { I18n, onLanguageChange } from '../core/i18n';
import { Meta } from '../core/meta';
import { samePage } from '../core/same-page';
import { ageText } from '../shared/age-text';

/** One of the owner's animals, as a statement names it. */
interface Pet {
  patient_id: string;
  name: string;
  sex: string | null;
  date_of_birth: string | null;
  died_on: string | null;
  microchip: string | null;
  breed_note: string | null;
  sterilized: string | null;
  species: string | null;
  breed: string | null;
}

/** What GET /api/owners/{id}/statements hands over. */
interface Sheet {
  owner: {
    owner_id: string;
    name: string;
    address: string | null;
    municipality: string | null;
    postal_code: string | null;
    phone: string | null;
    landline: string | null;
    email: string | null;
    vat_number: string | null;
  };
  patients: Pet[];
  practice: {
    name: string;
    address: string | null;
    town: string | null;
    postal_code: string | null;
    phone: string | null;
    vat_number: string | null;
    email: string;
  };
}

/** The four sheets, which is the one thing the address carries besides the owner. */
type Kind = 'gdpr' | 'treatment' | 'anaesthesia' | 'euthanasia';

const KINDS: Kind[] = ['gdpr', 'treatment', 'anaesthesia', 'euthanasia'];

/** The two that are about one animal and cannot be printed without one. */
const ABOUT_ONE_PET: Kind[] = ['anaesthesia', 'euthanasia'];

/**
 * What the GDPR sheet asks the owner to agree to, or not, and what the
 * euthanasia sheet asks about the body — as **codes**, written out by the
 * component's two switches.
 *
 * Codes and not the sentences themselves, for the reason `shared/plans.ts`
 * keeps the plans' differences as codes: a string translated through a
 * variable (`i18n.t(line)`) is one no language can ever be found missing,
 * because `SetLocaleTest` reads the literal calls of the source and nothing else.
 * Written out in a switch, each sentence is a call it can see.
 */
const CONSENTS = ['messages', 'portal', 'photos', 'news'] as const;

const BODY = ['practice', 'owner', 'alone', 'together'] as const;

type Consent = (typeof CONSENTS)[number];

type BodyChoice = (typeof BODY)[number];

/**
 * /statements/:ownerId — what the owner signs: the GDPR information and
 * consent, and the consents to veterinary treatment, to anaesthesia and
 * surgery, and to euthanasia.
 *
 * A page of its own and not the owner's card, for the reason the prescription
 * is one (§4 in `skills/ui.md`): a card is a form the clinic types into, and
 * this is a document handed over, read and signed — its parts in the order a
 * reader needs them, nothing of the app around them, and a line for the
 * signature. The toolbar is the only `no-print` part; everything below it is
 * the sheet.
 *
 * **Nothing is stored.** The signed paper is the record, exactly as it is for
 * a prescription: VetPal keeps no «consent» row, and nothing here writes
 * (App\Services\DocumentService). What the sheet is printed from is the
 * owner's own row, the animals the clinic holds for them and the practice's
 * letterhead, all of which it already has.
 *
 * It says only what the clinic has — a practice with no address prints without
 * one — and the two things a consent form **must** have filled in by hand (the
 * procedure, the date it is signed) are the only lines left open on it, since
 * they are facts of the day and not records the app keeps.
 *
 * The **wording** is the app's and not the clinic's, so it is written to be
 * true of any veterinary practice and to claim nothing about one: it names no
 * retention period in years, no supervisory authority of one country, and no
 * purpose beyond the care, the law and what the owner ticks. The note above
 * the sheet, on screen only, says as much — a practice with its own text or a
 * data protection officer has to read this one against it.
 */
@Component({
  selector: 'app-statements-page',
  imports: [RouterLink],
  template: `
    <div class="toolbar no-print">
      <h1 class="h3 page-group group-clinic">{{ i18n.t('Statements to sign') }}</h1>
      <div class="d-flex flex-wrap gap-2 align-items-center ms-auto">
        <label class="form-label mb-0" for="statement-kind">{{ i18n.t('Statement') }}</label>
        <select id="statement-kind" class="form-select statement-pick" (change)="pick($any($event.target).value)">
          @for (k of kinds; track k) {
            <option [value]="k" [selected]="k === kind()">{{ menuTitle(k) }}</option>
          }
        </select>
        @if (aboutOnePet() && (data()?.patients ?? []).length > 1) {
          <label class="form-label mb-0" for="statement-pet">{{ meta.tableLabel('patients') }}</label>
          <select id="statement-pet" class="form-select statement-pick" (change)="pickPet($any($event.target).value)">
            <option value="">—</option>
            @for (p of data()?.patients ?? []; track p.patient_id) {
              <option [value]="p.patient_id" [selected]="p.patient_id === pet()?.patient_id">{{ p.name }}</option>
            }
          </select>
        }
        <button type="button" class="btn btn-primary btn-sm" [disabled]="!ready()" (click)="print()">{{ i18n.t('Print') }}</button>
        <a class="btn btn-outline-secondary btn-sm" [routerLink]="['/records/owners', id()]">{{ i18n.t('Edit') }}</a>
      </div>
    </div>

    @if (errors().length) {
      <div class="alert alert-danger no-print">
        <ul class="mb-0">
          @for (e of errors(); track $index) {
            <li>{{ i18n.t(e) }}</li>
          }
        </ul>
      </div>
    }

    @if (data(); as d) {
      <!-- Said here and never on the paper: the sheet is a document, and this is
           the clinic being told what it is about to hand over. -->
      <div class="alert alert-warning no-print">
        <p class="mb-0">{{ i18n.t('This wording is a general one and is not legal advice: read it against what your practice actually does with the data, and have your own adviser look at it before you use it.') }}</p>
      </div>

      @if (incomplete().length) {
        <div class="alert alert-warning no-print">
          <p class="mb-1">{{ i18n.t('The printed statement will be missing:') }}</p>
          <ul class="mb-0">
            @for (what of incomplete(); track what.text) {
              <li>
                {{ what.text }}
                @if (what.link) { — <a [routerLink]="what.link">{{ i18n.t('Fill it in') }}</a> }
              </li>
            }
          </ul>
        </div>
      }

      @if (aboutOnePet() && !pet()) {
        <div class="alert alert-warning no-print">
          <p class="mb-0">
            @if (d.patients.length) {
              {{ i18n.t('This statement is about one animal: choose which one above.') }}
            } @else {
              {{ i18n.t('This statement is about one animal, and this owner has none in the records.') }}
            }
          </p>
        </div>
      }

      @if (ready()) {
      <article class="sheet">
        <header class="sheet-head">
          <div class="sheet-practice">
            <p class="sheet-practice-name">{{ d.practice.name }}</p>
            @if (practiceWhere(); as where) { <p>{{ where }}</p> }
            @if (practiceReach(); as reach) { <p>{{ reach }}</p> }
          </div>
          <div class="sheet-ref">
            <p class="sheet-title">{{ title(kind()) }}</p>
          </div>
        </header>

        <section class="sheet-who">
          <div>
            <h2>{{ meta.singular('owners') }}</h2>
            <p class="sheet-name">{{ d.owner.name }}</p>
            @if (ownerWhere(); as where) { <p>{{ where }}</p> }
            @if (ownerPhones(); as phones) { <p>{{ phones }}</p> }
            @if (d.owner.email) { <p>{{ d.owner.email }}</p> }
            @if (d.owner.vat_number) {
              <p>{{ meta.fieldLabel('owners', 'vat_number') }}: {{ d.owner.vat_number }}</p>
            }
          </div>
          @if (pet(); as p) {
            <div>
              <h2>{{ meta.singular('patients') }}</h2>
              <p class="sheet-name">{{ p.name }}</p>
              @if (animal(p); as line) { <p>{{ line }}</p> }
              @if (p.microchip) {
                <p>{{ meta.fieldLabel('patients', 'microchip') }}: {{ p.microchip }}</p>
              }
            </div>
          }
        </section>

        <!-- The animals the statement is about, where it is about all of them.
             A statement naming no animal would be a statement about nobody's
             records, which is why the table is printed and not summarised. -->
        @if (!aboutOnePet()) {
          <section class="sheet-part">
            <h2>{{ meta.tableLabel('patients') }}</h2>
            @if (d.patients.length) {
              <table class="sheet-table">
                <thead>
                  <tr>
                    <th>{{ meta.fieldLabel('patients', 'name') }}</th>
                    <th>{{ meta.fieldLabel('patients', 'species_id') }}</th>
                    <th>{{ meta.fieldLabel('patients', 'sex') }}</th>
                    <th>{{ meta.fieldLabel('patients', 'date_of_birth') }}</th>
                    <th>{{ meta.fieldLabel('patients', 'microchip') }}</th>
                  </tr>
                </thead>
                <tbody>
                  @for (p of d.patients; track p.patient_id) {
                    <tr>
                      <td>{{ p.name }}</td>
                      <td>{{ kindOf(p) }}</td>
                      <td>{{ sexOf(p) }}</td>
                      <td>{{ day(p.date_of_birth) }}</td>
                      <td>{{ p.microchip ?? '—' }}</td>
                    </tr>
                  }
                </tbody>
              </table>
            } @else {
              <p class="sheet-muted">{{ i18n.t('No animals in the records for this owner.') }}</p>
            }
          </section>
        }

        <!-- ------------------------------------------------- the GDPR statement -->
        @if (kind() === 'gdpr') {
          <section class="sheet-part">
            <h2>{{ i18n.t('Who keeps your data') }}</h2>
            <p>{{ i18n.t('The practice named at the top of this sheet decides how the data below is used, and is the one to ask about it: it can be reached at the address, the telephone number and the email address printed there.') }}</p>
          </section>
          <section class="sheet-part">
            <h2>{{ i18n.t('What is kept') }}</h2>
            <p>{{ i18n.t('Your own details — your name, your address, your telephone numbers, your email address and, where an invoice is issued, your tax number — and the records of your animals listed above: how each one is identified, its clinical history, the treatments, vaccinations and medicines it has been given, laboratory results and images, any stay in the clinic, and what has been charged and paid.') }}</p>
          </section>
          <section class="sheet-part">
            <h2>{{ i18n.t('Why it is kept') }}</h2>
            <ul class="sheet-list">
              <li>{{ i18n.t('To care for your animals and to keep the record of that care. Without these details the practice cannot treat them.') }}</li>
              <li>{{ i18n.t('To do what the law requires of a veterinary practice: keep the clinical and prescription records, register an animal where it must be registered, report what must be reported, and issue the invoices and keep the books the tax law asks for.') }}</li>
              <li>{{ i18n.t('To reach you about an appointment, about a treatment that is due, and about your animal’s health.') }}</li>
              <li>{{ i18n.t('For the things you agree to at the foot of this sheet, and for nothing else.') }}</li>
            </ul>
          </section>
          <section class="sheet-part">
            <h2>{{ i18n.t('Who else sees it') }}</h2>
            <p>{{ i18n.t('Nobody, except where it is part of the care or the law requires it: the authorities and the registers an animal must be entered in; a laboratory or a colleague asked to examine a sample or your animal; the practice’s accountant, for an invoice; and the company whose software these records are kept in, which may handle them only on the practice’s instructions and for no purpose of its own. Your data is not sold and is not used for anything else.') }}</p>
          </section>
          <section class="sheet-part">
            <h2>{{ i18n.t('How long it is kept') }}</h2>
            <p>{{ i18n.t('For as long as you are a client of the practice, and after that for as long as the law requires the clinical records, the prescriptions and the practice’s books to be kept.') }}</p>
          </section>
          <section class="sheet-part">
            <h2>{{ i18n.t('What you may ask for') }}</h2>
            <p>{{ i18n.t('At any time you may ask for a copy of what is held about you, for a mistake to be corrected, for what is no longer needed to be deleted, for the use of it to be restricted, and for your data to be handed to you or to another practice in a form that can be read. You may object to its use, and you may take back any of the agreements below, which does not affect what was lawful before you took it back.') }}</p>
            <p>{{ i18n.t('Ask the practice first. If you are not satisfied with the answer, you may complain to the authority for the protection of personal data in your country.') }}</p>
          </section>
          <section class="sheet-part">
            <h2>{{ i18n.t('What you agree to, or do not') }}</h2>
            <p class="sheet-muted">{{ i18n.t('None of these is needed for your animal to be treated, and each may be taken back at any time.') }}</p>
            @for (what of CONSENTS; track what) {
              <p class="sheet-choice">
                <span class="sheet-option"><span class="sheet-tick"></span>{{ i18n.t('I agree') }}</span>
                <span class="sheet-option"><span class="sheet-tick"></span>{{ i18n.t('I do not agree') }}</span>
                <span class="sheet-option-what">{{ consentText(what) }}</span>
              </p>
            }
          </section>
          <section class="sheet-part">
            <p>{{ i18n.t('I have read this sheet and I have had the chance to ask about it. The details I have given are mine and are correct.') }}</p>
          </section>
        }

        <!-- --------------------------------------- consent to ordinary treatment -->
        @if (kind() === 'treatment') {
          <section class="sheet-part">
            <h2>{{ i18n.t('What I am agreeing to') }}</h2>
            <p>{{ i18n.t('I ask the practice to examine, to diagnose and to treat the animals named on this sheet. That includes the examination itself, vaccinations, taking samples of blood, urine or tissue, imaging, and the medicines and treatments the veterinarian judges necessary.') }}</p>
          </section>
          <section class="sheet-part">
            <h2>{{ i18n.t('What I have been told') }}</h2>
            <ul class="sheet-list">
              <li>{{ i18n.t('No veterinarian can promise how a treatment will turn out. Every examination, medicine and treatment carries some risk, and an animal may react badly to one even where everything has been done properly.') }}</li>
              <li>{{ i18n.t('I will be told what is proposed, and about what it will cost, before anything out of the ordinary is done. Where the animal’s life is in danger and I cannot be reached, the veterinarian may do what is immediately necessary for it.') }}</li>
              <li>{{ i18n.t('The practice keeps a record of what is done, and keeps it for as long as the law requires.') }}</li>
            </ul>
          </section>
          <section class="sheet-part">
            <h2>{{ i18n.t('What I declare') }}</h2>
            <ul class="sheet-list">
              <li>{{ i18n.t('I am the owner of the animals named here, or I am authorised by the owner to decide about their care.') }}</li>
              <li>{{ i18n.t('I have given a true account of the animal’s illnesses, its medicines, its vaccinations and anything it has eaten or been bitten by. Keeping any of that back can put the animal, and the people treating it, in danger.') }}</li>
              <li>{{ i18n.t('I will tell the practice at once if the animal has bitten or scratched a person, which the law requires to be looked into.') }}</li>
              <li>{{ i18n.t('I accept the fees for what is done, and that they are due when the animal is handed back.') }}</li>
            </ul>
          </section>
          <section class="sheet-part">
            <h2>{{ i18n.t('Where I can be reached') }}</h2>
            @if (ownerPhones(); as phones) { <p>{{ phones }}</p> }
            <p>{{ i18n.t('Another number for today') }}: <span class="sheet-fill"></span></p>
          </section>
        }

        <!-- ------------------------------- consent to anaesthesia and to surgery -->
        @if (kind() === 'anaesthesia') {
          <section class="sheet-part">
            <h2>{{ i18n.t('What is being done') }}</h2>
            <!-- The two lines on the sheet nobody can print: what is being done,
                 and the day it is being done. Both are facts of the day and no
                 record the app keeps, so they are left open rather than guessed. -->
            <p>{{ i18n.t('Procedure') }}: <span class="sheet-fill wide"></span></p>
            <p>{{ i18n.t('Day of the procedure') }}: <span class="sheet-fill"></span></p>
          </section>
          <section class="sheet-part">
            <h2>{{ i18n.t('What I am agreeing to') }}</h2>
            <p>{{ i18n.t('I agree to the animal named on this sheet being sedated or given a general anaesthetic and to the procedure above being carried out, together with the pain relief, the fluids, the blood tests and the stay in the clinic the veterinarian judges necessary.') }}</p>
          </section>
          <section class="sheet-part">
            <h2>{{ i18n.t('What I have been told') }}</h2>
            <ul class="sheet-list">
              <li>{{ i18n.t('An anaesthetic carries a risk that cannot be taken away, even for a young and healthy animal. In rare cases an animal dies under an anaesthetic or shortly after it, and no examination beforehand can rule that out.') }}</li>
              <li>{{ i18n.t('An examination and blood tests before the anaesthetic make that risk smaller, and I have been offered both.') }}</li>
              <li>{{ i18n.t('The animal must have had no food for as many hours as the practice has told me, and water only as I have been told. An animal that has eaten may vomit under an anaesthetic.') }}</li>
              <li>{{ i18n.t('What is found during the procedure may make a different or a wider one necessary. The practice will try to telephone me first.') }}</li>
            </ul>
          </section>
          <section class="sheet-part">
            <h2>{{ i18n.t('What I decide now') }}</h2>
            <p class="sheet-choice">
              <span class="sheet-option"><span class="sheet-tick"></span>{{ i18n.t('I agree') }}</span>
              <span class="sheet-option"><span class="sheet-tick"></span>{{ i18n.t('I do not agree') }}</span>
              <span class="sheet-option-what">{{ i18n.t('If I cannot be reached, the veterinarian may do what is necessary in the animal’s interest.') }}</span>
            </p>
            <p class="sheet-choice">
              <span class="sheet-option"><span class="sheet-tick"></span>{{ i18n.t('Yes') }}</span>
              <span class="sheet-option"><span class="sheet-tick"></span>{{ i18n.t('No') }}</span>
              <span class="sheet-option-what">{{ i18n.t('If the animal’s heart stops, resuscitation is to be attempted.') }}</span>
            </p>
          </section>
          <section class="sheet-part">
            <h2>{{ i18n.t('Where I can be reached while it is done') }}</h2>
            @if (ownerPhones(); as phones) { <p>{{ phones }}</p> }
            <p>{{ i18n.t('Another number for today') }}: <span class="sheet-fill"></span></p>
          </section>
          <section class="sheet-part">
            <p>{{ i18n.t('I am the owner of this animal, or I am authorised by the owner to decide about it. I have read this sheet, I have had the chance to ask about it, and I accept the fees for what is done.') }}</p>
          </section>
        }

        <!-- ---------------------------------------------- consent to euthanasia -->
        @if (kind() === 'euthanasia') {
          <section class="sheet-part">
            <h2>{{ i18n.t('What I am asking for') }}</h2>
            <p>{{ i18n.t('I ask for the animal named on this sheet to be put to death by a drug that ends its life, and I agree to it being given a sedative first.') }}</p>
          </section>
          <section class="sheet-part">
            <h2>{{ i18n.t('What I have been told') }}</h2>
            <ul class="sheet-list">
              <li>{{ i18n.t('The procedure causes the animal’s death. It cannot be undone, and it cannot be stopped once the drug has been given.') }}</li>
              <li>{{ i18n.t('What else could be done — further treatment, or care that keeps the animal comfortable for as long as it has — has been explained to me, and I have had the chance to ask about it.') }}</li>
              <li>{{ i18n.t('After it has died the animal may move, breathe deeply, pass urine or droppings, or keep its eyes open. None of that means it is alive or in pain.') }}</li>
            </ul>
          </section>
          <section class="sheet-part">
            <h2>{{ i18n.t('What I declare') }}</h2>
            <ul class="sheet-list">
              <li>{{ i18n.t('I am the lawful owner of this animal, or I am authorised by the owner to make this decision, and nobody else has a right to decide about it.') }}</li>
              <li>{{ i18n.t('As far as I know, the animal has not bitten or scratched a person in the last ten days.') }}</li>
              <li>{{ i18n.t('I am making this decision freely, and I accept the fee for what is done.') }}</li>
            </ul>
          </section>
          <section class="sheet-part">
            <h2>{{ i18n.t('What is to be done with the body') }}</h2>
            @for (what of BODY; track what) {
              <p class="sheet-choice">
                <span class="sheet-option"><span class="sheet-tick"></span></span>
                <span class="sheet-option-what">{{ bodyText(what) }}</span>
              </p>
            }
          </section>
        }

        <footer class="sheet-sign">
          <div>
            <p>{{ i18n.t('Date') }}: <span class="sheet-fill"></span></p>
            @if (kind() === 'euthanasia') {
              <p>{{ i18n.t('Time') }}: <span class="sheet-fill"></span></p>
            }
          </div>
          <div class="sheet-signature">
            <span>{{ d.owner.name }} — {{ i18n.t('signature of the owner') }}</span>
          </div>
          @if (aboutOnePet()) {
            <div class="sheet-signature">
              <span>{{ i18n.t('the veterinarian: name and signature') }}</span>
            </div>
          }
        </footer>
      </article>
      }
    }
  `,
})
export class StatementsPage {
  protected i18n = inject(I18n);
  protected meta = inject(Meta);
  private api = inject(Api);
  private route = inject(ActivatedRoute);
  private router = inject(Router);

  protected readonly kinds = KINDS;

  protected readonly CONSENTS = CONSENTS;

  protected readonly BODY = BODY;

  /** The headline of each sheet, which is also what the dropdown offers. */
  /**
   * The name the toolbar's menu gives a sheet, which is shorter than the
   * sheet's own heading on purpose: the longest heading needs a select box
   * 36rem wide, so the box cut it off on a full-width screen and would cut
   * off any shorter one worse. A menu says what the document is about, the
   * paper carries its own title, and the label beside the box already says
   * which of the two the reader is choosing.
   */
  protected menuTitle(kind: Kind): string {
    switch (kind) {
      case 'gdpr': return this.i18n.t('Personal data');
      case 'treatment': return this.i18n.t('Veterinary treatment');
      case 'anaesthesia': return this.i18n.t('Anaesthesia and surgery');
      case 'euthanasia': return this.i18n.t('Euthanasia');
    }
  }

  protected title(kind: Kind): string {
    switch (kind) {
      case 'gdpr': return this.i18n.t('Information and consent on the use of personal data');
      case 'treatment': return this.i18n.t('Consent to veterinary treatment');
      case 'anaesthesia': return this.i18n.t('Consent to anaesthesia and surgery');
      case 'euthanasia': return this.i18n.t('Consent to euthanasia');
    }
  }

  protected consentText(what: Consent): string {
    switch (what) {
      case 'messages': return this.i18n.t('Messages about appointments and about treatments that are due, by text message and by email.');
      case 'portal': return this.i18n.t('An account in the owners’ portal, where I can read my animals’ records and the files the practice shares with me.');
      case 'photos': return this.i18n.t('Photographs or video of my animal on the practice’s own site or social media, without my name.');
      case 'news': return this.i18n.t('News and offers from the practice.');
    }
  }

  protected bodyText(what: BodyChoice): string {
    switch (what) {
      case 'practice': return this.i18n.t('Left with the practice, to be dealt with as the law requires.');
      case 'owner': return this.i18n.t('Taken by me.');
      case 'alone': return this.i18n.t('Cremated on its own, and the ashes returned to me.');
      case 'together': return this.i18n.t('Cremated together with other animals.');
    }
  }

  private params = toSignal(this.route.paramMap, { requireSync: true });
  private query = toSignal(this.route.queryParamMap, { requireSync: true });
  protected id = computed(() => this.params().get('id') ?? '');
  protected data = signal<Sheet | null>(null);
  protected errors = signal<string[]>([]);

  /** Which sheet, out of the address — as the week is for the calendar. */
  protected kind = computed<Kind>(() => {
    const asked = this.query().get('kind') as Kind | null;

    return asked && KINDS.includes(asked) ? asked : 'gdpr';
  });

  protected aboutOnePet = computed(() => ABOUT_ONE_PET.includes(this.kind()));

  /**
   * The animal a one-animal sheet is about: the one asked for in the address,
   * or the owner's only animal — an owner with one pet should not have to
   * choose it, and one with several must.
   */
  protected pet = computed<Pet | null>(() => {
    if (!this.aboutOnePet()) return null;
    const pets = this.data()?.patients ?? [];
    const asked = this.query().get('patient');

    return pets.find(p => p.patient_id === asked) ?? (pets.length === 1 ? pets[0] : null);
  });

  /** Whether there is a sheet to draw and to print at all. */
  protected ready = computed(() => !!this.data() && (!this.aboutOnePet() || !!this.pet()));

  constructor() {
    effect(() => {
      const id = this.id();
      untracked(() => this.load(id));
    });
    // The species and breed are the server's words in the reader's language.
    onLanguageChange(() => this.load(this.id(), true));
  }

  /** In the background (a change of language): no loading screen, and the sheet left standing if it fails. */
  private async load(id: string, background = false): Promise<void> {
    if (!background) this.errors.set([]);
    try {
      this.data.set(await this.api.get<Sheet>(`owners/${encodeURIComponent(id)}/statements`, {}, background));
    } catch (e) {
      if (background) return;
      this.data.set(null);
      this.errors.set(apiErrors(e));
    }
  }

  /** Which sheet and which animal live in the address, so a print is a link. */
  protected pick(kind: string): void {
    this.write({ kind });
  }

  protected pickPet(patient: string): void {
    this.write({ patient: patient || null });
  }

  private write(params: Record<string, string | null>): void {
    // Choosing a sheet is not somewhere the reader went, so Back goes to the
    // owner's card rather than through four statements: `core/same-page.ts`,
    // which this page wrote the rule for before it was one [292].
    samePage(this.router, this.route, params);
  }

  protected print(): void {
    window.print();
  }

  /** «Σκύλος · Λαμπραντόρ · Θηλυκό · 4 ετών», the card's own subtitle in a line. */
  protected animal(p: Pet): string {
    return [p.species, p.breed ?? p.breed_note, this.sexOf(p), ageText(this.i18n, p.date_of_birth)]
      .filter(Boolean).join(' · ');
  }

  /** The species with the breed after it, for the table's own column. */
  protected kindOf(p: Pet): string {
    return [p.species, p.breed ?? p.breed_note].filter(Boolean).join(' · ') || '—';
  }

  protected sexOf(p: Pet): string {
    return p.sex ? this.meta.enumLabel(this.meta.table('patients')!.fields['sex'], p.sex) : '';
  }

  /** Where the practice is, in one line: «Λ. Αλεξάνδρας 12, 11473 Αθήνα». */
  protected practiceWhere = computed(() => {
    const p = this.data()?.practice;

    return p ? [p.address, [p.postal_code, p.town].filter(Boolean).join(' ')].filter(Boolean).join(', ') : '';
  });

  /** And how it is reached: «Τηλ. 2106543210 · ΑΦΜ 123456789 · vet@…». */
  protected practiceReach = computed(() => {
    const p = this.data()?.practice;
    if (!p) return '';
    const vat = this.meta.fieldLabel('owners', 'vat_number');

    return [p.phone ? `${this.i18n.t('Tel.')} ${p.phone}` : null,
      p.vat_number ? `${vat} ${p.vat_number}` : null, p.email].filter(Boolean).join(' · ');
  });

  protected ownerWhere = computed(() => {
    const o = this.data()?.owner;

    return o ? [o.address, [o.postal_code, o.municipality].filter(Boolean).join(' ')].filter(Boolean).join(', ') : '';
  });

  protected ownerPhones = computed(() => {
    const o = this.data()?.owner;

    return o ? [o.phone, o.landline].filter(Boolean).join(' · ') : '';
  });

  /** A date as the reader's language writes it, or a dash: a box with nothing in it. */
  protected day(value: string | null): string {
    if (!value) return '—';
    const at = new Date(`${value.slice(0, 10)}T00:00:00`);

    return isNaN(at.getTime()) ? value : at.toLocaleDateString(this.i18n.lang());
  }

  /**
   * What the sheet cannot say because nobody has typed it in, with the card
   * that holds it. Only what the statement itself needs: a practice the owner
   * cannot reach is not a controller they could ask anything of, and an
   * address is what a signed statement identifies them by.
   */
  protected incomplete = computed(() => {
    const d = this.data();
    if (!d) return [];
    const missing: { text: string; link?: unknown[] }[] = [];
    if (!this.practiceWhere()) {
      missing.push({ text: this.i18n.t('the practice’s address'), link: ['/profile'] });
    }
    if (!d.practice.phone) {
      missing.push({ text: this.i18n.t('the practice’s telephone number'), link: ['/profile'] });
    }
    if (!this.ownerWhere()) {
      missing.push({ text: this.i18n.t('the owner’s address'), link: ['/records/owners', d.owner.owner_id] });
    }

    return missing;
  });
}
