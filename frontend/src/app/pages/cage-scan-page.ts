import { Component, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api } from '../core/api';
import { I18n } from '../core/i18n';
import { Meta } from '../core/meta';

interface Stay {
  id: string;
  name: string;
}

/**
 * /cage/:id — where a cage's printed code lands [449]. The code names the
 * **cage** and never an animal, so the card on the bars is printed once and
 * stays right however often the cage changes hands: who is in it is read now,
 * as the scan arrives, from the open stays naming it (the list's own filters,
 * `cage_id` and `status=in` — the same rows the cages' «In it now» column is).
 *
 * - One animal: its stay's card, opened at the monitoring sheet, the next
 *   check's first box ready to type into (`?sheet=1`).
 * - Nobody: a new stay, the cage filled in and the admission at now.
 * - Two kittens in one cage (the warner allows it): which one, asked here,
 *   with a new stay beside them.
 *
 * Nothing is decided from the code but the cage, and the cage is read through
 * the signed-in clinic like any record: a phone not signed in is sent to the
 * login and back here (authGuard's `return`), and another clinic's card opens
 * this clinic's cage of that code or none. The page replaces itself in the
 * history, so Back from the sheet is wherever the reader was before the scan.
 */
@Component({
  selector: 'app-cage-scan-page',
  imports: [RouterLink],
  template: `
    <div class="toolbar">
      <h1 class="h3">{{ name() || meta.singular('cages') }}</h1>
    </div>

    @if (missing()) {
      <div class="alert alert-warning">{{ i18n.t('This clinic has no such cage. It may have been deleted since the card was printed.') }}</div>
      <a class="btn btn-outline-secondary" routerLink="/records/cages">{{ meta.tableLabel('cages') }}</a>
    } @else if (stays().length) {
      <p>{{ i18n.t('There is more than one animal in this cage. Whose sheet?') }}</p>
      <div class="cage-choice">
        @for (s of stays(); track s.id) {
          <a class="btn btn-outline-primary" [routerLink]="['/records/hospitalizations', s.id]" [queryParams]="{ sheet: 1 }">{{ s.name }}</a>
        }
        <a class="btn btn-outline-secondary" routerLink="/records/hospitalizations/new" [queryParams]="newStay()">+ {{ i18n.t('New Hospitalization') }}</a>
      </div>
    } @else {
      <p class="muted">{{ i18n.t('Loading…') }}</p>
    }
  `,
})
export class CageScanPage {
  protected i18n = inject(I18n);
  protected meta = inject(Meta);
  private api = inject(Api);
  private router = inject(Router);
  private params = toSignal(inject(ActivatedRoute).paramMap, { requireSync: true });

  protected name = signal('');
  protected missing = signal(false);
  protected stays = signal<Stay[]>([]);

  constructor() {
    effect(() => {
      const id = this.params().get('id') ?? '';
      untracked(() => this.open(id));
    });
  }

  /** A new stay in this cage, admitted now (to the quarter hour the form keeps). */
  protected newStay(): Record<string, string> {
    return { cage_id: this.params().get('id') ?? '', admitted_at: nowToStep(this.step()) };
  }

  private step(): number {
    return this.meta.table('hospitalizations')?.fields['admitted_at']?.step ?? 15;
  }

  private async open(id: string): Promise<void> {
    this.missing.set(false);
    this.stays.set([]);
    try {
      const cage = await this.api.get<{ data: Record<string, unknown> }>(`records/cages/${encodeURIComponent(id)}`, {}, true);
      this.name.set(String(cage.data['name'] ?? ''));
    } catch {
      this.missing.set(true);
      return;
    }
    const r = await this.api.get<{ data: Record<string, unknown>[]; labels: Record<string, Record<string, string>> }>(
      'records/hospitalizations', { cage_id: id, status: 'in', limit: 20, sort: 'admitted_at', dir: 'asc' }, true);
    if (this.params().get('id') !== id) return; // another code was scanned meanwhile
    const stays = r.data.map(row => {
      const stay = String(row['stay_id']);
      const pet = row['patient_id'] == null ? '' : String(row['patient_id']);
      return { id: stay, name: (pet && r.labels['patient_id']?.[pet]) || String(row['patient_name'] ?? stay) };
    });
    if (stays.length === 1) {
      this.router.navigate(['/records/hospitalizations', stays[0].id], { queryParams: { sheet: 1 }, replaceUrl: true });
    } else if (!stays.length) {
      this.router.navigate(['/records/hospitalizations/new'], { queryParams: this.newStay(), replaceUrl: true });
    } else {
      this.stays.set(stays);
    }
  }
}

/** Now, back to the last step, as the form writes a time: «2026-11-21 09:30». */
function nowToStep(step: number): string {
  const d = new Date();
  const min = Math.floor((d.getHours() * 60 + d.getMinutes()) / step) * step;
  const two = (n: number) => String(n).padStart(2, '0');

  return `${d.getFullYear()}-${two(d.getMonth() + 1)}-${two(d.getDate())} ${two(Math.floor(min / 60))}:${two(min % 60)}`;
}
