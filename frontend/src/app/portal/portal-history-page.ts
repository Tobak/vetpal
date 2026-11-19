import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { I18n, onLanguageChange } from '../core/i18n';
import { ageText } from '../shared/age-text';
import {
  PortalHistoryPayload, PortalMedication, PortalMedicine, PortalStay,
  ROUTE, SEX, STAY_STATUS, dayAndTime, longDate,
} from './portal-data';

/**
 * /portal/pets/:clinic/:id/history — the animal's clinical history as its
 * practice writes it, for the owner to print or to hand to another vet.
 *
 * It is the clinic's own sheet (`pages/history-page.ts`,
 * App\Services\DocumentService::history) read through the portal: one request
 * (`GET /api/portal/pets/{clinic}/{id}/history`), the practice's letterhead at
 * the top, a signature line at the foot, and the toolbar as the only part that
 * does not print. A page of its own and not a section of the pet's page, for
 * the reason the prescription and the statements are sheets of their own (§4
 * in `skills/ui.md`): the page is where a reader looks things up, this is one
 * document laid out for paper.
 *
 * **Nothing the clinic wrote to itself is in it**, and there is no tick here
 * to put it in — the clinic's own sheet has one («with the practice's own
 * notes») because that is the clinic's decision to make, and this is not the
 * clinic. What the payload carries beyond the pet's page is the stays, every
 * medication rather than today's, and each stay's discharge summary, which is
 * written for the reader of this sheet.
 *
 * It has **no words of its own**: every label on it is already in the three
 * dictionaries, because the portal's pages or the clinic's sheets were drawn
 * with them. The codes a row carries are turned into words by the maps in
 * `portal-data.ts`, which this page and the pet's page share — the portal is
 * outside the clinic's app and has none of its metadata (`/api/meta` is behind
 * the clinic's own session), so a label can never come from the Registry here.
 */
