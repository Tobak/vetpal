import { Component, effect, inject, input, signal, untracked } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { Api } from '../core/api';
import { I18n } from '../core/i18n';
import { Meta } from '../core/meta';

type Row = Record<string, string | null>;

/**
 * On a patient's card: the medications the animal takes now — started by
 * today and with no end date, or ending today or later — with dose, how
 * often and how. The full history is the Medications list further down.
 */
@Component({
  selector: 'app-current-medications',
  imports: [RouterLink],
  template: `
    @if (loaded()) {
      <div class="current-meds" [class.empty]="!current().length">
        <div class="toolbar mb-2">
          <h2 class="h6 mb-0">{{ i18n.t('Current medications') }} <small class="muted">({{ current().length }})</small></h2>
          <a class="btn btn-outline-secondary btn-sm" [routerLink]="['/records/medications/new']"
             [queryParams]="{ patient_id: patientId(), return: router.url }">+ {{ i18n.t('Add') }}</a>
        </div>
        @for (m of current(); track m['medication_id']) {
          <div class="current-med">
            <a [routerLink]="['/records/medications', m['medication_id']]" [queryParams]="{ return: router.url }">{{ m['drug'] }}</a>
            <span>{{ details(m) }}</span>
            <small class="muted">
              {{ m['end_date'] ? i18n.t('until %s', m['end_date']) : i18n.t('ongoing, since %s', m['start_date'] ?? '') }}
            </small>
          </div>
        } @empty {
          <p class="muted mb-0">{{ i18n.t('No current medications.') }}</p>
        }
      </div>
    }
  `,
})
export class CurrentMedications {
  protected i18n = inject(I18n);
  protected router = inject(Router);
  private meta = inject(Meta);
  private api = inject(Api);

  readonly patientId = input.required<string>();
  /**
   * Bumped by the card around this one whenever a medication of this animal
   * has been deleted out of the list below (`pages/edit-page.ts`). The rows
   * here are the same rows, read once when the card opens — so a medication
   * deleted underneath went on being what the animal «takes now» until the
   * page was opened again, which is the card saying the opposite of the list
   * a hand's breadth under it. A count and not a flag: two deletes are two
   * reads, and nothing has to be put back to false.
   */
  readonly reload = input(0);
  protected current = signal<Row[]>([]);
  protected loaded = signal(false);

  constructor() {
    effect(() => {
      const id = this.patientId();
      this.reload();
      untracked(() => this.load(id));
    });
  }

  private async load(patient: string): Promise<void> {
    const r = await this.api.get<{ data: Row[] }>('records/medications', { patient_id: patient, sort: 'start_date', dir: 'desc', limit: 100 }, true);
    const today = ymd(new Date());
    this.current.set(r.data.filter(m => (m['start_date'] ?? '') <= today && (!m['end_date'] || m['end_date'] >= today)));
    this.loaded.set(true);
  }

  /** "1 δισκίο · δύο φορές τη μέρα · Από το στόμα" */
  protected details(m: Row): string {
    const route = this.meta.table('medications')?.fields['route'];
    return [m['dose'], m['frequency'], route && m['route'] ? this.meta.enumLabel(route, m['route']) : null].filter(Boolean).join(' · ');
  }
}

function ymd(d: Date): string {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}
