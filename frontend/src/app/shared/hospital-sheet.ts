import { Component, ElementRef, computed, effect, inject, input, signal, untracked, viewChild } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { Meta, Option } from '../core/meta';

/** One line of the sheet, as the API hands it back. */
interface SheetRow {
  sheet_id: string;
  checked_at: string;
  temperature_c: string | null;
  pulse_bpm: string | null;
  respiration_bpm: string | null;
  spo2_pct: string | null;
  food: string | null;
  given: string | null;
  veterinarian_id: string | null;
}

/**
 * The monitoring sheet of a stay, on its own card: every check so far, newest
 * first, and one row to write the next one in.
 *
 * It **saves its own rows** through `records/hospital_entries`, the way
 * shared/charges.ts does and for the same kind of reason: a sheet is filled in
 * several times a day by whoever is in the ward, so it cannot wait for the
 * card around it to be saved — and a line is a record of its own moment, not a
 * field of the stay.
 *
 * The row writes the **common** half of a check — the hour, the temperature,
 * the pulse, the breathing, the oxygen saturation [239], what it ate, what was
 * given and by whom — which is what a nurse walking the cages has in their
 * head, the probe already on the animal. Everything else of a line
 * (its weight, urine, faeces and notes) is on the line's own card, which its
 * hour links to, and that is also where one is corrected or deleted.
 *
 * Every label and every option comes from the table definitions
 * (`meta.fieldLabel`, `meta.enumLabel`), so this file has no words of its own
 * to translate twice.
 */
