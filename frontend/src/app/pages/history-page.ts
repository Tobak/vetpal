import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { I18n, onLanguageChange } from '../core/i18n';
import { Meta } from '../core/meta';
import { ageText } from '../shared/age-text';

interface Visit {
  record_id: string;
  visit_date: string;
  weight_kg: string | null;
  complaint: string | null;
  diagnosis: string | null;
  treatment: string | null;
  notes: string | null;
}

interface Stay {
  stay_id: string;
  admitted_at: string;
  discharged_at: string | null;
  status: string;
  reason: string | null;
  instructions: string | null;
  discharge_notes: string | null;
  notes: string | null;
  cage: string | null;
  cage_name: string | null;
  vet: string | null;
  veterinarian_name: string | null;
}

interface Medication {
  medication_id: string;
  drug: string;
  dose: string | null;
  frequency: string | null;
  route: string | null;
  start_date: string;
  end_date: string | null;
  notes: string | null;
  visit_date: string | null;
}

interface Medicine {
  item_id: string;
  medicine: string;
  strength: string | null;
  form: string | null;
  quantity: string | null;
  dose: string | null;
  frequency: string | null;
  route: string | null;
  days: number | null;
}

interface Prescription {
  prescription_id: string;
  issued_on: string;
  valid_until: string | null;
  cascade_use: string;
  vet: string | null;
  veterinarian_name: string | null;
  medicines: Medicine[];
}

