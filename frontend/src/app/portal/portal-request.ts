import { Component, ElementRef, HostListener, computed, effect, inject, input, output, signal, viewChild } from '@angular/core';
import { Api, apiErrors } from '../core/api';
import { I18n } from '../core/i18n';
import { PARTS, PART_WORDS, URGENCIES, URGENCY_WORDS, wordFor } from '../shared/request-words';
import { PortalPet, PortalRequest } from './portal-data';

/**
 * «Ζητήστε ραντεβού» — an owner asking their clinic for an appointment.
 *
 * **It asks for a day and a part of the day, and never for an hour.** That is
 * the whole design of the thing and not a corner cut: VetPal keeps one set of
 * clinic hours for every practice (08:00–20:00, the Registry's own), and has
 * no opening days, no holidays, no vet schedules and no stored appointment
 * length. A grid of free slots would therefore be a guess drawn as a fact —
 * and the only honest version of one would show a client exactly when their
 * vet is empty. So the owner says which day would suit and whether the
 * morning or the evening is better, and the clinic books the time.
 *
 * Which is also what the thing **is**. Nothing here books anything: the
 * portal reads a clinic's records and writes none of them, and a request is
 * an ask the practice is free to decline. The line under the buttons says so
 * in as many words, because the wording has to match the behaviour (SKILLS
 * §4) — nowhere in this dialog does the word «booked» appear.
 *
 * The parts of the day are the server's own codes, named by the Registry's
 * labels through the dictionaries, so the words here and the hours the
 * calendar offers cannot drift apart.
 */
@Component({
  selector: 'app-portal-request',
  template: `
    <div class="dialog-backdrop" (click)="close()">
      <div #box class="dialog portal-ask-dialog" role="dialog" aria-modal="true" aria-labelledby="ask-title"
           (click)="$event.stopPropagation()" (keydown.tab)="trap($event)" (keydown.shift.tab)="trap($event)">
        <div class="dialog-text">
          <h2 class="h5" id="ask-title">{{ i18n.t('Request an appointment') }}</h2>

          @if (errors().length) {
            <div class="alert alert-danger"><ul class="mb-0">
              @for (e of errors(); track $index) { <li>{{ i18n.t(e) }}</li> }
            </ul></div>
          }

          <div class="ask-fields">
            <!-- One animal: the page it was opened from already says which, so
                 the box is a box only where the owner has more than one here. -->
            @if (pets().length > 1) {
              <div>
                <label class="form-label" for="ask-pet">{{ i18n.t('Animal') }} <span class="text-danger">*</span></label>
                <select class="form-select" id="ask-pet" (change)="pick($any($event.target).value)">
                  @for (p of pets(); track p.clinic_id + p.id) {
                    <option [value]="key(p)" [selected]="key(p) === chosen()">{{ p.name }} — {{ clinicName(p.clinic_id) }}</option>
                  }
                </select>
              </div>
            } @else if (pet(); as only) {
              <p class="mb-0"><strong>{{ only.name }}</strong> <span class="muted">· {{ clinicName(only.clinic_id) }}</span></p>
            }

            <div>
              <label class="form-label" for="ask-day">{{ i18n.t('Preferred day') }} <span class="text-danger">*</span></label>
              <input class="form-control" id="ask-day" type="date" [min]="today" [max]="horizon"
                     [value]="day()" (input)="day.set($any($event.target).value)">
            </div>

            <fieldset>
              <legend class="form-label">{{ i18n.t('Part of the day') }}</legend>
              @for (p of PARTS; track p) {
                <div class="form-check">
                  <input class="form-check-input" type="radio" name="ask-part" [id]="'ask-part-' + p"
                         [checked]="part() === p" (change)="part.set(p)">
                  <label class="form-check-label" [for]="'ask-part-' + p">{{ i18n.t(wordFor(PART_WORDS, p)) }}</label>
                </div>
              }
            </fieldset>

            <div>
              <label class="form-label" for="ask-second">{{ i18n.t('Second choice') }}</label>
              <input class="form-control" id="ask-second" type="date" [min]="today" [max]="horizon"
                     [value]="second()" (input)="second.set($any($event.target).value)">
              <div class="form-text">{{ i18n.t('Another day that would suit, if the first one cannot be managed.') }}</div>
            </div>

            <fieldset>
              <legend class="form-label">{{ i18n.t('How soon') }}</legend>
              @for (u of URGENCIES; track u) {
                <div class="form-check">
                  <input class="form-check-input" type="radio" name="ask-urgency" [id]="'ask-urgency-' + u"
                         [checked]="urgency() === u" (change)="urgency.set(u)">
                  <label class="form-check-label" [for]="'ask-urgency-' + u">{{ i18n.t(wordFor(URGENCY_WORDS, u)) }}</label>
                </div>
              }
            </fieldset>

            <div>
              <label class="form-label" for="ask-reason">{{ i18n.t('Reason') }}</label>
              <input class="form-control" id="ask-reason" type="text" autocomplete="off" maxlength="255"
                     [value]="reason()" (input)="reason.set($any($event.target).value)">
            </div>
          </div>

          <!-- The promise this dialog can keep, and the only one. -->
          <p class="muted small mb-0 mt-3">{{ i18n.t('The clinic will confirm the time.') }}</p>
        </div>
        <div class="dialog-actions">
          <button #cancel type="button" class="btn btn-outline-secondary" (click)="close()">{{ i18n.t('Cancel') }}</button>
          <button type="button" class="btn btn-primary" [disabled]="sending() || !pet() || !day()" (click)="send()">
            {{ sending() ? i18n.t('Saving…') : i18n.t('Send the request') }}
          </button>
        </div>
      </div>
    </div>
  `,
})
export class PortalRequestDialog {
  protected i18n = inject(I18n);
  private api = inject(Api);