@Component({
  selector: 'app-hospital-sheet',
  imports: [RouterLink],
  template: `
    <div class="card card-body mb-3 ward-sheet">
      <h2 class="h5">
        {{ meta.tableLabel('hospital_entries') }}
        @if (rows().length) { <small class="muted">({{ rows().length }})</small> }
      </h2>

      @if (rows().length) {
        <div class="data-table table-responsive">
          <table class="table table-sm align-middle mb-0">
            <thead><tr>
              <th>{{ label('checked_at') }}</th>
              <th>{{ label('temperature_c') }}</th>
              <th class="d-none d-lg-table-cell">{{ label('pulse_bpm') }}</th>
              <th class="d-none d-xl-table-cell">{{ label('respiration_bpm') }}</th>
              <th class="d-none d-xl-table-cell">{{ label('spo2_pct') }}</th>
              <th class="d-none d-md-table-cell">{{ label('food') }}</th>
              <th>{{ label('given') }}</th>
              <th class="d-none d-lg-table-cell">{{ label('veterinarian_id') }}</th>
            </tr></thead>
            <tbody>
              @for (r of rows(); track r.sheet_id) {
                <tr>
                  <!-- The hour opens the line's own card: the rest of it is read,
                       corrected and deleted there, as every record in the app is. -->
                  <td class="nowrap">
                    <a [routerLink]="['/records/hospital_entries', r.sheet_id]"
                       [queryParams]="{ return: returnTo() }">{{ minute(r.checked_at) }}</a>
                  </td>
                  <td>{{ r.temperature_c }}</td>
                  <td class="d-none d-lg-table-cell">{{ r.pulse_bpm }}</td>
                  <td class="d-none d-xl-table-cell">{{ r.respiration_bpm }}</td>
                  <td class="d-none d-xl-table-cell">{{ r.spo2_pct }}</td>
                  <td class="d-none d-md-table-cell">{{ option('food', r.food) }}</td>
                  <td>{{ r.given }}</td>
                  <td class="d-none d-lg-table-cell">{{ vetName(r.veterinarian_id) }}</td>
                </tr>
              }
            </tbody>
          </table>
        </div>
      } @else {
        <p class="muted mb-2">{{ i18n.t('Nothing on the sheet yet.') }}</p>
      }

      <!-- Writing the next check. The hour opens on now, to the step the table
           keeps, and the day is today: a line written for another day is one
           the card itself can move.

           Every box is **named by its own placeholder** and nothing else — a
           row of nine labels over nine boxes would be taller than the
           sheet it writes into — so each one is as wide as that word in the
           longest language the app speaks, and the row wraps rather than
           squeezing them (the .sheet-row rules in styles.css). «Αναπνοές
           (/min)» in the five rems a three-digit number needs read «Αναπ…». -->
      <div class="sheet-row mt-3">
        <select class="form-select s-time" [attr.aria-label]="label('checked_at')"
                (change)="time.set($any($event.target).value)">
          @for (t of times(); track t) {
            <option [value]="t" [selected]="t === time()">{{ t }}</option>
          }
        </select>
        <input #firstBox class="form-control s-temp" type="text" inputmode="decimal" maxlength="4"
               [attr.aria-label]="label('temperature_c')" [placeholder]="label('temperature_c')"
               [value]="temperature()" (input)="temperature.set($any($event.target).value)">
        <input class="form-control s-pulse" type="number" inputmode="numeric" min="0" max="400" step="1"
               [attr.aria-label]="label('pulse_bpm')" [placeholder]="label('pulse_bpm')"
               [value]="pulse()" (input)="pulse.set($any($event.target).value)">
        <input class="form-control s-resp" type="number" inputmode="numeric" min="0" max="300" step="1"
               [attr.aria-label]="label('respiration_bpm')" [placeholder]="label('respiration_bpm')"
               [value]="respiration()" (input)="respiration.set($any($event.target).value)">
        <input class="form-control s-spo2" type="number" inputmode="numeric" min="0" max="100" step="1"
               [attr.aria-label]="label('spo2_pct')" [placeholder]="label('spo2_pct')"
               [value]="spo2()" (input)="spo2.set($any($event.target).value)">
        <select class="form-select s-food" [attr.aria-label]="label('food')" (change)="food.set($any($event.target).value)">
          <option value="">{{ label('food') }}</option>
          @for (code of foodCodes(); track code) {
            <option [value]="code" [selected]="code === food()">{{ option('food', code) }}</option>
          }
        </select>
        <input class="form-control s-given" type="text" maxlength="255" [attr.aria-label]="label('given')"
               [placeholder]="label('given')" [value]="given()" (input)="given.set($any($event.target).value)">
        <select class="form-select s-by" [attr.aria-label]="label('veterinarian_id')" (change)="vet.set($any($event.target).value)">
          <option value="">{{ label('veterinarian_id') }}</option>
          @for (v of vets(); track v.id) {
            <option [value]="v.id" [selected]="v.id === vet()">{{ v.label }}</option>
          }
        </select>
        <button type="button" class="btn btn-outline-secondary" [disabled]="!canAdd() || busy()"
                (click)="add()">+ {{ i18n.t('Add an entry') }}</button>
      </div>

      @if (errors().length) {
        <div class="alert alert-danger mt-3 mb-0"><ul class="mb-0">@for (e of errors(); track e) { <li>{{ e }}</li> }</ul></div>
      }
    </div>
  `,
})
export class HospitalSheet {
  protected i18n = inject(I18n);
  protected meta = inject(Meta);
  private api = inject(Api);
  private flash = inject(Flash);

  /** The saved stay whose sheet this is. */
  readonly stayId = input.required<string>();
  /** Where a line's own card comes back to (this card). */
  readonly returnTo = input('');
  /**
   * Opened from the cage's code [449]: the reader is standing at the cage to
   * write the next check, so once the lines are in, the page goes to the row
   * that writes it and the temperature's box takes the keyboard — once, not
   * again after every line added.
   */
  readonly startHere = input(false);
  private firstBox = viewChild<ElementRef<HTMLInputElement>>('firstBox');
  private started = false;

  protected rows = signal<SheetRow[]>([]);
  protected vets = signal<Option[]>([]);
  protected errors = signal<string[]>([]);
  protected busy = signal(false);

  protected time = signal(nowToStep(this.step()));
  protected temperature = signal('');
  protected pulse = signal('');
  protected respiration = signal('');
  protected spo2 = signal('');
  protected food = signal('');
  protected given = signal('');
  /** Kept between lines: the same hand usually writes several in a row. */
  protected vet = signal('');

