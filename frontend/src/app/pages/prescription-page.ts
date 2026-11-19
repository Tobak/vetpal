import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { I18n, onLanguageChange } from '../core/i18n';
import { Meta } from '../core/meta';
import { ageText } from '../shared/age-text';

/** One medicine as the sheet prints it. */
interface Medicine {
  item_id: string;
  medicine: string;
  form: string | null;
  strength: string | null;
  quantity: string | null;
  dose: string | null;
  frequency: string | null;
  route: string | null;
  days: number | null;
  antimicrobial: string;
  withdrawal_period: string | null;
  warnings: string | null;
}

/** What GET /api/prescriptions/{id}/document hands over. */
interface Sheet {
  prescription: {
    prescription_id: string;
    issued_on: string;
    valid_until: string | null;
    cascade_use: string;
    state_code: string | null;
    patient_id: string | null;
    patient: string | null;
    patient_name: string | null;
    microchip: string | null;
    sex: string | null;
    date_of_birth: string | null;
    species: string | null;
    breed: string | null;
    breed_note: string | null;
    owner_id: string | null;
    owner: string | null;
    owner_address: string | null;
    owner_municipality: string | null;
    owner_postal_code: string | null;
    owner_phone: string | null;
    owner_vat_number: string | null;
    veterinarian_id: string | null;
    vet: string | null;
    veterinarian_name: string | null;
    vet_license_number: string | null;
    vet_specialty: string | null;
  };
  items: Medicine[];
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
 * /prescriptions/:id — the prescription as the clinic hands it over: one A4
 * sheet, printed and signed.
 *
 * A page of its own and not the record's card, because the two are different
 * things: the card is a form the clinic types into, and this is the document
 * the law describes — every element of art. 105(5) of Reg. (EU) 2019/6 in the
 * order a reader needs them, with nothing of the app's own around it. The
 * toolbar is the only part marked `no-print`; everything below it is the sheet.
 *
 * It says what the clinic has: a practice that has not filled its address in
 * (its settings) prints without one rather than printing an empty line, and
 * the same goes for the owner's address and the vet's licence number. What it
 * never does is invent any of it.
 *
 * Nothing here is sent anywhere. For a food-producing animal the prescription
 * is issued on gov.gr and its code is printed on this sheet as a reference —
 * that platform admits no software, and this one offers it none.
 */
@Component({
  selector: 'app-prescription-page',
  imports: [RouterLink],
  template: `
    <div class="toolbar no-print">
      <h1 class="h3 page-group group-clinic">{{ i18n.t('Prescription') }}</h1>
      <div class="d-flex flex-wrap gap-2 ms-auto">
        <button type="button" class="btn btn-primary btn-sm" [disabled]="!data()" (click)="print()">{{ i18n.t('Print') }}</button>
        <a class="btn btn-outline-secondary btn-sm" [routerLink]="['/records/prescriptions', id()]">{{ i18n.t('Edit') }}</a>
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
      @if (incomplete().length) {
        <!-- Said here and not on the paper: the sheet shows what the clinic has,
             and this is the clinic being told what is missing from it. -->
        <div class="alert alert-warning no-print">
          <p class="mb-1">{{ i18n.t('The printed prescription will be missing:') }}</p>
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

      <article class="sheet">
        <header class="sheet-head">
          <div class="sheet-practice">
            <p class="sheet-practice-name">{{ d.practice.name }}</p>
            @if (practiceWhere(); as where) { <p>{{ where }}</p> }
            @if (practiceReach(); as reach) { <p>{{ reach }}</p> }
          </div>
          <div class="sheet-ref">
            <p class="sheet-title">{{ i18n.t('VETERINARY PRESCRIPTION') }}</p>
            <p>{{ i18n.t('No.') }} {{ d.prescription.prescription_id }}</p>
            <p>{{ i18n.t('Issued on') }}: <strong>{{ longDate(d.prescription.issued_on) }}</strong></p>
          </div>
        </header>

        <section class="sheet-who">
          <div>
            <h2>{{ i18n.t('Animal') }}</h2>
            <p class="sheet-name">{{ d.prescription.patient ?? d.prescription.patient_name ?? '—' }}</p>
            @if (animal(); as line) { <p>{{ line }}</p> }
            @if (d.prescription.microchip) {
              <p>{{ meta.fieldLabel('patients', 'microchip') }}: {{ d.prescription.microchip }}</p>
            }
          </div>
          <div>
            <h2>{{ i18n.t('Owner') }}</h2>
            <p class="sheet-name">{{ d.prescription.owner ?? '—' }}</p>
            @if (ownerWhere(); as where) { <p>{{ where }}</p> }
            @if (d.prescription.owner_phone) { <p>{{ d.prescription.owner_phone }}</p> }
            @if (d.prescription.owner_vat_number) {
              <p>{{ meta.fieldLabel('owners', 'vat_number') }}: {{ d.prescription.owner_vat_number }}</p>
            }
          </div>
        </section>

        <section class="rx-medicines">
          <h2>{{ i18n.t('Prescribed') }}</h2>
          @for (m of d.items; track m.item_id; let i = $index) {
            <div class="sheet-entry">
              <p class="sheet-name">{{ i + 1 }}. {{ m.medicine }}{{ m.strength ? ' ' + m.strength : '' }}</p>
              <dl class="sheet-pairs">
                @if (m.form) {
                  <div><dt>{{ meta.fieldLabel('prescription_items', 'form') }}</dt><dd>{{ m.form }}</dd></div>
                }
                @if (m.quantity) {
                  <div><dt>{{ meta.fieldLabel('prescription_items', 'quantity') }}</dt><dd>{{ m.quantity }}</dd></div>
                }
                @if (dosage(m); as how) {
                  <div><dt>{{ i18n.t('Dosage') }}</dt><dd>{{ how }}</dd></div>
                }
                @if (m.warnings) {
                  <div><dt>{{ meta.fieldLabel('prescription_items', 'warnings') }}</dt><dd>{{ m.warnings }}</dd></div>
                }
                <!-- Printed for a food-producing animal even when it is zero, which
                     is why an empty box is left off and a «0» is not. -->
                @if (m.withdrawal_period) {
                  <div>
                    <dt>{{ meta.fieldLabel('prescription_items', 'withdrawal_period') }}</dt>
                    <dd>{{ m.withdrawal_period }}</dd>
                  </div>
                }
              </dl>
            </div>
          } @empty {
            <p class="sheet-muted">{{ i18n.t('No medicines on this prescription.') }}</p>
          }
        </section>

        <section class="sheet-part">
          @if (d.prescription.valid_until) {
            <p>
              <strong>{{ i18n.t('Valid until') }}: {{ longDate(d.prescription.valid_until) }}</strong>
              @if (antimicrobial()) {
                — {{ i18n.t('five days, because it names an antimicrobial') }}
              } @else {
                — {{ i18n.t('three weeks') }}
              }
            </p>
          }
          @if (d.prescription.cascade_use === 'yes') {
            <p>{{ i18n.t('Prescribed under the cascade (Reg. (EU) 2019/6, art. 112–114), on the responsibility of the prescribing veterinarian.') }}</p>
          }
          @if (d.prescription.state_code) {
            <p>{{ i18n.t('gov.gr prescription code') }}: {{ d.prescription.state_code }}</p>
          }
        </section>

        <footer class="sheet-sign">
          <div class="sheet-vet">
            <p class="sheet-name">{{ d.prescription.vet ?? d.prescription.veterinarian_name ?? '—' }}</p>
            @if (d.prescription.vet_specialty) { <p>{{ d.prescription.vet_specialty }}</p> }
            @if (d.prescription.vet_license_number) {
              <p>{{ meta.fieldLabel('veterinarians', 'license_number') }}: {{ d.prescription.vet_license_number }}</p>
            }
          </div>
          <div class="sheet-signature">
            <span>{{ i18n.t('Signature and stamp') }}</span>
          </div>
        </footer>
      </article>
    }
  `,
})
export class PrescriptionPage {
  protected i18n = inject(I18n);
  protected meta = inject(Meta);
  private api = inject(Api);
  private route = inject(ActivatedRoute);

