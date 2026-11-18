import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { I18n } from '../core/i18n';
import { Meta } from '../core/meta';
import { ageText } from '../shared/age-text';
import { nightsText } from '../shared/nights-text';
import { VitalsChart, VitalsRow } from '../shared/vitals-chart';

/** The stay itself, with the names it kept of the cage, the vet and the visit. */
interface Stay {
  stay_id: string;
  patient_id: string | null;
  patient_name: string | null;
  admitted_at: string;
  discharged_at: string | null;
  expected_discharge: string | null;
  status: string;
  reason: string | null;
  instructions: string | null;
  discharge_notes: string | null;
  notes: string | null;
  cage: string | null;
  vet: string | null;
  visit: string | null;
}

/** One line of the monitoring sheet, oldest first on the paper. */
interface Check extends VitalsRow {
  sheet_id: string;
  checked_at: string;
  food: string | null;
  urine: string | null;
  faeces: string | null;
  given: string | null;
  notes: string | null;
  vet: string | null;
}

/** What GET /api/hospitalizations/{id}/report hands over. */
interface Report {
  stay: Stay;
  /** Null for a stay whose animal has since been deleted: the stay kept its name. */
  patient: {
    patient_id: string;
    name: string;
    sex: string | null;
    date_of_birth: string | null;
    color: string | null;
    microchip: string | null;
    breed_note: string | null;
    species: string | null;
    breed: string | null;
    owner: string | null;
    owner_address: string | null;
    owner_municipality: string | null;
    owner_postal_code: string | null;
    owner_phone: string | null;
    owner_email: string | null;
  } | null;
  checks: Check[];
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
 * /hospitalizations/:stayId — one stay as the clinic hands it over: to the
 * owner at the door, and to the colleague an animal is referred on to.
 *
 * A page of its own and not the stay's card, for the reason the prescription,
 * the statements and the clinical history are (§4 in `skills/ui.md`): a card
 * is where a clinic works — the stay's card is a form with the monitoring
 * sheet's own writing row under it — and this is one document, read in the
 * order the ward wrote it, with a line for the signature and the stamp.
 *
 * It is **read-only and stores nothing** (`GET /api/hospitalizations/{id}/report`,
 * one request).
 *
 * Three decisions are worth knowing.
 *
 * The sheet is printed **oldest first**, where the stay's own card lists it
 * newest first. A card is read between rounds, where what matters is the last
 * check; a report is read as a story — came in at this, settled by that — and
 * the diagrams above it read left to right.
 *
 * The practice's own **notes** are off by default and are a tick in the
 * toolbar, exactly as on the clinical history: the ward's standing orders, the
 * stay's notes and each line's own notes are where a vet writes to themselves,
 * and a report printed for somebody to take away should not carry them by
 * accident. The **discharge summary** is not behind that tick — it is written
 * to be handed over.
 *
 * And there is **no money on it**. The charges, the materials used and the
 * bill belong to the stay's visit — one episode, one bill — and are read and
 * printed there.
 *
 * The paper is **landscape** and this is the one sheet of the four that is
 * [272]: the monitoring table is eleven columns and ran over the right-hand
 * edge of a 21cm sheet on the screen as well as on the printer. The other
 * three are prose and stay portrait; this one is a ward chart, and the turning
 * is `.sheet-wide` with a named `@page` of its own, so it is this sheet's
 * orientation and not the app's (§`.sheet` in `styles.css`).
 */
@Component({
  selector: 'app-hospital-report-page',
  imports: [RouterLink, VitalsChart],
  template: `
    <div class="toolbar no-print">
      <h1 class="h3 page-group group-clinic">{{ i18n.t('Hospitalization report') }}</h1>
      <div class="d-flex flex-wrap gap-2 align-items-center ms-auto">
        <div class="form-check mb-0">
          <input class="form-check-input" type="checkbox" id="with-notes" [checked]="withNotes()"
                 (change)="withNotes.set($any($event.target).checked)">
          <label class="form-check-label" for="with-notes">{{ i18n.t('With the practice’s own notes') }}</label>
        </div>
        <button type="button" class="btn btn-primary btn-sm" [disabled]="!data()" (click)="print()">{{ i18n.t('Print') }}</button>
        <a class="btn btn-outline-secondary btn-sm" [routerLink]="['/records/hospitalizations', id()]">{{ i18n.t('Edit') }}</a>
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
          <p class="mb-0">{{ i18n.t('This stay has more checks than one sheet prints: only the %d most recent are on it, and the oldest are left off.', d.limit) }}</p>
        </div>
      }

      <article class="sheet sheet-wide">
        <header class="sheet-head">
          <div class="sheet-practice">
            <p class="sheet-practice-name">{{ d.practice.name }}</p>
            @if (practiceWhere(); as where) { <p>{{ where }}</p> }
            @if (practiceReach(); as reach) { <p>{{ reach }}</p> }
          </div>
          <div class="sheet-ref">
            <p class="sheet-title">{{ i18n.t('HOSPITALIZATION REPORT') }}</p>
            <p>{{ i18n.t('Printed on') }}: <strong>{{ longDate(today) }}</strong></p>
          </div>
        </header>

        <section class="sheet-who">
          <div>
            <h2>{{ meta.singular('patients') }}</h2>
            <p class="sheet-name">{{ d.patient?.name ?? d.stay.patient_name ?? '—' }}</p>
            @if (animal(); as line) { <p>{{ line }}</p> }
            @if (d.patient?.microchip; as chip) {
              <p>{{ meta.fieldLabel('patients', 'microchip') }}: {{ chip }}</p>
            }
          </div>
          <div>
            <h2>{{ meta.singular('owners') }}</h2>
            <p class="sheet-name">{{ d.patient?.owner ?? '—' }}</p>
            @if (ownerWhere(); as where) { <p>{{ where }}</p> }
            @if (d.patient?.owner_phone; as phone) { <p>{{ phone }}</p> }
            @if (d.patient?.owner_email; as email) { <p>{{ email }}</p> }
          </div>
        </section>

        <!-- The stay itself: when it was, how it stands, and where and with
             whom the animal was. Every label from the table definitions. -->
        <section class="sheet-part">
          <h2>{{ meta.singular('hospitalizations') }}</h2>
          <p class="sheet-name">{{ stayWhen(d.stay) }}</p>
          @if (nights(d.stay); as nights) { <p class="sheet-muted">{{ nights }}</p> }
          <dl class="sheet-pairs">
            <div>
              <dt>{{ meta.fieldLabel('hospitalizations', 'status') }}</dt>
              <dd>{{ status(d.stay.status) }}</dd>
            </div>
            @if (d.stay.reason) {
              <div><dt>{{ meta.fieldLabel('hospitalizations', 'reason') }}</dt><dd>{{ d.stay.reason }}</dd></div>
            }
            @if (d.stay.cage) {
              <div><dt>{{ meta.fieldLabel('hospitalizations', 'cage_id') }}</dt><dd>{{ d.stay.cage }}</dd></div>
            }
            @if (d.stay.vet) {
              <div><dt>{{ meta.fieldLabel('hospitalizations', 'veterinarian_id') }}</dt><dd>{{ d.stay.vet }}</dd></div>
            }
            @if (d.stay.visit) {
              <div><dt>{{ meta.fieldLabel('hospitalizations', 'record_id') }}</dt><dd>{{ longDate(d.stay.visit) }}</dd></div>
            }
            @if (d.stay.status === 'in' && d.stay.expected_discharge) {
              <div><dt>{{ meta.fieldLabel('hospitalizations', 'expected_discharge') }}</dt>
                <dd>{{ longDate(d.stay.expected_discharge) }}</dd></div>
            }
          </dl>
        </section>

        <!-- What was measured: drawn, then said in numbers. The table is the
             version that is read aloud and what is left if the drawing ever
             isn't, exactly as on the books' own report. -->
        <section class="sheet-part">
          <h2>{{ meta.tableLabel('hospital_entries') }}</h2>
          @if (d.checks.length) {
            <app-vitals-chart [checks]="d.checks" />
            <!-- The one table of the app that is wider than the sheet it is on
                 even in landscape when the window is small: it scrolls inside
                 its own edges there, exactly as the charts above it do, and
                 the print rules take that box off again. -->
            <div class="sheet-scroll">
              <table class="sheet-table sheet-checks">
                <thead><tr>
                  <th>{{ label('checked_at') }}</th>
                  <th>{{ label('temperature_c') }}</th>
                  <th>{{ label('pulse_bpm') }}</th>
                  <th>{{ label('respiration_bpm') }}</th>
                  <th>{{ label('spo2_pct') }}</th>
                  <th>{{ label('weight_kg') }}</th>
                  <th>{{ label('food') }}</th>
                  <th>{{ label('urine') }}</th>
                  <th>{{ label('faeces') }}</th>
                  <th>{{ label('given') }}</th>
                  <th>{{ label('veterinarian_id') }}</th>
                </tr></thead>
                <tbody>
                  @for (c of d.checks; track c.sheet_id) {
                    <tr>
                      <td class="nowrap">{{ checkWhen(c.checked_at) }}</td>
                      <td>{{ c.temperature_c }}</td>
                      <td>{{ c.pulse_bpm }}</td>
                      <td>{{ c.respiration_bpm }}</td>
                      <td>{{ c.spo2_pct }}</td>
                      <td>{{ c.weight_kg }}</td>
                      <td>{{ option('food', c.food) }}</td>
                      <td>{{ option('urine', c.urine) }}</td>
                      <td>{{ option('faeces', c.faeces) }}</td>
                      <td>{{ c.given }}</td>
                      <td>{{ c.vet }}</td>
                    </tr>
                    <!-- A line's own notes are the ward writing to itself, so they
                         are behind the tick — and under their line rather than in
                         a twelfth column, a sentence being wider than a figure. -->
                    @if (withNotes() && c.notes) {
                      <tr><td colspan="11"><span class="sheet-muted">{{ label('notes') }}:</span> {{ c.notes }}</td></tr>
                    }
                  }
                </tbody>
              </table>
            </div>
          } @else {
            <p class="sheet-muted">{{ i18n.t('Nothing on the sheet yet.') }}</p>
          }
        </section>

        <!-- What the owner is told at the door: written to be handed over, so
             never behind the tick. -->
        @if (d.stay.discharge_notes) {
          <section class="sheet-part">
            <h2>{{ meta.fieldLabel('hospitalizations', 'discharge_notes') }}</h2>
            <p class="sheet-free">{{ d.stay.discharge_notes }}</p>
          </section>
        }

        @if (withNotes() && d.stay.instructions) {
          <section class="sheet-part">
            <h2>{{ meta.fieldLabel('hospitalizations', 'instructions') }}</h2>
            <p class="sheet-free">{{ d.stay.instructions }}</p>
          </section>
        }

        @if (withNotes() && d.stay.notes) {
          <section class="sheet-part">
            <h2>{{ meta.fieldLabel('hospitalizations', 'notes') }}</h2>
            <p class="sheet-free">{{ d.stay.notes }}</p>
          </section>
        }

        <footer class="sheet-sign">
          <div>
            <p class="sheet-muted">{{ i18n.t('This report is what the practice has recorded about this stay, up to the day it was printed.') }}</p>
          </div>
          <div class="sheet-signature">
            <span>{{ i18n.t('the veterinarian: name and signature') }}</span>
          </div>
        </footer>
      </article>
    }
  `,
})
export class HospitalReportPage {
  protected i18n = inject(I18n);
  protected meta = inject(Meta);
  private api = inject(Api);
  private route = inject(ActivatedRoute);

