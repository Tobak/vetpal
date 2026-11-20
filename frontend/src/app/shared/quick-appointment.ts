import { Component, ElementRef, HostListener, computed, effect, inject, input, output, signal, viewChild } from '@angular/core';
import { Api, apiErrors } from '../core/api';
import { I18n } from '../core/i18n';
import { Meta, Option } from '../core/meta';
import { Combobox } from './combobox';

/** What was saved, and anything worth saying about it (a room booked twice over). */
export interface Booked {
  message: string;
  warnings: string[];
  /** The appointment's own code, for a caller that has to say what became of what. */
  id: string;
  /** Its vet and its start, for offering to invite the vet [434]. */
  vet: string | null;
  start: string;
}

/**
 * Booking from the calendar without leaving it: the slot that was clicked
 * knows the day and the hour, so all that is left to ask is whose appointment
 * it is, what for, and with whom — four boxes over the week rather than a page
 * change to the whole card and a `?return=` back.
 *
 * It asks the little that a booking needs and no more; «More details…» opens
 * the full card with everything typed so far carried into it, for the times,
 * the status and the rest. The end time is deliberately **not** sent: a
 * booking without one is held for half an hour, which is exactly what the
 * calendar draws for it, so the one place that rule lives stays the server's.
 *
 * The vets and the rooms are handed in rather than fetched: the calendar has
 * them already, and a dialog that opens on a click should not wait for a
 * request to draw its boxes.
 */
@Component({
  selector: 'app-quick-appointment',
  imports: [Combobox],
  template: `
    <div class="dialog-backdrop" (click)="close()">
      <div #box class="dialog quick-book" role="dialog" aria-modal="true" aria-labelledby="quick-book-title"
           (click)="$event.stopPropagation()" (keydown.tab)="trap($event)" (keydown.shift.tab)="trap($event)">
        <div class="dialog-text">
          <h2 class="h5" id="quick-book-title">{{ i18n.t('New appointment at %s', when()) }}</h2>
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
              <label class="form-label" for="quick-patient">{{ meta.fieldLabel('appointments', 'patient_id') }} <span class="text-danger">*</span></label>
              <app-combobox inputId="quick-patient" [options]="patients()" [required]="true"
                            [value]="patient()" (valueChange)="patient.set($event)" />
              <!-- Whose it is, under the box, as every patient box in the app shows it. -->
              @if (owner(); as info) {
                <div class="form-text parent-info">
                  {{ info.label }}@for (c of info.contact; track $index) { · {{ c }} }
                </div>
              }
            </div>
            <div>
              <label class="form-label" for="quick-reason">{{ meta.fieldLabel('appointments', 'reason') }}</label>
              <input class="form-control" id="quick-reason" type="text" autocomplete="off"
                     [value]="reason()" (input)="reason.set($any($event.target).value)">
            </div>
            <div>
              <label class="form-label" for="quick-vet">{{ meta.fieldLabel('appointments', 'veterinarian_id') }}</label>
              <select class="form-select" id="quick-vet" (change)="vet.set($any($event.target).value)">
                <option value="">—</option>
                @for (v of vets(); track v.id) {
                  <option [value]="v.id" [selected]="v.id === vet()">{{ v.label }}</option>
                }
              </select>
            </div>
            <!-- Only where there is more than one room to choose between: with one,
                 an empty box takes it and the calendar says nothing about rooms. -->
            @if (rooms().length > 1) {
              <div>
                <label class="form-label" for="quick-room">{{ meta.fieldLabel('appointments', 'room_id') }}</label>
                <select class="form-select" id="quick-room" (change)="room.set($any($event.target).value)">
                  @for (r of rooms(); track r.id) {
                    <option [value]="r.id" [selected]="r.id === room()">{{ r.label }}</option>
                  }
                </select>
              </div>
            }
          </div>
        </div>
        <div class="dialog-actions">
          <button type="button" class="btn btn-link quick-more me-auto px-0" (click)="openCard()">{{ i18n.t('More details…') }}</button>
          <button #cancel type="button" class="btn btn-outline-secondary" (click)="close()">{{ i18n.t('Cancel') }}</button>
          <button type="button" class="btn btn-primary" [disabled]="saving() || !patient()" (click)="book()">
            {{ saving() ? i18n.t('Saving…') : i18n.t('Book') }}
          </button>
        </div>
      </div>
    </div>
  `,
})
export class QuickAppointment {
  protected i18n = inject(I18n);
  protected meta = inject(Meta);
  private api = inject(Api);

