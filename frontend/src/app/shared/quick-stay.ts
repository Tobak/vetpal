import { Component, ElementRef, HostListener, computed, effect, inject, input, output, signal, viewChild } from '@angular/core';
import { Api, apiErrors } from '../core/api';
import { I18n } from '../core/i18n';
import { Meta, Option } from '../core/meta';
import { Combobox } from './combobox';
import { DatePicker } from './date-picker';

/** What was saved, and anything worth saying about it (a cage already holding an animal). */
export interface Admitted {
  message: string;
  warnings: string[];
}

/** Every quarter of an hour of a day, for the hour an animal came in (the field's own `step` of 15). */
const QUARTERS = Array.from({ length: 96 }, (_, i) => `${String(Math.floor(i / 4)).padStart(2, '0')}:${String((i % 4) * 15).padStart(2, '0')}`);

/**
 * Admitting an animal from the calendar's ward tab without leaving it — the
 * ward's own quick booking, as shared/quick-appointment.ts is the diary's. The
 * day clicked is the day it came in; what is left to ask is which animal, the
 * hour, why, and where and with whom, and the day it is expected out. A
 * stay's status is «in» by its own default, so it is not asked.
 *
 * «More details…» opens the full card with everything typed carried into it,
 * for the visit it belongs to, the care instructions and the rest. The vets
 * are handed in, the calendar holding them already; the animals and the cages
 * are the dropdowns' own lists.
 */
@Component({
  selector: 'app-quick-stay',
  imports: [Combobox, DatePicker],
  template: `
    <div class="dialog-backdrop" (click)="close()">
      <div #box class="dialog quick-book" role="dialog" aria-modal="true" aria-labelledby="quick-stay-title"
           (click)="$event.stopPropagation()" (keydown.tab)="trap($event)" (keydown.shift.tab)="trap($event)">
        <div class="dialog-text">
          <h2 class="h5" id="quick-stay-title">{{ i18n.t('New Hospitalization') }} · {{ date() }}</h2>
          @if (errors().length) {
            <div class="alert alert-danger">
              <ul class="mb-0">
                @for (e of errors(); track $index) {
                  <li>{{ i18n.t(e) }}</li>
                }
              </ul>
            </div>
          }
          <div class="quick-fields">
            <div>
              <label class="form-label" for="quick-stay-patient">{{ meta.fieldLabel('hospitalizations', 'patient_id') }} <span class="text-danger">*</span></label>
              <app-combobox inputId="quick-stay-patient" [options]="patients()" [required]="true"
                            [value]="patient()" (valueChange)="patient.set($event)" />
              @if (owner(); as info) {
                <div class="form-text parent-info">
                  {{ info.label }}@for (c of info.contact; track $index) { · {{ c }} }
                </div>
              }
            </div>
            <div>
              <label class="form-label" for="quick-stay-time">{{ meta.fieldLabel('hospitalizations', 'admitted_at') }} — {{ i18n.t('Time') }}</label>
              <select class="form-select" id="quick-stay-time" (change)="time.set($any($event.target).value)">
                @for (t of quarters; track t) {
                  <option [value]="t" [selected]="t === time()">{{ t }}</option>
                }
              </select>
            </div>
            <div>
              <label class="form-label" for="quick-stay-reason">{{ meta.fieldLabel('hospitalizations', 'reason') }} <span class="text-danger">*</span></label>
              <input class="form-control" id="quick-stay-reason" type="text" autocomplete="off" required
                     [value]="reason()" (input)="reason.set($any($event.target).value)">
            </div>
            <div>
              <label class="form-label" for="quick-stay-cage">{{ meta.fieldLabel('hospitalizations', 'cage_id') }}</label>
              <select class="form-select" id="quick-stay-cage" (change)="cage.set($any($event.target).value)">
                <option value="">—</option>
                @for (c of cages(); track c.id) {
                  <option [value]="c.id" [selected]="c.id === cage()">{{ c.label }}</option>
                }
              </select>
            </div>
            <div>
              <label class="form-label" for="quick-stay-vet">{{ meta.fieldLabel('hospitalizations', 'veterinarian_id') }}</label>
              <select class="form-select" id="quick-stay-vet" (change)="vet.set($any($event.target).value)">
                <option value="">—</option>
                @for (v of vets(); track v.id) {
                  <option [value]="v.id" [selected]="v.id === vet()">{{ v.label }}</option>
                }
              </select>
            </div>
            <div>
              <label class="form-label" for="quick-stay-out">{{ meta.fieldLabel('hospitalizations', 'expected_discharge') }}</label>
              <app-date-picker inputId="quick-stay-out" [min]="date()" [value]="expected()" (valueChange)="expected.set($event)" />
            </div>
          </div>
        </div>
        <div class="dialog-actions">
          <button type="button" class="btn btn-link quick-more me-auto px-0" (click)="openCard()">{{ i18n.t('More details…') }}</button>
          <button #cancel type="button" class="btn btn-outline-secondary" (click)="close()">{{ i18n.t('Cancel') }}</button>
          <button type="button" class="btn btn-primary" [disabled]="saving() || !ready()" (click)="save()">
            {{ saving() ? i18n.t('Saving…') : i18n.t('Save') }}
          </button>
        </div>
      </div>
    </div>
  `,
})
export class QuickStay {
  protected i18n = inject(I18n);
  protected meta = inject(Meta);
  private api = inject(Api);

