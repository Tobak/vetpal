import { Component, DestroyRef, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { Flash, safeReturn } from '../core/flash';
import { Dialog } from '../core/dialog';
import { RecordDelete } from '../core/record-delete';
import { I18n } from '../core/i18n';
import { FieldMeta, Meta, Option } from '../core/meta';
import { NotifyOff } from '../core/notify-off';
import { Combobox } from '../shared/combobox';
import { CurrentMedications } from '../shared/current-medications';
import { DatePicker } from '../shared/date-picker';
import { PetGovSummary } from '../shared/pet-gov-summary';
import { WeightChart } from '../shared/weight-chart';
import { Attachments } from '../shared/attachments';
import { Icon } from '../shared/icons';
import { PatientPhoto } from '../shared/patient-photo';
import { NotifyCard } from '../shared/notify-card';
import { Charges } from '../shared/charges';
import { RecordTable } from '../shared/record-table';
import { Section } from '../shared/section';
import { MaterialRow, VisitMaterials } from '../shared/visit-materials';

type Values = Record<string, string | null>;

/** What a save answers with: what was done, and what is worth saying about it. */
interface Saved {
  message: string;
  warnings?: string[];
}

/**
 * How often an open card with an address waiting to be confirmed asks whether
 * the owner has answered. It is the one thing on a card that changes without
 * anybody at the clinic touching it — the owner follows the link in their own
 * time, often while the clinic is on the phone to them — so it is worth
 * asking, and worth asking no more than this.
 */
const CONFIRM_POLL_MS = 15_000;

/**
 * /records/:table/new and /records/:table/:id — the form, built from the
 * table's metadata. A new record can be pre-filled from the URL (e.g.
 * ?patient_id=P001 or a calendar slot's &start_time=…); after saving, the
 * app returns to ?return=… An existing record also lists its related records;
 * a patient's card has their photo and files, a visit its own files. A visit's form also
 * edits the materials used in it, saved together (POST/PUT /api/visits).
 * A species or breed can be merged into another (a duplicate: GET/POST /api/merge/…).
 */
@Component({
  selector: 'app-edit-page',
  imports: [RouterLink, Combobox, DatePicker, Icon, NotifyCard, RecordTable, Section, Attachments, PatientPhoto, VisitMaterials, CurrentMedications,
    PetGovSummary, WeightChart, Charges],
  templateUrl: './edit-page.html',
})
export class EditPage {
  protected meta = inject(Meta);
  protected i18n = inject(I18n);
  private api = inject(Api);
  private destroy = inject(DestroyRef);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private flash = inject(Flash);
  private deleter = inject(RecordDelete);
  private dialog = inject(Dialog);
  private off = inject(NotifyOff);

  private params = toSignal(this.route.paramMap, { requireSync: true });
  private query = toSignal(this.route.queryParamMap, { requireSync: true });

  protected table = computed(() => this.params().get('table') ?? '');
  protected id = computed(() => this.params().get('id'));
  protected isNew = computed(() => this.id() === null);
  protected m = computed(() => this.meta.table(this.table())!);
  /** The form's fields; one with only_if only while the other field has that value (a sterilization date once "sterilized" is Yes). */
  protected fields = computed(() => Object.entries(this.m().fields)
    .filter(([, f]) => !f.only_if || Object.entries(f.only_if)
      .every(([other, wanted]) => ([] as (string | null | undefined)[]).concat(wanted).includes(this.values()[other])))
    .map(([name, f]) => ({ name, f })));
  /**
   * The form in parts: the record's own fields first (under Details), then one
   * section per `section` the fields name, in the order those first appear.
   * A folding part says how many of its fields are filled in, so a folded one
   * still tells whether there is anything in it.
   *
   * **Details** folds only on a patient's card: that card has parts enough
   * (health, registry details, files, visits, appointments, reminders,
   * medications) to read as a list of headlines, while every other record is
   * little more than its own fields, and folding those away would leave a
   * card with nothing on it. `mustFill` then keeps a part holding an empty
   * required field open wherever it is: folded away, the browser refuses to
   * save without saying why. It waits for the record to arrive (`loaded`),
   * since until then every field looks empty — a patient's Details would
   * otherwise open for the moment the card takes to load and then fold itself
   * away in front of the reader.
   */
  protected groups = computed(() => {
    const sections = [...new Set(this.fields().map(fd => fd.f.section ?? ''))].sort((a, b) => (a ? 1 : 0) - (b ? 1 : 0));
    const loaded = this.isNew() || this.stored() !== null;
    return sections.map(section => {
      const fields = this.fields().filter(fd => (fd.f.section ?? '') === section);
      return {
        section,
        fields,
        folds: section !== '' || this.table() === 'patients',
        filled: fields.filter(fd => (this.values()[fd.name] ?? '') !== '').length,
        mustFill: loaded && fields.some(fd => fd.f.required && !this.values()[fd.name]),
      };
    });
  });
  protected returnUrl = computed(() => safeReturn(this.query().get('return'), `/records/${this.table()}`));
  /**
   * The same address as a parsed tree, for Cancel's link: a routerLink given
   * the bare string keeps the whole of it as one path, query and all, so
   * «/records/patients/P001?return=/…» would ask for a record called
   * «P001?return=/…» — and come back "Record not found".
   */
  protected returnLink = computed(() => this.router.parseUrl(this.returnUrl()));

  protected values = signal<Values>({});
  protected stored = signal<Values | null>(null);
  protected nextId = signal('');
  protected options = signal<Partial<Record<string, Option[]>>>({});
  protected errors = signal<string[]>([]);
  protected saving = signal(false);
  protected childTotals = signal<Partial<Record<string, number>>>({});
  /** A visit's materials, edited in its form. */
  protected materials = signal<MaterialRow[]>([]);
  protected isVisit = computed(() => this.table() === 'clinical_history');
  /** Reference records (species, breeds) that can be merged into this one's duplicate… or this one into another. */
  protected mergeOptions = signal<Option[]>([]);
  protected mergeInto = signal('');
  protected merging = signal(false);
  /** The confirmation link is being sent again (the owner's email address). */
  protected confirming = signal(false);

  /** A saved visit or appointment: its charges and the bill they make, on its own card. */
  protected billFor = computed(() => (!this.isNew() && (this.isVisit() || this.table() === 'appointments')
    ? { table: this.table(), id: this.id()! } : null));

  /**
   * This card's own address, for a record opened from it to come back to — the
   * bill's entry, say. Not returnUrl(), which is where *this* card goes when it
   * is done: following that would send the reader past the card they were
   * working on. The same thing childParams() passes a new child record.
   */
  protected cardUrl = computed(() => {
    this.params();
    this.query(); // the URL is what this is; recompute when it changes
    return this.router.url;
  });

  /**
   * The lists of related records a card leaves out, because the card already
   * has them in a better shape right above, or because they would be noise: a
   * visit's materials are in its form, its charges and its bill are in the bill
   * card, and a service would otherwise list every charge ever made from it.
   */
  private readonly hiddenChildren: Record<string, string[]> = {
    clinical_history: ['stock_usage', 'charges', 'ledger_entries'],
    appointments: ['charges', 'ledger_entries'],
    services: ['charges'],
  };

  /** Related lists, less the ones this card shows better itself. */
  protected children = computed(() => (this.isNew() ? [] : Object.entries(this.m().children)
    .filter(([table]) => !(this.hiddenChildren[this.table()] ?? []).includes(table))
    .map(([table, fk]) => ({ table, fk }))));
  /** Filter per related table, e.g. appointments → {patient_id: 'P001'} (one stable object each). */
  protected childFilters = computed(() => Object.fromEntries(this.children().map(ch => [ch.table, { [ch.fk]: this.id()! }])));
  /** A saved patient: their photo on the card. */
  protected photoFor = computed(() => (this.table() === 'patients' && !this.isNew() ? this.id() : null));
  /** Files: all of a saved patient's, or a saved visit's (of the patient it was saved with). */
  protected filesFor = computed(() => {
    if (this.isNew()) return null;
    if (this.table() === 'patients') return { patient: this.id()!, record: null };
    const patient = this.stored()?.['patient_id'];
    return this.table() === 'clinical_history' && patient ? { patient, record: this.id()! } : null;
  });
  /** A saved appointment: the date whose week the calendar should open on (it finds the Monday itself). */
  protected calendarWeek = computed(() => (this.table() === 'appointments' && !this.isNew()
    ? this.datePart(this.stored()?.['start_time'])
    : null));
  /**
   * A saved room: the calendar narrowed to it (`?room=W001`), the same button
   * an appointment's card carries — from the other end. This week, since a
   * room is a place and not a date; and it is offered even to a clinic with
   * the one room, where the calendar then draws no room list, because the
   * week it opens is the same week either way.
   */
  protected calendarRoom = computed(() => (this.table() === 'rooms' && !this.isNew() ? this.id() : null));
  protected title = computed(() => this.i18n.t((this.isNew() ? 'New ' : 'Edit ') + this.m().singular));
  /**
   * A saved record the owner can be told about (an appointment): the card
   * carries the same SMS and email buttons as the calendar and the dashboard,
   * so the owner can be written to from the record itself. A new one has
   * nothing to send about yet, and no id to send it by.
   */
  protected tellOwner = computed(() => (!this.isNew() && this.m().notify ? this.id() : null));

  /**
   * How an address on this card stands with its owner (an owner's email): it
   * is theirs only once they have followed the link we sent them, and until
   * then nothing is emailed to it. Read off the record as it was **saved** —
   * an address being typed is not an address yet — so a box that has been
   * changed says what saving it will do instead of what the stored one did.
   * Null for a new record, a card with no such field, or an empty one: there
   * is nothing to confirm and nothing to say.
   */
  protected emailState = computed(() => {
    const stored = this.stored();
    const field = Object.entries(this.m().fields).find(([, f]) => f.confirm)?.[0];
    if (!field || !stored || !stored[field]) return null;
    return {
      field,
      address: stored[field]!,
      changed: (this.values()[field] ?? '') !== stored[field],
      confirmed: stored[field + '_confirmed'] as unknown as boolean === true,
      at: stored[field + '_confirmed_at'],
      // When the link was last sent, and only while it was for the address still stored.
      sentAt: stored[field + '_token_for'] === stored[field] ? stored[field + '_token_at'] : null,
    };
  });

  constructor() {
    effect(() => {
      const [table, id] = [this.table(), this.id()];
      untracked(() => this.load(table, id));
    });
    this.watchConfirmation();
  }

  /**
   * While a card shows an address the owner hasn't confirmed, ask now and then
   * whether they have — and say so the moment they do, rather than leaving the
   * clinic to reload the page to find out.
   *
   * Only while the tab is actually being looked at, and only the **stored**
   * row is replaced: never `values`, which would type over what is being
   * written. A page kept open on a confirmed address asks nothing at all.
   */
  private watchConfirmation(): void {
    const timer = setInterval(() => this.checkConfirmation(), CONFIRM_POLL_MS);
    // Back to the tab after reading the mail on the phone, or after the owner rang back.
    const onVisible = () => document.visibilityState === 'visible' && this.checkConfirmation();
    document.addEventListener('visibilitychange', onVisible);
    this.destroy.onDestroy(() => {
      clearInterval(timer);
      document.removeEventListener('visibilitychange', onVisible);
    });
  }

  /** One such question, in the background (no loading screen, and silent if it fails). */
  private async checkConfirmation(): Promise<void> {
    const waiting = this.emailState();
    if (!waiting || waiting.confirmed || this.saving() || document.visibilityState !== 'visible') return;
    const [table, id] = [this.table(), this.id()];
    try {
      const r = await this.api.get<{ data: Values }>(`records/${table}/${encodeURIComponent(id!)}`, {}, true);
      // The card may have been left while the answer was on its way.
      if (this.table() !== table || this.id() !== id) return;
      this.stored.set(r.data);
      if (this.emailState()?.confirmed) {
        this.flash.next(this.i18n.t('The owner has just confirmed their email address.'));
      }
    } catch {
      // A question nobody asked for: the card is still right, so it says nothing.
    }
  }

  private async load(table: string, id: string | null): Promise<void> {
    this.errors.set([]);
    this.stored.set(null);
    this.childTotals.set({});
    const m = this.meta.table(table);
    if (!m) {
      this.router.navigate(['/']);
      return;
    }
    // Choices for every linked field.
    for (const [name, f] of Object.entries(m.fields)) {
      if (f.type !== 'fk') continue;
      this.meta.optionsFor(f.ref!).then(opts => {
        this.options.update(o => ({ ...o, [name]: opts }));
        // A field the server fills in by itself shows what it will be, so a new
        // appointment says which room it is going into instead of looking empty.
        // By the lowest code, exactly as the server reads "the first record":
        // the options come sorted by name, so opts[0] is another one. Only while
        // the box is still empty, so a ?room_id= from the calendar wins — and
        // never on a saved record, where an empty box means its room was deleted
        // and the reader should see that it has to pick one.
        if (id === null && f.default_first && !this.values()[name] && opts.length) {
          this.set(name, opts.map(o => o.id).sort()[0]);
        }
      });
    }
    if (id === null) {
      const prefill: Values = {};
      for (const [name, f] of Object.entries(m.fields)) {
        const v = this.query().get(name);
        if (name !== m.pk && v !== null) prefill[name] = toInput(f, v);
        else if (f.default !== undefined) prefill[name] = String(f.default);
      }
      this.values.set(prefill);
      this.api.get<{ id: string }>(`records/${table}/next-id`).then(r => this.nextId.set(r.id));
    } else {
      try {
        const r = await this.api.get<{ data: Values }>(`records/${table}/${encodeURIComponent(id)}`);
        const v: Values = {};
        for (const [name, f] of Object.entries(m.fields)) v[name] = toInput(f, r.data[name]);
        this.values.set(v);
        this.stored.set(r.data);
        this.mergeInto.set('');
        this.mergeOptions.set([]);
        if (m.lookup) {
          // Another record of the same list (a breed: of the same species).
          this.meta.optionsFor(table).then(opts => this.mergeOptions.set(opts.filter(o => o.id !== id
            && (table !== 'breeds' || o.parent === r.data['species_id']))));
        }
      } catch (e) {
        this.flash.next(apiErrors(e)[0], 'danger');
        this.router.navigateByUrl(`/records/${table}`);
      }
    }
  }

  /** Phone and VAT numbers: digits only, whatever is typed or pasted. */
  protected setDigits(name: string, input: HTMLInputElement): void {
    const digits = input.value.replace(/\D/g, '');
    if (digits !== input.value) input.value = digits;
    this.set(name, digits);
  }

  /** A decimal box keeps only digits and one point or comma, with at most `decimals` digits after it. */
  protected setDecimal(name: string, input: HTMLInputElement, decimals = 2): void {
    const [whole, ...rest] = input.value.replace(/[^\d.,]/g, '').split(/[.,]/);
    const sep = /[.,]/.exec(input.value)?.[0] ?? '';
    const clean = rest.length ? `${whole}${sep}${rest.join('').slice(0, decimals)}` : whole;
    if (clean !== input.value) input.value = clean;
    this.set(name, clean);
  }

  protected set(name: string, value: string | null): void {
    this.values.update(v => ({ ...v, [name]: value }));
  }

  /** Date-and-time fields are held as "YYYY-MM-DDTHH:mm" and edited as a date plus a time. */
  /**
   * The days a date field can take: not before its not_before date (a sterilization date not before
   * birth), not in the future when `past`, and not after any date that must come after it (a date of
   * birth not after the sterilization, vaccination or death dates). Only fields shown count.
   */
  protected dateLimits(name: string): { min: string | null; max: string | null } {
    const shown = new Set(this.fields().map(fd => fd.name));
    const value = (field: string) => (shown.has(field) ? this.datePart(this.values()[field]) : null);
    const f = this.m().fields[name];
    const today = new Date();
    const ceilings = [
      f.past ? `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}` : null,
      ...this.fields().filter(fd => fd.f.not_before === name).map(fd => value(fd.name)),
    ].filter((d): d is string => !!d).sort();
    return { min: f.not_before ? value(f.not_before) : null, max: ceilings[0] ?? null };
  }

  /** A stored timestamp ("2026-10-29 12:00:00") as the reader's language writes a date. */
  protected day(at: string | null): string {
    if (!at) return '';
    return new Date(at.replace(' ', 'T'))
      .toLocaleDateString(this.i18n.lang(), { day: 'numeric', month: 'short', year: 'numeric' });
  }

  protected datePart(v: string | null | undefined): string | null {
    return v ? v.slice(0, 10) : null;
  }

  protected timePart(v: string | null | undefined): string {
    return v && v.length >= 16 ? v.slice(11, 16) : '';
  }

  protected setDate(name: string, date: string | null): void {
    if (!date) {
      this.set(name, null); // clearing the date clears the field
    } else {
      // Keep the time if it is still valid on the new date; otherwise the first valid one.
      const time = this.timePart(this.values()[name]);
      this.set(name, `${date}T${this.validTimes(name, date).includes(time) ? time : this.validTimes(name, date)[0] ?? ''}`);
    }
    this.followStart(name);
  }

  protected setTime(name: string, time: string): void {
    const date = this.datePart(this.values()[name]);
    this.set(name, date ? (time ? `${date}T${time}` : null) : null);
    this.followStart(name);
  }

  /**
   * The times a date-and-time field offers: its clinic hours in steps (a start
   * can't be at closing time; an end can), an end only after its start on the
   * same day — plus the current value, so an existing off-grid time (10:20) is
   * kept when editing.
   */
  protected timeOptions(name: string): string[] {
    const date = this.datePart(this.values()[name]);
    const times = date ? this.validTimes(name, date) : [];
    const current = this.timePart(this.values()[name]);
    return current && !times.includes(current) ? [...times, current].sort() : times;
  }

  private validTimes(name: string, date: string): string[] {
    const f = this.m().fields[name];
    const [from, to] = f.hours ?? [0, 24];
    const step = f.step ?? 30;
    const last = to * 60 - (f.after ? 0 : step); // ends may be at closing time, starts not
    const times: string[] = [];
    for (let min = from * 60; min <= Math.min(last, 24 * 60 - step); min += step) {
      times.push(hhmm(min));
    }
    const start = f.after ? this.values()[f.after] : null;
    return start && this.datePart(start) === date ? times.filter(t => t > this.timePart(start)) : times;
  }

  /**
   * When a start changes, the field that must come after it (the end) follows:
   * empty or no longer later → start + 30 minutes on the same day (or empty
   * if that would be past closing time).
   */
  private followStart(name: string): void {
    const start = this.values()[name];
    for (const [other, f] of Object.entries(this.m().fields)) {
      if (f.after !== name || !start) continue;
      const end = this.values()[other];
      if (end && end > start) continue;
      const date = this.datePart(start)!;
      const [h, mi] = this.timePart(start).split(':').map(Number);
      const target = hhmm(h * 60 + mi + 30);
      const options = this.validTimes(other, date);
      const time = options.includes(target) ? target : options[0];
      this.set(other, time ? `${date}T${time}` : null);
    }
  }

  /** For a dependent list (breed): the chosen parent (species), null if none; undefined if not dependent. */
  protected parentOf(f: FieldMeta): string | null | undefined {
    return f.depends ? (this.values()[f.depends] || null) : undefined;
  }

  /** The record shown under a field, e.g. the chosen patient's owner. */
  protected infoFor(name: string): Option['info'] {
    const id = this.values()[name];
    return id ? (this.options()[name]?.find(o => o.id === id)?.info ?? null) : null;
  }

  /** Delete this record (asking first, with what goes with it), then back to the page the user came from. */
  protected async remove(): Promise<void> {
    this.errors.set([]);
    try {
      if (await this.deleter.confirmAndDelete(this.table(), this.id()!, this.describeStored())) {
        this.router.navigateByUrl(this.returnUrl());
      }
    } catch (e) {
      this.errors.set(apiErrors(e));
    }
  }

  /** What merging this kind of record does, over the Merge box (English; translated). */
  protected mergeHelp = computed(() => {
    switch (this.table()) {
      case 'species':
        return 'A duplicate? Merge it into another species: its patients and breeds move there and this one is deleted.';
      case 'rooms':
        return 'A duplicate? Merge it into another room: its appointments move there and this one is deleted.';
      default:
        return 'A duplicate? Merge it into another breed of the same species: its patients move there and this one is deleted.';
    }
  });

  /**
   * Merge this duplicate into the chosen record: the dialog lists what moves
   * (its patients, its appointments, a species' breeds) and that this one is
   * deleted; then the record merged into opens.
   */
  protected async merge(): Promise<void> {
    const into = this.mergeInto();
    if (!into || this.merging()) return;
    this.errors.set([]);
    const url = `merge/${this.table()}/${encodeURIComponent(this.id()!)}`;
    this.merging.set(true);
    try {
      const p = await this.api.get<{ from: string; into: string; details: string[] }>(url, { into });
      const ok = await this.dialog.confirm({
        title: this.i18n.t('Merge «%s» into «%s»?', p.from, p.into),
        details: p.details,
        detailsTitle: this.i18n.t('What happens:'),
        confirm: this.i18n.t('Merge'),
        danger: true,
      });
      if (!ok) return;
      const r = await this.api.post<{ message: string; id: string }>(url, { into });
      ['species', 'breeds', 'patients'].forEach(t => this.meta.invalidate(t));
      this.flash.next(r.message);
      this.router.navigate(['/records', this.table(), r.id]);
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.merging.set(false);
    }
  }

  /** The record as the delete question names it: its name (or time…), with its patient when it has one. */
  private describeStored(): string {
    const m = this.m();
    const s = this.stored() ?? {};
    const text = (col: string): string => {
      const f = m.fields[col];
      const v = s[col];
      if (v == null || v === '') return '';
      if (f?.type === 'fk') return this.options()[col]?.find(o => o.id === v)?.label ?? String(v);
      if (f?.type === 'enum') return this.meta.enumLabel(f, String(v));
      return f?.type === 'datetime' ? String(v).slice(0, 16).replace('T', ' ') : String(v);
    };
    const col = m.display === m.pk && m.fields['product_id'] ? 'product_id' : m.display;
    const name = text(col);
    const patient = col !== 'patient_id' && m.fields['patient_id'] ? text('patient_id') : '';
    return patient ? `${name} — ${patient}` : name || this.id()!;
  }

  /**
   * Send the owner the link that confirms their address again — a fresh one,
   * which also stops the one before it. The card then shows that it has just
   * gone, without loading the page over.
   *
   * The address to confirm is the Registry's business (`confirm` on a field),
   * but the route is the owners' own: they are the only table with one, and a
   * second would want its own route rather than a generic one.
   */
  protected async sendConfirmation(): Promise<void> {
    const state = this.emailState();
    if (!state || this.confirming()) return;
    this.confirming.set(true);
    try {
      const r = await this.api.post<{ message: string; email: string; sent_at: string }>(
        `owners/${encodeURIComponent(this.id()!)}/email-confirmation`);
      this.stored.update(s => ({ ...s!, [state.field + '_token_for']: r.email, [state.field + '_token_at']: r.sent_at }));
      this.flash.next(r.message);
    } catch (e) {
      this.flash.next(apiErrors(e)[0], 'danger');
    } finally {
      this.confirming.set(false);
    }
  }

  protected async save(event: Event): Promise<void> {
    event.preventDefault();
    if (this.saving()) return;
    this.saving.set(true);
    this.errors.set([]);
    const table = this.table();
    try {
      // Calling it off (an appointment set to Cancelled): ask about telling the
      // owner while there is still a chance to say no. Cancelling the question
      // saves nothing at all.
      const tell = await this.askCalledOff();
      if (tell === null) return;
      // Moved to another time, and not called off at the same moment: the owner
      // heard the old time, so offer to write to them about the new one.
      const retell = this.beingCalledOff() ? [] : await this.askMoved();
      if (retell === null) return;
      // A visit goes with its materials (one transaction: a refused row saves nothing).
      const [path, body] = this.isVisit() ? ['visits', { ...this.values(), materials: this.materials() }] : [`records/${table}`, this.values()];
      const r = this.isNew()
        ? await this.api.post<Saved>(path, body)
        : await this.api.put<Saved>(`${path}/${encodeURIComponent(this.id()!)}`, body);
      this.meta.invalidate(table);
      if (this.isVisit()) {
        ['stock_usage', 'stock_batches', 'products'].forEach(t => this.meta.invalidate(t));
      }
      // Only now that it really is off: the record is still there to be marked.
      const told = await this.off.tell(this.m().notify?.about, this.id()!, [...tell, ...retell]);
      // Saved, and still worth a word: a room booked twice over is a warning,
      // never a refusal, so it rides with the message in amber.
      const warned = r.warnings ?? [];
      this.flash.next([r.message, ...warned, ...told.said].join(' '),
        warned.length || told.failed ? 'warning' : 'success');
      this.router.navigateByUrl(this.returnUrl());
    } catch (e) {
      this.errors.set(apiErrors(e));
      window.scrollTo({ top: 0, behavior: 'smooth' });
    } finally {
      this.saving.set(false);
    }
  }

  /**
   * A record being called off — an appointment whose status is being set to
   * Cancelled: the channels the clinic picked for telling the owner. Empty
   * when there is nothing to ask (not an appointment, cancelled already, or an
   * owner who was never told about it / can't be reached any more), and null
   * when the question itself was cancelled — then nothing is saved either.
   */
  private async askCalledOff(): Promise<string[] | null> {
    if (!this.beingCalledOff()) return [];
    const choices = this.off.choices(await this.off.offer(this.table(), this.id()!, this.m().notify!.about));
    if (!choices.length) return [];
    const answer = await this.dialog.ask({
      title: this.i18n.t(`Cancel the ${this.m().singular.toLowerCase()} «%s»?`, this.describeStored()),
      choices,
      choicesTitle: this.off.title(),
      confirm: this.i18n.t('Save'),
    });

    return answer.ok ? answer.picked : null;
  }

  /** Whether this save is the moment the record is called off (an appointment set to Cancelled). */
  private beingCalledOff(): boolean {
    const off = this.m().notify?.off;
    const stored = this.stored();
    if (!off || this.isNew() || !stored) return false;
    const isOff = (v: Values): boolean => Object.entries(off).every(([field, value]) => v[field] === value);

    return isOff(this.values()) && !isOff(stored);
  }

  /**
   * A record being moved — an appointment saved at another time than the one
   * its owner was told of: the channels the clinic picked for writing to them
   * about the new time, in the same words the calendar uses for a drag. Empty
   * when there is nothing to ask (not an appointment, the time unchanged, or an
   * owner who was never told / can't be reached about the new time), and null
   * when the question itself was cancelled — then nothing is saved either.
   */
  private async askMoved(): Promise<string[] | null> {
    const notify = this.m().notify;
    const stored = this.stored();
    if (!notify || this.isNew() || !stored) return [];
    // The form holds a date and time as "YYYY-MM-DDTHH:mm", the stored row to the second.
    const at = (v: Values[string]): string => String(v ?? '').slice(0, 16).replace('T', ' ');
    const moved = at(this.values()[notify.due]);
    if (moved === '' || moved === at(stored[notify.due])) return [];
    const choices = this.off.choices(await this.off.offer(this.table(), this.id()!, notify.about, moved));
    if (!choices.length) return [];
    const answer = await this.dialog.ask({
      title: this.i18n.t('Move the appointment to %s?', moved),
      message: this.describeStored(),
      choices,
      choicesTitle: this.off.movedTitle(),
      confirm: this.i18n.t('Save'),
    });

    return answer.ok ? answer.picked : null;
  }

  /** A new related record: linked here — and to this record's patient when it has one too (a visit's medication). */
  protected childParams(table: string, fk: string): Record<string, string> {
    const patient = this.stored()?.['patient_id'];
    const withPatient = fk !== 'patient_id' && patient && this.meta.table(table)?.fields['patient_id'];
    return { [fk]: this.id()!, ...(withPatient ? { patient_id: patient } : {}), return: this.router.url };
  }

  protected viewAllParams(fk: string): Record<string, string> {
    return { [fk]: this.id()!, sort: this.meta.table(this.table())!.pk, dir: 'desc' };
  }

  protected setChildTotal(table: string, total: number): void {
    this.childTotals.update(t => ({ ...t, [table]: total }));
  }
}

function hhmm(min: number): string {
  return `${String(Math.floor(min / 60)).padStart(2, '0')}:${String(min % 60).padStart(2, '0')}`;
}

/** Database value → form value (date-and-time fields are held as "YYYY-MM-DDTHH:mm"). */
function toInput(f: FieldMeta, v: string | number | null | undefined): string | null {
  if (v == null) return null;
  v = String(v);
  return f.type === 'datetime' ? v.slice(0, 16).replace(' ', 'T') : v;
}