  /** The animals it may be asked about: one pet's page hands one, the first page hands all. */
  readonly pets = input.required<PortalPet[]>();
  /** The practices by id, so a pet can be named with whose records it is in. */
  readonly clinics = input<Record<number, string>>({});

  /**
   * The ask went: the server's own sentence and the row it wrote. The
   * sentence is the **server's** and is never written again here — it is
   * already in the reader's language (backend/lang/*.json), and it is the
   * one place that promises a confirmation rather than a booking, so there
   * must not be a second copy of it to drift.
   */
  readonly asked = output<{ message: string; data: PortalRequest }>();
  readonly closed = output<void>();

  /**
   * The server's own codes, in the order an owner reads them, with the
   * Registry's labels beside each — `shared/request-words.ts`, the one place
   * that names them [203], so the labels are the English strings /api/meta
   * would hand over and go through the dictionaries like any other.
   */
  protected readonly PARTS = PARTS;
  protected readonly PART_WORDS = PART_WORDS;

  protected readonly URGENCIES = URGENCIES;
  protected readonly URGENCY_WORDS = URGENCY_WORDS;
  protected readonly wordFor = wordFor;

  /** Today and the horizon the server keeps (AppointmentRequestService::HORIZON_DAYS). */
  protected readonly today = isoDay(0);
  protected readonly horizon = isoDay(180);

  protected chosen = signal('');
  protected day = signal('');
  protected second = signal('');
  protected part = signal<string>('any');
  protected urgency = signal<string>('whenever');
  protected reason = signal('');
  protected sending = signal(false);
  protected errors = signal<string[]>([]);

  private box = viewChild<ElementRef<HTMLElement>>('box');
  private cancel = viewChild<ElementRef<HTMLButtonElement>>('cancel');
  private returnFocus: HTMLElement | null = null;

  /** The animal being asked about: the one chosen, else the only one there is. */
  protected pet = computed(() => {
    const pets = this.pets();

    return pets.find(p => this.key(p) === this.chosen()) ?? pets[0] ?? null;
  });

  constructor() {
    effect(() => {
      const first = this.pets()[0];
      if (first && !this.chosen()) {
        this.chosen.set(this.key(first));
      }
    });
    effect(() => {
      const cancel = this.cancel();
      if (cancel && !this.returnFocus) {
        this.returnFocus = document.activeElement as HTMLElement | null;
        // The day is the question; everything else has an answer already —
        // and nothing is scrolled to reach it [221], the dialog being centred
        // and taller than a phone, so a browser revealing the box would have
        // scrolled the card past its own title.
        document.getElementById('ask-day')?.focus({ preventScroll: true });
      }
    });
  }

  /** A pet is one practice's record, so its key is the pair and never the code. */
  protected key(pet: PortalPet): string {
    return `${pet.clinic_id}:${pet.id}`;
  }

  protected clinicName(id: number): string {
    return this.clinics()[id] ?? '';
  }

  protected pick(key: string): void {
    this.chosen.set(key);
  }

  protected close(): void {
    this.returnFocus?.focus?.();
    this.returnFocus = null;
    this.closed.emit();
  }

  protected async send(): Promise<void> {
    const pet = this.pet();
    if (this.sending() || !pet || !this.day()) return;
    this.sending.set(true);
    this.errors.set([]);
    try {
      const r = await this.api.post<{ message: string; data: PortalRequest }>(
        `portal/pets/${pet.clinic_id}/${encodeURIComponent(pet.id)}/request`, {
          preferred_date: this.day(),
          second_date: this.second() || null,
          part_of_day: this.part(),
          urgency: this.urgency(),
          reason: this.reason().trim(),
        });
      this.returnFocus = null;
      this.asked.emit(r);
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.sending.set(false);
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

/** A day n days from today, as the date boxes want it. */
function isoDay(days: number): string {
  const at = new Date();
  at.setDate(at.getDate() + days);

  return `${at.getFullYear()}-${String(at.getMonth() + 1).padStart(2, '0')}-${String(at.getDate()).padStart(2, '0')}`;
}