  /** The hours of the day, every `step` minutes — the whole day: a ward is awake at 04:00. */
  protected times = computed(() => {
    const step = this.step();
    const out: string[] = [];
    for (let min = 0; min < 24 * 60; min += step) {
      out.push(hhmm(min));
    }
    // The hour a line was being written at, where the step has moved past it.
    return out.includes(this.time()) ? out : [...out, this.time()].sort();
  });

  /** Something was looked at: a line with nothing on it says nothing. */
  protected canAdd = computed(() => [this.temperature(), this.pulse(), this.respiration(), this.spo2(),
    this.food(), this.given()].some(v => v.trim() !== ''));

  constructor() {
    this.meta.optionsFor('veterinarians').then(o => this.vets.set(o));
    effect(() => {
      const id = this.stayId();
      untracked(() => this.load(id));
    });
  }

  /** The field's own title, out of the table definitions. */
  protected label(field: string): string {
    return this.meta.fieldLabel('hospital_entries', field);
  }

  protected foodCodes(): string[] {
    return Object.keys(this.meta.table('hospital_entries')?.fields['food']?.options ?? {});
  }

  /** An option's label in the reader's language, '' for a line that says nothing. */
  protected option(field: string, code: string | null): string {
    const f = this.meta.table('hospital_entries')?.fields[field];
    return f && code ? this.meta.enumLabel(f, code) : '';
  }

  protected vetName(id: string | null): string {
    return id ? (this.vets().find(v => v.id === id)?.label ?? id) : '';
  }

  /** A stored time as the sheet reads it: the hour, and the day only where it is another one. */
  protected minute(value: string): string {
    const [day, time] = [value.slice(0, 10), value.slice(11, 16)];
    return day === today() ? time : `${day} ${time}`;
  }

  private step(): number {
    return this.meta.table('hospital_entries')?.fields['checked_at']?.step ?? 15;
  }

  /** The lines, in the background: this is part of a card, not the page. */
  private async load(stay: string): Promise<void> {
    const r = await this.api.get<{ data: SheetRow[] }>('records/hospital_entries',
      { stay_id: stay, limit: 100, sort: 'checked_at', dir: 'desc' }, true);
    if (this.stayId() !== stay) return; // the card moved on while that was in flight
    this.rows.set(r.data);
    if (this.startHere() && !this.started) {
      this.started = true;
      // After the rows are drawn, or the box moves down under them as they arrive.
      setTimeout(() => {
        const box = this.firstBox()?.nativeElement;
        box?.scrollIntoView({ block: 'center' });
        box?.focus({ preventScroll: true });
      });
    }
  }

  protected async add(): Promise<void> {
    if (!this.canAdd() || this.busy()) return;
    this.busy.set(true);
    this.errors.set([]);
    try {
      const r = await this.api.post<{ message: string }>('records/hospital_entries', {
        stay_id: this.stayId(),
        checked_at: `${today()} ${this.time()}`,
        temperature_c: this.temperature(),
        pulse_bpm: this.pulse(),
        respiration_bpm: this.respiration(),
        spo2_pct: this.spo2(),
        food: this.food(),
        given: this.given().trim(),
        veterinarian_id: this.vet(),
      });
      this.flash.next(r.message);
      // The hour moves on to now and the hand stays as it was; everything the
      // next check will have its own figures for is emptied.
      this.time.set(nowToStep(this.step()));
      this.temperature.set('');
      this.pulse.set('');
      this.respiration.set('');
      this.spo2.set('');
      this.food.set('');
      this.given.set('');
      await this.load(this.stayId());
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.busy.set(false);
    }
  }
}

function hhmm(minutes: number): string {
  return `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
}

/** Now, back to the last step: 09:37 with a quarter-hour step is 09:30. */
function nowToStep(step: number): string {
  const now = new Date();
  return hhmm(Math.floor((now.getHours() * 60 + now.getMinutes()) / step) * step);
}

function today(): string {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}