  private params = toSignal(this.route.paramMap, { requireSync: true });
  protected id = computed(() => this.params().get('id') ?? '');
  protected data = signal<Sheet | null>(null);
  protected errors = signal<string[]>([]);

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
      this.data.set(await this.api.get<Sheet>(`prescriptions/${encodeURIComponent(id)}/document`, {}, background));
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
    const p = this.data()?.prescription;
    if (!p) return '';
    const sex = p.sex ? this.meta.enumLabel(this.meta.table('patients')!.fields['sex'], p.sex) : null;
    const age = ageText(this.i18n, p.date_of_birth);

    return [p.species, p.breed ?? p.breed_note, sex, age].filter(Boolean).join(' · ');
  });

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
    const p = this.data()?.prescription;

    return p ? [p.owner_address, [p.owner_postal_code, p.owner_municipality].filter(Boolean).join(' ')]
      .filter(Boolean).join(', ') : '';
  });

  /** «1 δισκίο ανά 12 ώρες, από το στόμα, για 7 ημέρες» — the dosage regimen in one line. */
  protected dosage(m: Medicine): string {
    const route = m.route ? this.meta.enumLabel(this.meta.table('prescription_items')!.fields['route'], m.route) : null;

    return [m.dose, m.frequency, route, m.days ? this.i18n.t('for %d days', m.days) : null]
      .filter(Boolean).join(', ');
  }

  protected antimicrobial = computed(() => (this.data()?.items ?? []).some(m => m.antimicrobial === 'yes'));

  /**
   * What the sheet cannot say because nobody has typed it in, with the card
   * that holds it. Only the elements the law asks for by name: the practice's
   * address and the vet's licence number, which a clinic will not miss on its
   * own paper until an inspection does, and the owner's address.
   */
  protected incomplete = computed(() => {
    const d = this.data();
    if (!d) return [];
    const missing: { text: string; link?: unknown[] }[] = [];
    if (!this.practiceWhere()) {
      missing.push({ text: this.i18n.t('the practice’s address'), link: ['/profile'] });
    }
    if (!d.prescription.vet_license_number) {
      missing.push({
        text: this.i18n.t('the vet’s licence number'),
        link: d.prescription.veterinarian_id ? ['/records/veterinarians', d.prescription.veterinarian_id] : undefined,
      });
    }
    if (!this.ownerWhere()) {
      missing.push({
        text: this.i18n.t('the owner’s address'),
        link: d.prescription.owner_id ? ['/records/owners', d.prescription.owner_id] : undefined,
      });
    }

    return missing;
  });

  /** A day as the reader's language writes it in full: «15 Νοεμβρίου 2026». */
  protected longDate(day: string | null): string {
    if (!day) return '';
    const at = new Date(`${day.slice(0, 10)}T00:00:00`);

    return isNaN(at.getTime())
      ? day
      : at.toLocaleDateString(this.i18n.lang(), { day: 'numeric', month: 'long', year: 'numeric' });
  }
}