@Component({
  selector: 'app-portal-history-page',
  imports: [RouterLink],
  template: `
    <div class="toolbar no-print">
      <h1 class="h3">{{ i18n.t('Clinical History') }}</h1>
      <div class="d-flex flex-wrap gap-2 align-items-center ms-auto">
        <button type="button" class="btn btn-primary btn-sm" [disabled]="!data()" (click)="print()">
          {{ i18n.t('Print') }}
        </button>
        <a class="btn btn-outline-secondary btn-sm" [routerLink]="['/portal/pets', clinic(), id()]">
          {{ i18n.t('Back') }}
        </a>
      </div>
    </div>

    @if (errors().length) {
      <div class="alert alert-danger no-print">
        <ul class="mb-0">
          @for (e of errors(); track $index) { <li>{{ i18n.t(e) }}</li> }
        </ul>
      </div>
      <p class="no-print"><a routerLink="/portal">{{ i18n.t('My animals') }}</a></p>
    }

    @if (data(); as d) {
      <!-- On screen only: a sheet that quietly stopped would be worse than a
           long one, and the paper itself never talks about itself. -->
      @if (d.cut.length) {
        <div class="alert alert-warning no-print">
          <p class="mb-0">{{ i18n.t('This animal has more records than one sheet prints: only the %d most recent of each part are on it, and the oldest are left off.', d.limit) }}</p>
        </div>
      }

      <article class="sheet">
        <header class="sheet-head">
          <div class="sheet-practice">
            <p class="sheet-practice-name">{{ d.practice.name }}</p>
            @if (practiceWhere(); as where) { <p>{{ where }}</p> }
            @if (practiceReach(); as reach) { <p>{{ reach }}</p> }
          </div>
          <div class="sheet-ref">
            <p class="sheet-title">{{ i18n.t('CLINICAL HISTORY') }}</p>
            <p>{{ i18n.t('Printed on') }}: <strong>{{ longDate(today, i18n.lang()) }}</strong></p>
          </div>
        </header>

        <section class="sheet-who">
          <div>
            <h2>{{ i18n.t('Patient') }}</h2>
            <p class="sheet-name">{{ d.pet.name }}</p>
            @if (animal(); as line) { <p>{{ line }}</p> }
            @if (d.pet.microchip) { <p>{{ i18n.t('Microchip') }}: {{ d.pet.microchip }}</p> }
            @if (d.pet.passport_number) { <p>{{ i18n.t('Passport number') }}: {{ d.pet.passport_number }}</p> }
            @if (d.pet.died_on) { <p>{{ i18n.t('Died on %s', longDate(d.pet.died_on, i18n.lang())) }}</p> }
          </div>
          <div>
            <h2>{{ i18n.t('Owner') }}</h2>
            <p class="sheet-name">{{ d.owner.name || '—' }}</p>
            @if (d.owner.email) { <p>{{ d.owner.email }}</p> }
          </div>
        </section>

        <!-- The standing facts about the animal: only the boxes the clinic has
             filled in, each under the word the pet's own page uses for it. -->
        @if (health().length) {
          <section class="sheet-part">
            <h2>{{ i18n.t('Health') }}</h2>
            <dl class="sheet-pairs">
              @for (f of health(); track f.label) {
                <div><dt>{{ f.label }}</dt><dd>{{ f.value }}</dd></div>
              }
            </dl>
          </section>
        }

        <section class="sheet-part">
          <h2>{{ i18n.t('Visits') }}</h2>
          @for (v of d.visits; track v.id) {
            <div class="sheet-entry">
              <p class="sheet-name">{{ longDate(v.visit_date, i18n.lang()) }}</p>
              <dl class="sheet-pairs">
                @if (v.weight_kg) {
                  <div><dt>{{ i18n.t('Weight') }}</dt><dd>{{ v.weight_kg }} kg</dd></div>
                }
                @if (v.complaint) { <div><dt>{{ i18n.t('Why') }}</dt><dd>{{ v.complaint }}</dd></div> }
                @if (v.diagnosis) { <div><dt>{{ i18n.t('What the vet found') }}</dt><dd>{{ v.diagnosis }}</dd></div> }
                @if (v.treatment) { <div><dt>{{ i18n.t('What was done') }}</dt><dd>{{ v.treatment }}</dd></div> }
              </dl>
            </div>
          } @empty {
            <p class="sheet-muted">{{ i18n.t('No visits in the records.') }}</p>
          }
        </section>

        @if (d.stays.length) {
          <section class="sheet-part">
            <h2>{{ i18n.t('Hospitalizations') }}</h2>
            @for (s of d.stays; track s.id) {
              <div class="sheet-entry">
                <p class="sheet-name">{{ stayWhen(s) }}</p>
                <dl class="sheet-pairs">
                  <div><dt>{{ i18n.t('Status') }}</dt><dd>{{ statusOf(s.status) }}</dd></div>
                  @if (s.reason) { <div><dt>{{ i18n.t('Reason') }}</dt><dd>{{ s.reason }}</dd></div> }
                  @if (s.vet) { <div><dt>{{ i18n.t('Vet') }}</dt><dd>{{ s.vet }}</dd></div> }
                  @if (s.discharge_notes) {
                    <div><dt>{{ i18n.t('Discharge summary') }}</dt><dd>{{ s.discharge_notes }}</dd></div>
                  }
                </dl>
              </div>
            }
          </section>
        }

        @if (d.prescriptions.length) {
          <section class="sheet-part">
            <h2>{{ i18n.t('Prescriptions') }}</h2>
            @for (r of d.prescriptions; track r.id) {
              <div class="sheet-entry">
                <p class="sheet-name">{{ longDate(r.issued_on, i18n.lang()) }}</p>
                <p class="sheet-muted">
                  {{ i18n.t('Vet') }}: {{ r.vet ?? '—' }}
                  @if (r.cascade_use === 'yes') { · {{ i18n.t('Under the cascade') }} }
                </p>
                <ul class="sheet-list">
                  @for (m of r.medicines; track m.id) {
                    <li>{{ medicine(m) }}</li>
                  } @empty {
                    <li class="sheet-muted">{{ i18n.t('No medicines on this prescription.') }}</li>
                  }
                </ul>
              </div>
            }
          </section>
        }

        @if (d.medications.length) {
          <section class="sheet-part">
            <h2>{{ i18n.t('Medications') }}</h2>
            @for (t of d.medications; track t.id) {
              <div class="sheet-entry">
                <p class="sheet-name">{{ t.drug }}</p>
                <dl class="sheet-pairs">
                  @if (dosage(t); as how) {
                    <div><dt>{{ i18n.t('Dosage') }}</dt><dd>{{ how }}</dd></div>
                  }
                  <div><dt>{{ i18n.t('When') }}</dt><dd>{{ medicationWhen(t) }}</dd></div>
                </dl>
              </div>
            }
          </section>
        }

        <footer class="sheet-sign">
          <div>
            <p class="sheet-muted">{{ i18n.t('This history is what the practice has recorded about this animal up to the day it was printed.') }}</p>
          </div>
          <div class="sheet-signature">
            <span>{{ i18n.t('the veterinarian: name and signature') }}</span>
          </div>
        </footer>
      </article>
    }
  `,
})
export class PortalHistoryPage {
  protected i18n = inject(I18n);
  private api = inject(Api);
  private route = inject(ActivatedRoute);

  private params = toSignal(this.route.paramMap, { requireSync: true });
  protected clinic = computed(() => Number(this.params().get('clinic') ?? 0));
  protected id = computed(() => this.params().get('id') ?? '');
  protected data = signal<PortalHistoryPayload | null>(null);
  protected errors = signal<string[]>([]);

  /** The day the sheet says it is true to. */
  protected readonly today = new Date().toISOString().slice(0, 10);

  // The template reads this directly, as the pet's page reads its own.
  protected readonly longDate = longDate;

