import { Component, effect, inject, input, signal, untracked } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { Api } from '../core/api';
import { I18n } from '../core/i18n';

/**
 * On a patient's card, under the heading: this animal is in the clinic right
 * now — since when, and in which cage.
 *
 * It is the first thing worth knowing about an animal that is in, and the one
 * thing its card could not say: the stays are a folding part further down,
 * like the visits, and a part that is shut says only how many there are. An
 * animal that is not in draws nothing at all.
 *
 * One read of the generic list route, narrowed by the status the way a list's
 * own filter chips narrow it (`?status=in`, App\Services\RecordService::
 * listOptions), with the cage's name off the answer's own `labels` — so the
 * ward needs no endpoint of its own for this either.
 */
@Component({
  selector: 'app-in-hospital',
  imports: [RouterLink],
  template: `
    @if (stay(); as s) {
      <p class="card-sub in-hospital">
        <a [routerLink]="['/records/hospitalizations', s.id]" [queryParams]="{ return: router.url }">
          {{ i18n.t('In hospital since %s', s.since) }}@if (s.cage) { <span class="card-sub-dot" aria-hidden="true">·</span>{{ s.cage }} }
        </a>
      </p>
    }
  `,
})
export class InHospital {
  protected i18n = inject(I18n);
  protected router = inject(Router);
  private api = inject(Api);

  /** The saved patient to ask about. */
  readonly patientId = input.required<string>();
  /** The open stay: its code, the hour it started and the cage it is in. */
  protected stay = signal<{ id: string; since: string; cage: string | null } | null>(null);

  constructor() {
    effect(() => {
      const id = this.patientId();
      untracked(() => this.load(id));
    });
  }

  private async load(patient: string): Promise<void> {
    this.stay.set(null);
    const r = await this.api.get<{ data: Record<string, string | null>[]; labels: Record<string, Record<string, string>> }>(
      'records/hospitalizations', { patient_id: patient, status: 'in', limit: 1 }, true);
    const row = r.data[0];
    if (!row || this.patientId() !== patient) return;
    this.stay.set({
      id: String(row['stay_id']),
      since: (row['admitted_at'] ?? '').slice(0, 16),
      // The cage by name, and by the name the stay kept of one since deleted.
      cage: (row['cage_id'] ? r.labels?.['cage_id']?.[row['cage_id']] : null) ?? row['cage_name'] ?? null,
    });
  }
}
