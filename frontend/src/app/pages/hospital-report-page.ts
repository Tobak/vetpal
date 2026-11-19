import { Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { I18n, onLanguageChange } from '../core/i18n';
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

/** One line of the monitoring sheet, oldest first on the page. */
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

/**
 * What GET /api/hospitalizations/{id}/report hands over.
 *
 * The endpoint also sends the practice's own `letterhead()`, as it does to
 * every document — this page is the one reader of it that does not **draw**
 * one [275], so the key is not read and is not described here.
 */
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
  } | null;
  checks: Check[];
  cut: string[];
  limit: number;
}

/**
 * /hospitalizations/:stayId — one stay read whole: what it was for, what was
 * measured round by round, and what the animal goes home with.
 *
 * **An ordinary page of the app, not a sheet of paper drawn on a screen**
 * [275]. It began as the fourth of the printed documents, with the practice's
 * letterhead, the owner's address, «Εκτυπώθηκε» and a signature line on 29.7cm
 * of forced white — a print preview, in other words, which is not what a ward
 * reads. So it is now built like the books' two reports (`pages/accounting-page.ts`,
 * `pages/debtors-page.ts`): the app's own toolbar, sections, cards and tables,
 * the full width of the window, the reader's own theme, and Print is CSS over
 * the same page. What went is the paper furniture and only that — every figure
 * the report carried, it still carries.
 *
 * It is **read-only and stores nothing** (`GET /api/hospitalizations/{id}/report`,
 * one request). It is a page of its own and not the stay's card because a card
 * is where a clinic **works** — the stay's card is a form with the monitoring
 * sheet's writing row under it — and this is the stay read in one go, the
 * diagrams included.
 *
 * Three decisions are worth knowing.
 *
 * The checks are listed **oldest first**, where the stay's own card lists them
 * newest first. A card is read between rounds, where what matters is the last
 * check; this is read as a story — came in at this, settled by that — and the
 * diagrams above it read left to right.
 *
 * The practice's own **notes** are off by default and are a tick in the
 * toolbar, exactly as on the clinical history: the ward's standing orders, the
 * stay's notes and each line's own notes are where a vet writes to themselves,
 * and a page printed for somebody to take away should not carry them by
 * accident. The **discharge summary** is not behind that tick — it is written
 * to be handed over.
 *
 * And there is **no money on it**. The charges, the materials used and the
 * bill belong to the stay's visit — one episode, one bill — and are read and
 * printed there.
 *
 * On paper it is the one page of the app printed **landscape** [272], the
 * monitoring table being eleven columns (`.print-wide`, a named `@page` of its
 * own so it is this page's orientation and not the app's), and it prints
 * **without gaps** [278]: the table follows the diagrams straight on, where
 * [274] had given it a page of its own and so printed three pages of which
 * two were half white. Nothing here is held back from a page break but what
 * would be misread across one — a row of the ward's table.
 */