  constructor() {
    effect(() => {
      const [clinic, id] = [this.clinic(), this.id()];
      untracked(() => this.load(clinic, id));
    });
    // The species and breed are the server's words in the reader's language.
    onLanguageChange(() => this.load(this.clinic(), this.id(), true));
  }

  /** In the background (a change of language): no loading screen, and the sheet left standing if it fails. */
  private async load(clinic: number, id: string, background = false): Promise<void> {
    if (!background) this.errors.set([]);
    try {
      this.data.set(await this.api.get<PortalHistoryPayload>(
        `portal/pets/${clinic}/${encodeURIComponent(id)}/history`, {}, background));
    } catch (e) {
      if (background) return;
      this.data.set(null);
      this.errors.set(apiErrors(e));
    }
  }

  protected print(): void {
    window.print();
  }

  /** How a stay ended, in the words the dictionaries hold for the code. */
  protected statusOf(code: string): string {
    return this.i18n.t(STAY_STATUS[code] ?? code);
  }

  /** «Σκύλος · Λαμπραντόρ · Θηλυκό · 4 ετών · μαύρο», the pet page's own line. */
  protected animal = computed(() => {
    const pet = this.data()?.pet;
    if (!pet) return '';
    const sex = pet.sex ? this.i18n.t(SEX[pet.sex] ?? pet.sex) : null;

    return [pet.species, pet.breed || pet.breed_note, sex,
      ageText(this.i18n, pet.date_of_birth), pet.color].filter(Boolean).join(' · ');
  });

  /**
   * The standing facts, in the words the animal's own portal page uses for
   * them: the sheet says nothing the reader has not already read there, in a
   * form they can hand to somebody else.
   */
  protected health = computed(() => {
    const pet = this.data()?.pet;
    if (!pet) return [];
    const rows: { label: string; value: string }[] = [];
    const add = (label: string, value: string | null) => {
      if (value) rows.push({ label: this.i18n.t(label), value });
    };
    add('Date of birth', pet.date_of_birth ? longDate(pet.date_of_birth, this.i18n.lang()) : null);
    add('Colour', pet.color);
    add('Sterilized', pet.sterilized ? this.i18n.t(pet.sterilized === 'yes' ? 'Yes' : 'No') : null);
    add('Last rabies vaccination',
      pet.rabies_vaccinated_on ? longDate(pet.rabies_vaccinated_on, this.i18n.lang()) : null);

    return rows;
  });

  /** «Αμοξικιλλίνη 250 mg — 1 δισκίο ανά 12 ώρες, από το στόμα, για 7 ημέρες». */
  protected medicine(m: PortalMedicine): string {
    const route = m.route ? this.i18n.t(ROUTE[m.route] ?? m.route) : null;
    const how = [m.dose, m.frequency, route, m.days ? this.i18n.t('for %d days', m.days) : null]
      .filter(Boolean).join(', ');
    const what = [m.medicine, m.strength, m.form].filter(Boolean).join(' ');

    return [what, m.quantity, how].filter(Boolean).join(' — ');
  }

  /** The dosage of a home medication, in the same words. */
  protected dosage(t: PortalMedication): string {
    const route = t.route ? this.i18n.t(ROUTE[t.route] ?? t.route) : null;

    return [t.dose, t.frequency, route].filter(Boolean).join(', ');
  }

  /** «από 2 Νοεμβρίου 2026 έως 9 Νοεμβρίου 2026», or «από …, σε εξέλιξη». */
  protected medicationWhen(t: PortalMedication): string {
    const lang = this.i18n.lang();

    return t.end_date
      ? this.i18n.t('%s to %s', longDate(t.start_date, lang), longDate(t.end_date, lang))
      : this.i18n.t('from %s, ongoing', longDate(t.start_date, lang));
  }

  /** A stay as the line naming it: the day and hour it came in, and it left. */
  protected stayWhen(s: PortalStay): string {
    const lang = this.i18n.lang();

    return s.discharged_at
      ? this.i18n.t('%s to %s', dayAndTime(s.admitted_at, lang), dayAndTime(s.discharged_at, lang))
      : this.i18n.t('from %s, still in', dayAndTime(s.admitted_at, lang));
  }

  /** Where the practice is, in one line: «Λ. Αλεξάνδρας 12, 11473 Αθήνα». */
  protected practiceWhere = computed(() => {
    const p = this.data()?.practice;

    return p
      ? [p.address, [p.postal_code, p.town].filter(Boolean).join(' ')].filter(Boolean).join(', ')
      : '';
  });

  /** And how it is reached: «Τηλ. 2106543210 · ΑΦΜ 123456789 · vet@…». */
  protected practiceReach = computed(() => {
    const p = this.data()?.practice;
    if (!p) return '';

    return [p.phone ? `${this.i18n.t('Tel.')} ${p.phone}` : null,
      p.vat_number ? `${this.i18n.t('VAT number')} ${p.vat_number}` : null,
      p.email].filter(Boolean).join(' · ');
  });
}