  /** The day clicked, "YYYY-MM-DD": the day the animal came in. */
  readonly date = input.required<string>();
  /** The calendar's own list of vets. */
  readonly vets = input<Option[]>([]);

  readonly admitted = output<Admitted>();
  readonly closed = output<void>();
  /** The full card instead, with what has been typed so far. */
  readonly details = output<Record<string, string>>();

  protected readonly quarters = QUARTERS;
  protected patients = signal<Option[]>([]);
  protected cages = signal<Option[]>([]);
  protected patient = signal<string | null>(null);
  protected time = signal('09:00');
  protected reason = signal('');
  protected cage = signal('');
  protected vet = signal('');
  protected expected = signal<string | null>(null);
  protected saving = signal(false);
  protected errors = signal<string[]>([]);

  private box = viewChild<ElementRef<HTMLElement>>('box');
  private cancel = viewChild<ElementRef<HTMLButtonElement>>('cancel');
  private returnFocus: HTMLElement | null = null;

  protected owner = computed(() => this.patients().find(o => o.id === this.patient())?.info ?? null);
  /** The two the server requires besides the day: the animal and why. */
  protected ready = computed(() => !!this.patient() && !!this.reason().trim());

  constructor() {
    this.meta.optionsFor('patients').then(o => this.patients.set(o));
    this.meta.optionsFor('cages').then(o => this.cages.set(o));
    effect(() => {
      // Today: the quarter of an hour just gone, which is when it came in.
      // Another day: the morning, as the ward's «+ New» button says.
      const now = new Date();
      const today = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
      this.time.set(this.date() === today
        ? QUARTERS[now.getHours() * 4 + Math.floor(now.getMinutes() / 15)]
        : '09:00');
    });
    effect(() => {
      const cancel = this.cancel();
      if (cancel && !this.returnFocus) {
        this.returnFocus = document.activeElement as HTMLElement | null;
        document.getElementById('quick-stay-patient')?.focus({ preventScroll: true });
      }
    });
  }

  protected close(): void {
    this.returnFocus?.focus?.();
    this.returnFocus = null;
    this.closed.emit();
  }

  /** What a stay is made of here, shared by the save and by the full card. */
  private values(): Record<string, string> {
    const values: Record<string, string> = { admitted_at: `${this.date()}T${this.time()}`, status: 'in' };
    if (this.patient()) values['patient_id'] = this.patient()!;
    if (this.reason().trim()) values['reason'] = this.reason().trim();
    if (this.cage()) values['cage_id'] = this.cage();
    if (this.vet()) values['veterinarian_id'] = this.vet();
    if (this.expected()) values['expected_discharge'] = this.expected()!;

    return values;
  }

  protected openCard(): void {
    this.returnFocus = null;
    this.details.emit(this.values());
  }

  protected async save(): Promise<void> {
    if (this.saving() || !this.ready()) return;
    this.saving.set(true);
    this.errors.set([]);
    try {
      const r = await this.api.post<{ message: string; warnings?: string[] }>('records/hospitalizations', this.values());
      this.meta.invalidate('hospitalizations');
      this.returnFocus = null;
      this.admitted.emit({ message: r.message, warnings: r.warnings ?? [] });
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.saving.set(false);
    }
  }

  @HostListener('document:keydown.escape')
  protected escape(): void {
    this.close();
  }

  /** Tab stays inside, over the boxes and then the buttons (the dialog's own manners). */
  protected trap(event: Event): void {
    const stops = [...(this.box()?.nativeElement.querySelectorAll<HTMLElement>('input, select, button') ?? [])]
      .filter(el => !(el as HTMLButtonElement).disabled);
    if (!stops.length) return;
    const back = (event as KeyboardEvent).shiftKey;
    const at = stops.indexOf(document.activeElement as HTMLElement);
    event.preventDefault();
    stops[(at + (back ? -1 : 1) + stops.length) % stops.length].focus();
  }
}
