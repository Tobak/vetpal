import { Component, effect, inject, input, signal, untracked } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { Api } from '../core/api';
import { I18n } from '../core/i18n';

/**
 * On a medication's card: the prescription that wrote it, where one did.
 *
 * The link between the two is `prescription_items.medication_id` — written
 * by App\Services\PrescriptionService when «Add to the medications» is ticked
 * — and it was only ever readable from the prescription's end. A clinic
 * looking at «Αμοξικιλλίνη 250 mg, ανά 12 ώρες» had no way of telling what
 * had put it there, which is the first question asked of a row nobody
 * remembers typing: a vet's own note, or the sheet the owner is holding.
 *
 * It is one line and not a related list: there is exactly one prescription
 * behind a medication, and the generic «Prescribed medicines» list a card
 * would draw for it offered an + Add button that makes no sense from here
 * (pages/edit-page.ts's hiddenChildren).
 *
 * The prescription is named by its **date**, as every message about a record
 * names it the way a list does and never by its code (§4), and the whole
 * sentence is the link rather than two words inside it (§4 again, [200]).
 * A medication nobody prescribed draws nothing at all.
 *
 * It is drawn at once and so costs the card one read, which a folding part of
 * it would not ([194]): a line under the heading cannot wait for a click, and
 * the read is one row off the index the medication link already carries.
 */
@Component({
  selector: 'app-medication-origin',
  imports: [RouterLink],
  template: `
    @if (from(); as rx) {
      <p class="card-sub">
        <a [routerLink]="['/records/prescriptions', rx.id]" [queryParams]="{ return: router.url }">
          {{ i18n.t('From the prescription of %s', rx.issued) }}
        </a>
      </p>
    }
  `,
})
export class MedicationOrigin {
  protected i18n = inject(I18n);
  protected router = inject(Router);
  private api = inject(Api);

  /** The saved medication whose origin to look for. */
  readonly medicationId = input.required<string>();
  /** The prescription that wrote it: its id and the day it was issued. */
  protected from = signal<{ id: string; issued: string } | null>(null);

  constructor() {
    effect(() => {
      const id = this.medicationId();
      untracked(() => this.load(id));
    });
  }

  /**
   * The line that made it, by the one field that points here. The date comes
   * with the answer as the prescription's own label (`labels`, which is what
   * the list route says a linked record is called), so this is one read and
   * not two.
   */
  private async load(medication: string): Promise<void> {
    this.from.set(null);
    const r = await this.api.get<{ data: Record<string, string | null>[]; labels: Record<string, Record<string, string>> }>(
      'records/prescription_items', { medication_id: medication, limit: 1 }, true);
    const id = r.data[0]?.['prescription_id'] ?? null;
    if (id) {
      this.from.set({ id, issued: r.labels?.['prescription_id']?.[id] ?? id });
    }
  }
}