@Component({
  selector: 'app-hospital-report-page',
  imports: [RouterLink, VitalsChart],
  template: `
    <div class="toolbar">
      <h1 class="h3 page-group group-clinic">{{ i18n.t('Hospitalization report') }}</h1>
      @if (data()) {
        <div class="d-flex flex-wrap gap-2 align-items-center ms-auto no-print">
          <div class="form-check mb-0">
            <input class="form-check-input" type="checkbox" id="with-notes" [checked]="withNotes()"
                   (change)="withNotes.set($any($event.target).checked)">
            <label class="form-check-label" for="with-notes">{{ i18n.t('With the practice’s own notes') }}</label>
          </div>
          <button type="button" class="btn btn-primary btn-sm" (click)="print()">{{ i18n.t('Print') }}</button>
          <a class="btn btn-outline-secondary btn-sm" [routerLink]="['/records/hospitalizations', id()]">{{ i18n.t('Edit') }}</a>
        </div>
      }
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

      <!-- The page carries the class that turns the paper under it; nothing of
           it is a screen rule (§.print-wide in styles.css). -->
      <div class="print-wide">
        <!-- Whose stay it is, said the way a card's own heading says it: the
             animal, what it is and whose. The practice is not named here and
             the owner is named and not addressed — this is the clinic's page
             about its own patient, not a letter to anybody. -->
        <p class="h5 mb-1">
          {{ d.patient?.name ?? d.stay.patient_name ?? '—' }}
          @if (d.patient?.owner; as owner) { <span class="muted">— {{ owner }}</span> }
        </p>
        @if (animal(); as line) { <p class="muted mb-0">{{ line }}</p> }
        @if (d.patient?.microchip; as chip) {
          <p class="muted mb-0">{{ meta.fieldLabel('patients', 'microchip') }}: {{ chip }}</p>
        }

        <!-- The stay itself: when it was, how it stands, and where and with
             whom the animal was. Every label from the table definitions. -->
        <div class="section">
          <h2 class="h5">{{ meta.singular('hospitalizations') }}</h2>
          <p class="mb-2">
            {{ stayWhen(d.stay) }}
            @if (nights(d.stay); as nights) { <span class="muted">· {{ nights }}</span> }
          </p>
          <dl class="facts">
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
        </div>

        <!-- What was measured: drawn, then said in numbers. The table is the
             version that is read aloud and what is left if the drawing ever
             isn't, exactly as on the books' own report. -->
        <div class="section">
          <h2 class="h5">
            {{ meta.tableLabel('hospital_entries') }}
            @if (d.checks.length) { <small class="muted">({{ d.checks.length }})</small> }
          </h2>
          @if (d.checks.length) {
            <app-vitals-chart [checks]="d.checks" />
            <!-- Eleven columns: on a narrow window the box scrolls them inside
                 its own edges as every list does, and the print rules open it
                 again. On paper it follows the diagrams straight on [278]: it
                 began a page of its own between [274] and here, which cost a
                 page and left most of one empty — a report of three pages, two
                 of them half white. Its own repeating head says what each
                 column is wherever it carries on. -->
            <div class="data-table table-responsive ward-checks mt-3">
              <table class="table table-sm align-middle mb-0">
                <thead><tr>
                  <th>{{ label('checked_at') }}</th>
                  <th>{{ label('temperature_c') }}</th>
                  <th>{{ label('pulse_bpm') }}</th>
                  <th class="d-none d-md-table-cell">{{ label('respiration_bpm') }}</th>
                  <th class="d-none d-md-table-cell">{{ label('spo2_pct') }}</th>
                  <th class="d-none d-lg-table-cell">{{ label('weight_kg') }}</th>
                  <th class="d-none d-lg-table-cell">{{ label('food') }}</th>
                  <th class="d-none d-xl-table-cell">{{ label('urine') }}</th>
                  <th class="d-none d-xl-table-cell">{{ label('faeces') }}</th>
                  <th>{{ label('given') }}</th>
                  <th class="d-none d-lg-table-cell">{{ label('veterinarian_id') }}</th>
                </tr></thead>
                <tbody>
                  @for (c of d.checks; track c.sheet_id) {
                    <tr>
                      <td class="text-nowrap">{{ checkWhen(c.checked_at) }}</td>
                      <td>{{ c.temperature_c }}</td>
                      <td>{{ c.pulse_bpm }}</td>
                      <td class="d-none d-md-table-cell">{{ c.respiration_bpm }}</td>
                      <td class="d-none d-md-table-cell">{{ c.spo2_pct }}</td>
                      <td class="d-none d-lg-table-cell">{{ c.weight_kg }}</td>
                      <td class="d-none d-lg-table-cell">{{ option('food', c.food) }}</td>
                      <td class="d-none d-xl-table-cell">{{ option('urine', c.urine) }}</td>
                      <td class="d-none d-xl-table-cell">{{ option('faeces', c.faeces) }}</td>
                      <td>{{ c.given }}</td>
                      <td class="d-none d-lg-table-cell">{{ c.vet }}</td>
                    </tr>
                    <!-- A line's own notes are the ward writing to itself, so they
                         are behind the tick — and under their line rather than in
                         a twelfth column, a sentence being wider than a figure. -->
                    @if (withNotes() && c.notes) {
                      <tr><td colspan="11"><span class="muted">{{ label('notes') }}:</span> {{ c.notes }}</td></tr>
                    }
                  }
                </tbody>
              </table>
            </div>
          } @else {
            <p class="muted mb-0">{{ i18n.t('Nothing on the sheet yet.') }}</p>
          }
        </div>

        <!-- What the owner is told at the door: written to be handed over, so
             never behind the tick. -->
        @if (d.stay.discharge_notes) {
          <div class="section">
            <h2 class="h5">{{ meta.fieldLabel('hospitalizations', 'discharge_notes') }}</h2>
            <p class="free-text">{{ d.stay.discharge_notes }}</p>
          </div>
        }

        @if (withNotes() && d.stay.instructions) {
          <div class="section">
            <h2 class="h5">{{ meta.fieldLabel('hospitalizations', 'instructions') }}</h2>
            <p class="free-text">{{ d.stay.instructions }}</p>
          </div>
        }

        @if (withNotes() && d.stay.notes) {
          <div class="section">
            <h2 class="h5">{{ meta.fieldLabel('hospitalizations', 'notes') }}</h2>
            <p class="free-text">{{ d.stay.notes }}</p>
          </div>
        }
      </div>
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
      this.data.set(await this.api.get<Report>(`hospitalizations/${encodeURIComponent(id)}/report`, {}, background));
    } catch (e) {
      if (background) return;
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
   * written directly above, and «0 νύχτες» would only be in their way.
   */
  protected nights(s: Stay): string {
    return nightsText(this.i18n, s.admitted_at, s.discharged_at);
  }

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