  private params = toSignal(this.route.paramMap, { requireSync: true });
  protected id = computed(() => this.params().get('id') ?? '');
  protected data = signal<Report | null>(null);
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
  }

  private async load(id: string): Promise<void> {
    this.errors.set([]);
    try {
      this.data.set(await this.api.get<Report>(`hospitalizations/${encodeURIComponent(id)}/report`));
    } catch (e) {
      this.data.set(null);
      this.errors.set(apiErrors(e));
    }
  }

  protected print(): void {
    window.print();
  }

  /** A field of the monitoring sheet, as the table definitions name it. */
  protected label(field: string): string {
    return this.meta.fieldLabel('hospital_entries', field);
  }

  /** A choice of a line in the reader's language, '' where the line says nothing. */
  protected option(field: string, code: string | null): string {
    const f = this.meta.table('hospital_entries')?.fields[field];

    return f && code ? this.meta.enumLabel(f, code) : '';
  }

  protected status(code: string): string {
    const f = this.meta.table('hospitalizations')?.fields['status'];

    return f ? this.meta.enumLabel(f, code) : code;
  }

  /** «Σκύλος · Λαμπραντόρ · Θηλυκό · 4 ετών», the card's own subtitle in a line. */
  protected animal = computed(() => {
    const p = this.data()?.patient;
    if (!p) return '';
    const sex = p.sex ? this.meta.enumLabel(this.meta.table('patients')!.fields['sex'], p.sex) : null;

    return [p.species, p.breed ?? p.breed_note, sex, ageText(this.i18n, p.date_of_birth), p.color]
      .filter(Boolean).join(' · ');
  });

  /** The stay as the one line naming it: the hour it came in, and the hour it left. */
  protected stayWhen(s: Stay): string {
    return s.discharged_at
      ? this.i18n.t('%s to %s', this.moment(s.admitted_at), this.moment(s.discharged_at))
      : this.i18n.t('from %s, still in', this.moment(s.admitted_at));
  }

  /**
   * How many nights it has been in — counted in the browser and in the
   * reader's own clock (shared/nights-text.ts), as the dashboard's board
   * counts them. Empty for a stay with no midnight in it: the two hours are
   * printed directly above, and «0 νύχτες» would only be in their way.
   */
  protected nights(s: Stay): string {
    return nightsText(this.i18n, s.admitted_at, s.discharged_at);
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

  /**
   * The hour of a check, for its row of the table: «10 Νοε 20:00». Short on
   * purpose — a stay of a week is a hundred rows and the month written out in
   * every one of them is a column of its own width for no reading.
   */
  protected checkWhen(value: string): string {
    const at = new Date(value.replace(' ', 'T'));
    if (isNaN(at.getTime())) return value;
    const day = at.toLocaleDateString(this.i18n.lang(), { day: 'numeric', month: 'short' });

    return `${day} ${value.slice(11, 16)}`;
  }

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