/** What GET /api/patients/{id}/history hands over. */
interface Sheet {
  patient: {
    patient_id: string;
    name: string;
    sex: string | null;
    date_of_birth: string | null;
    died_on: string | null;
    color: string | null;
    microchip: string | null;
    breed_note: string | null;
    sterilized: string | null;
    sterilized_on: string | null;
    passport_number: string | null;
    rabies_vaccinated_on: string | null;
    serious_disease: string | null;
    serious_disease_other: string | null;
    disease_tested_on: string | null;
    antibody_titer: string | null;
    hereditary_conditions: string | null;
    special_features: string | null;
    special_role: string | null;
    species: string | null;
    breed: string | null;
    owner_id: string | null;
    owner: string | null;
    owner_address: string | null;
    owner_municipality: string | null;
    owner_postal_code: string | null;
    owner_phone: string | null;
    owner_email: string | null;
    owner_vat_number: string | null;
  };
  visits: Visit[];
  stays: Stay[];
  medications: Medication[];
  prescriptions: Prescription[];
  cut: string[];
  limit: number;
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

/**
 * /history/:patientId — an animal's clinical history as the clinic hands it
 * over: to the owner who asks for it, or to the colleague an animal is
 * referred to.
 *
 * A page of its own and not the animal's card, for the reason the prescription
 * and the statements are (§4 in `skills/ui.md`): the card is where a clinic
 * works, and this is one document, newest first, with nothing of the app
 * around it and a line for the signature and the stamp.
 *
 * It is **read-only and stores nothing**: the sheet is drawn from the records
 * the clinic already has (`GET /api/patients/{id}/history`), in one request.
 *
 * Two decisions are worth knowing.
 *
 * The practice's own **notes** are off by default and are a tick in the
 * toolbar: `clinical_history.notes` is where a vet writes to themselves — it
 * is the one field the owners' portal does not show either — and a history
 * printed for somebody to take away should not carry it by accident. Ticking
 * the box is the clinic deciding to, which a referral usually is.
 *
 * Each part is printed **newest first**, which is the order the animal's own
 * card and lists read them in; where there is more of a part than the sheet
 * prints (`DocumentService::MAX_ROWS`), what is left off is the oldest, and
 * the page says so on screen — never on the paper, which would be the
 * document talking about itself.
 */
@Component({
  selector: 'app-history-page',
  imports: [RouterLink],
  template: `
    <div class="toolbar no-print">
      <h1 class="h3 page-group group-clinic">{{ meta.tableLabel('clinical_history') }}</h1>
      <div class="d-flex flex-wrap gap-2 align-items-center ms-auto">
        <div class="form-check mb-0">
          <input class="form-check-input" type="checkbox" id="with-notes" [checked]="withNotes()"
                 (change)="withNotes.set($any($event.target).checked)">
          <label class="form-check-label" for="with-notes">{{ i18n.t('With the practice’s own notes') }}</label>
        </div>
        <button type="button" class="btn btn-primary btn-sm" [disabled]="!data()" (click)="print()">{{ i18n.t('Print') }}</button>
        <a class="btn btn-outline-secondary btn-sm" [routerLink]="['/records/patients', id()]">{{ i18n.t('Edit') }}</a>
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
            <p>{{ i18n.t('Printed on') }}: <strong>{{ longDate(today) }}</strong></p>
          </div>
        </header>

        <section class="sheet-who">
          <div>
            <h2>{{ meta.singular('patients') }}</h2>
            <p class="sheet-name">{{ d.patient.name }}</p>
            @if (animal(); as line) { <p>{{ line }}</p> }
            @if (d.patient.microchip) {
              <p>{{ meta.fieldLabel('patients', 'microchip') }}: {{ d.patient.microchip }}</p>
            }
            @if (d.patient.passport_number) {
              <p>{{ meta.fieldLabel('patients', 'passport_number') }}: {{ d.patient.passport_number }}</p>
            }
            @if (d.patient.died_on) {
              <p>{{ meta.fieldLabel('patients', 'died_on') }}: {{ longDate(d.patient.died_on) }}</p>
            }
          </div>
          <div>
            <h2>{{ meta.singular('owners') }}</h2>
            <p class="sheet-name">{{ d.patient.owner ?? '—' }}</p>
            @if (ownerWhere(); as where) { <p>{{ where }}</p> }
            @if (d.patient.owner_phone) { <p>{{ d.patient.owner_phone }}</p> }
            @if (d.patient.owner_email) { <p>{{ d.patient.owner_email }}</p> }
          </div>
        </section>

        <!-- What the animal itself is: the standing facts a reader needs before
             the first visit means anything. Only the boxes that are filled in. -->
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
          <h2>{{ meta.tableLabel('clinical_history') }}</h2>
          @for (v of d.visits; track v.record_id) {
            <div class="sheet-entry">
              <p class="sheet-name">{{ longDate(v.visit_date) }}</p>
              <dl class="sheet-pairs">
                @if (v.weight_kg) {
                  <div><dt>{{ meta.fieldLabel('clinical_history', 'weight_kg') }}</dt><dd>{{ v.weight_kg }}</dd></div>
                }
                @if (v.complaint) {
                  <div><dt>{{ meta.fieldLabel('clinical_history', 'complaint') }}</dt><dd>{{ v.complaint }}</dd></div>
                }
                @if (v.diagnosis) {
                  <div><dt>{{ meta.fieldLabel('clinical_history', 'diagnosis') }}</dt><dd>{{ v.diagnosis }}</dd></div>
                }
                @if (v.treatment) {
                  <div><dt>{{ meta.fieldLabel('clinical_history', 'treatment') }}</dt><dd>{{ v.treatment }}</dd></div>
                }
                @if (withNotes() && v.notes) {
                  <div><dt>{{ meta.fieldLabel('clinical_history', 'notes') }}</dt><dd>{{ v.notes }}</dd></div>
                }
              </dl>
            </div>
          } @empty {
            <p class="sheet-muted">{{ i18n.t('No visits in the records.') }}</p>
          }
        </section>

        @if (d.stays.length) {
          <section class="sheet-part">
            <h2>{{ meta.tableLabel('hospitalizations') }}</h2>
            @for (s of d.stays; track s.stay_id) {
              <div class="sheet-entry">
                <p class="sheet-name">{{ stayWhen(s) }}</p>
                <dl class="sheet-pairs">
                  <div>
                    <dt>{{ meta.fieldLabel('hospitalizations', 'status') }}</dt>
                    <dd>{{ meta.enumLabel(meta.table('hospitalizations')!.fields['status'], s.status) }}</dd>
                  </div>
                  @if (s.reason) {
                    <div><dt>{{ meta.fieldLabel('hospitalizations', 'reason') }}</dt><dd>{{ s.reason }}</dd></div>
                  }
                  @if (s.cage ?? s.cage_name) {
                    <div><dt>{{ meta.fieldLabel('hospitalizations', 'cage_id') }}</dt><dd>{{ s.cage ?? s.cage_name }}</dd></div>
                  }
                  @if (s.vet ?? s.veterinarian_name) {
                    <div><dt>{{ meta.fieldLabel('hospitalizations', 'veterinarian_id') }}</dt><dd>{{ s.vet ?? s.veterinarian_name }}</dd></div>
                  }
                  @if (s.discharge_notes) {
                    <div><dt>{{ meta.fieldLabel('hospitalizations', 'discharge_notes') }}</dt><dd>{{ s.discharge_notes }}</dd></div>
                  }
                  @if (withNotes() && s.instructions) {
                    <div><dt>{{ meta.fieldLabel('hospitalizations', 'instructions') }}</dt><dd>{{ s.instructions }}</dd></div>
                  }
                  @if (withNotes() && s.notes) {
                    <div><dt>{{ meta.fieldLabel('hospitalizations', 'notes') }}</dt><dd>{{ s.notes }}</dd></div>
                  }
                </dl>
              </div>
            }
          </section>
        }

        @if (d.prescriptions.length) {
          <section class="sheet-part">
            <h2>{{ meta.tableLabel('prescriptions') }}</h2>
            @for (r of d.prescriptions; track r.prescription_id) {
              <div class="sheet-entry">
                <p class="sheet-name">{{ longDate(r.issued_on) }}</p>
                <p class="sheet-muted">
                  {{ meta.fieldLabel('prescriptions', 'veterinarian_id') }}: {{ r.vet ?? r.veterinarian_name ?? '—' }}
                  @if (r.cascade_use === 'yes') {
                    · {{ meta.fieldLabel('prescriptions', 'cascade_use') }}
                  }
                </p>
                <ul class="sheet-list">
                  @for (m of r.medicines; track m.item_id) {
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
            <h2>{{ meta.tableLabel('medications') }}</h2>
            @for (t of d.medications; track t.medication_id) {
              <div class="sheet-entry">
                <p class="sheet-name">{{ t.drug }}</p>
                <dl class="sheet-pairs">
                  @if (dosage(t); as how) {
                    <div><dt>{{ i18n.t('Dosage') }}</dt><dd>{{ how }}</dd></div>
                  }
                  <div><dt>{{ i18n.t('When') }}</dt><dd>{{ medicationWhen(t) }}</dd></div>
                  @if (withNotes() && t.notes) {
                    <div><dt>{{ meta.fieldLabel('medications', 'notes') }}</dt><dd>{{ t.notes }}</dd></div>
                  }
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
export class HistoryPage {
  protected i18n = inject(I18n);
  protected meta = inject(Meta);
  private api = inject(Api);
  private route = inject(ActivatedRoute);

  private params = toSignal(this.route.paramMap, { requireSync: true });
  protected id = computed(() => this.params().get('id') ?? '');
  protected data = signal<Sheet | null>(null);
  protected errors = signal<string[]>([]);

  /** The practice's own notes: the clinic's decision, and off until it makes it. */
  protected withNotes = signal(false);

  /** The day the sheet says it is true to. */
  protected readonly today = new Date().toISOString().slice(0, 10);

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
      this.data.set(await this.api.get<Sheet>(`patients/${encodeURIComponent(id)}/history`, {}, background));
    } catch (e) {
      if (background) return;
      this.data.set(null);
      this.errors.set(apiErrors(e));
    }
  }

  protected print(): void {
    window.print();
  }

  /** «Σκύλος · Λαμπραντόρ · Θηλυκό · 4 ετών», the card's own subtitle in a line. */
  protected animal = computed(() => {
    const p = this.data()?.patient;
    if (!p) return '';
    const sex = p.sex ? this.meta.enumLabel(this.meta.table('patients')!.fields['sex'], p.sex) : null;

    return [p.species, p.breed ?? p.breed_note, sex, ageText(this.i18n, p.date_of_birth), p.color]
      .filter(Boolean).join(' · ');
  });

  /**
   * The standing facts about the animal, as the records hold them: only the
   * boxes somebody has filled in, each under its own label from the table
   * definitions, so the sheet has no words of its own to translate twice.
   */
  protected health = computed(() => {
    const p = this.data()?.patient;
    if (!p) return [];
    const of = (field: string) => this.meta.fieldLabel('patients', field);
    const option = (field: string, code: string | null) =>
      code ? this.meta.enumLabel(this.meta.table('patients')!.fields[field], code) : '';
    const rows: { label: string; value: string }[] = [];
    const add = (label: string, value: string | null) => {
      if (value) rows.push({ label, value });
    };
    add(of('date_of_birth'), p.date_of_birth ? this.longDate(p.date_of_birth) : null);
    add(of('sterilized'), p.sterilized
      ? [option('sterilized', p.sterilized), p.sterilized_on ? this.longDate(p.sterilized_on) : null].filter(Boolean).join(' · ')
      : null);
    add(of('rabies_vaccinated_on'), p.rabies_vaccinated_on ? this.longDate(p.rabies_vaccinated_on) : null);
    add(of('serious_disease'), p.serious_disease
      ? [option('serious_disease', p.serious_disease), p.serious_disease_other,
        p.disease_tested_on ? this.longDate(p.disease_tested_on) : null, p.antibody_titer].filter(Boolean).join(' · ')
      : null);
    add(of('hereditary_conditions'), p.hereditary_conditions);
    add(of('special_features'), p.special_features);
    add(of('special_role'), option('special_role', p.special_role));

    return rows;
  });

  /** «Αμοξικιλλίνη 250 mg — 1 δισκίο ανά 12 ώρες, από το στόμα, για 7 ημέρες». */
  protected medicine(m: Medicine): string {
    const route = m.route ? this.meta.enumLabel(this.meta.table('prescription_items')!.fields['route'], m.route) : null;
    const how = [m.dose, m.frequency, route, m.days ? this.i18n.t('for %d days', m.days) : null].filter(Boolean).join(', ');
    const what = [m.medicine, m.strength, m.form].filter(Boolean).join(' ');

    return [what, m.quantity, how].filter(Boolean).join(' — ');
  }

  /** The dosage of a home medication, in the same words. */
  protected dosage(t: Medication): string {
    const route = t.route ? this.meta.enumLabel(this.meta.table('medications')!.fields['route'], t.route) : null;

    return [t.dose, t.frequency, route].filter(Boolean).join(', ');
  }

  /** «από 2026-11-02 έως 2026-11-09», or «από … (σε εξέλιξη)» for one with no end. */
  protected medicationWhen(t: Medication): string {
    return t.end_date
      ? this.i18n.t('%s to %s', this.longDate(t.start_date), this.longDate(t.end_date))
      : this.i18n.t('from %s, ongoing', this.longDate(t.start_date));
  }

  /** A stay as the one line naming it: the day it came in, and the day it left. */
  protected stayWhen(s: Stay): string {
    return s.discharged_at
      ? this.i18n.t('%s to %s', this.moment(s.admitted_at), this.moment(s.discharged_at))
      : this.i18n.t('from %s, still in', this.moment(s.admitted_at));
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
    const p = this.data()?.patient;

    return p ? [p.owner_address, [p.owner_postal_code, p.owner_municipality].filter(Boolean).join(' ')]
      .filter(Boolean).join(', ') : '';
  });

  /** A day as the reader's language writes it in full: «15 Νοεμβρίου 2026». */
  protected longDate(day: string | null): string {
    if (!day) return '';
    const at = new Date(`${day.slice(0, 10)}T00:00:00`);

    return isNaN(at.getTime())
      ? day
      : at.toLocaleDateString(this.i18n.lang(), { day: 'numeric', month: 'long', year: 'numeric' });
  }

  /** And a moment with the hour on it, 24-hour as everything in the app is. */
  protected moment(value: string | null): string {
    if (!value) return '';

    return `${this.longDate(value)} ${value.slice(11, 16)}`.trim();
  }
}