  /** The slot that was clicked: "YYYY-MM-DD" and "HH:mm". */
  readonly date = input.required<string>();
  readonly time = input.required<string>();
  /** The lists the calendar already holds, and what it is narrowed to. */
  readonly vets = input<Option[]>([]);
  readonly rooms = input<Option[]>([]);
  readonly forVet = input('');
  readonly forRoom = input('');
  /**
   * What the dialog opens already knowing, where something else sent the
   * clinic here: an owner's appointment request carries the animal and what
   * it is about (pages/dashboard-page.ts → the calendar). Empty otherwise,
   * which is every booking made from the grid itself.
   */
  readonly forPatient = input('');
  readonly forReason = input('');

  readonly booked = output<Booked>();
  readonly closed = output<void>();
  /** The full card instead, with what has been typed so far. */
  readonly details = output<Record<string, string>>();

  protected patients = signal<Option[]>([]);
  protected patient = signal<string | null>(null);
  protected reason = signal('');
  protected vet = signal('');
  protected room = signal('');
  protected saving = signal(false);
  protected errors = signal<string[]>([]);

  private box = viewChild<ElementRef<HTMLElement>>('box');
  private cancel = viewChild<ElementRef<HTMLButtonElement>>('cancel');
  private returnFocus: HTMLElement | null = null;

  protected when = computed(() => `${this.date()} ${this.time()}`);
  /** The chosen pet's owner and their contact details, off the option itself. */
  protected owner = computed(() => this.patients().find(o => o.id === this.patient())?.info ?? null);

  constructor() {
    this.meta.optionsFor('patients').then(o => this.patients.set(o));
    effect(() => {
      // What the calendar is narrowed to is what is being booked into.
      this.vet.set(this.forVet());
      this.room.set(this.forRoom() || this.rooms().map(r => r.id).sort()[0] || '');
    });
    effect(() => {
      // And what an owner's request already answered, where one sent us here.
      if (this.forPatient()) this.patient.set(this.forPatient());
      if (this.forReason()) this.reason.set(this.forReason());
    });
    effect(() => {
      const cancel = this.cancel();
      if (cancel && !this.returnFocus) {
        this.returnFocus = document.activeElement as HTMLElement | null;
        // The pet is the question; everything else has an answer already.
        // Nothing is scrolled to put the cursor in it [221]: the dialog is
        // centred, and on a phone the one thing a browser would move is the
        // page under the backdrop.
        document.getElementById('quick-patient')?.focus({ preventScroll: true });
      }
    });
  }

  protected close(): void {
    this.returnFocus?.focus?.();
    this.returnFocus = null;
    this.closed.emit();
  }

  /** What a booking is made of, shared by the save and by the full card. */
  private values(): Record<string, string> {
    const values: Record<string, string> = { start_time: `${this.date()}T${this.time()}`, status: 'scheduled' };
    if (this.patient()) values['patient_id'] = this.patient()!;
    if (this.reason().trim()) values['reason'] = this.reason().trim();
    if (this.vet()) values['veterinarian_id'] = this.vet();
    if (this.room()) values['room_id'] = this.room();

    return values;
  }

  protected openCard(): void {
    this.returnFocus = null;
    this.details.emit(this.values());
  }

  protected async book(): Promise<void> {
    if (this.saving() || !this.patient()) return;
    this.saving.set(true);
    this.errors.set([]);
    try {
      const r = await this.api.post<{ message: string; warnings?: string[]; data: { appointment_id: string } }>(
        'records/appointments', this.values());
      this.meta.invalidate('appointments');
      this.returnFocus = null;
      const values = this.values();
      this.booked.emit({ message: r.message, warnings: r.warnings ?? [], id: r.data.appointment_id,
        vet: values['veterinarian_id'] ?? null, start: values['start_time'] });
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
