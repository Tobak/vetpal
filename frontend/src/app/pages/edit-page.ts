import { Component, DestroyRef, HostListener, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { Flash, safeReturn } from '../core/flash';
import { Dialog } from '../core/dialog';
import { MayLeave } from '../core/unsaved';
import { RecordDelete } from '../core/record-delete';
import { NavCounts } from '../core/nav-counts';
import { I18n } from '../core/i18n';
import { covered, editing } from '../core/key-nav';
import { ageText } from '../shared/age-text';
import { FieldMeta, Meta, Option } from '../core/meta';
import { NotifyOff } from '../core/notify-off';
import { VET_CHOICES, VetRetell } from '../core/vet-retell';
import { CONFIRM_POLL_MS, pollWhileVisible } from '../core/poll';
import { Combobox } from '../shared/combobox';
import { CurrentMedications } from '../shared/current-medications';
import { DatePicker } from '../shared/date-picker';
import { PetGovSummary } from '../shared/pet-gov-summary';
import { WeightChart } from '../shared/weight-chart';
import { Attachments } from '../shared/attachments';
import { Icon } from '../shared/icons';
import { PatientPhoto } from '../shared/patient-photo';
import { NotifyCard } from '../shared/notify-card';
import { VetInviteCard } from '../shared/vet-invite';
import { VetAccountCard } from '../shared/vet-account';
import { BillPayments, Entry } from '../shared/bill-payments';
import { PortalOrderCard, PortalOrderCardComponent } from '../shared/portal-order';
import { Charges } from '../shared/charges';
import { RecordTable } from '../shared/record-table';
import { Section } from '../shared/section';
import { MaterialRow, VisitMaterials } from '../shared/visit-materials';
import { HospitalSheet } from '../shared/hospital-sheet';
import { CageQr } from '../shared/cage-qr';
import { InHospital } from '../shared/in-hospital';
import { MedicationOrigin } from '../shared/medication-origin';
import { MedicineRow, PrescriptionItems } from '../shared/prescription-items';
import { money } from '../shared/money';
import { Pack, PackScan } from '../shared/pack-scan';
import { BarcodeCamera } from '../shared/barcode-camera';

type Values = Record<string, string | null>;

/**
 * What a save answers with: what was done, what is worth saying about it, and
 * the row as it was written — which is where a **new** record's code comes
 * from, the one thing the card could not have known before it saved.
 */
interface Saved {
  message: string;
  warnings?: string[];
  data?: Values;
}

/**
 * /records/:table/new and /records/:table/:id — the form, built from the
 * table's metadata. A new record can be pre-filled from the URL (e.g.
 * ?patient_id=P001 or a calendar slot's &start_time=…); after saving, the
 * app returns to ?return=… An existing record also lists its related records;
 * a patient's card has their photo and files, a visit its own files. A visit's form also
 * edits the materials used in it, saved together (POST/PUT /api/visits), and a
 * prescription's the medicines on it (POST/PUT /api/prescriptions), which is
 * also where its printable sheet is opened from.
 * A species or breed can be merged into another (a duplicate: GET/POST /api/merge/…).
 */
@Component({
  selector: 'app-edit-page',
  imports: [RouterLink, Combobox, DatePicker, Icon, NotifyCard, VetInviteCard, VetAccountCard, RecordTable, Section, Attachments, PatientPhoto, VisitMaterials, CurrentMedications,
    PetGovSummary, WeightChart, Charges, BillPayments, PortalOrderCardComponent, PrescriptionItems, MedicationOrigin, HospitalSheet, InHospital, PackScan, BarcodeCamera, CageQr],
  templateUrl: './edit-page.html',
})
export class EditPage implements MayLeave {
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
  private vetRetell = inject(VetRetell);
  /** Bumped when the vet is sent a change from the save, so the vet's card reads its state again. */
  private vetSent = signal(0);
  private counts = inject(NavCounts);

  private params = toSignal(this.route.paramMap, { requireSync: true });
  private query = toSignal(this.route.queryParamMap, { requireSync: true });

  protected table = computed(() => this.params().get('table') ?? '');
  protected id = computed(() => this.params().get('id'));
  protected isNew = computed(() => this.id() === null);
  protected m = computed(() => this.meta.table(this.table())!);
  /**
   * The form's fields; one with only_if only while the other field has that
   * value (a sterilization date once "sterilized" is Yes).
   *
   * The record's **code** is not among them: a record is shown by name and
   * never by its id (SKILLS §4), and a readonly box headed «Κωδ. πληρωμής»
   * was the id in the one place on the card a reader could not miss it. It was
   * never typed in either — the server gives it — so nothing is lost but the
   * sight of it: the address bar still carries it and the search box still
   * finds a record by it.
   */
  protected fields = computed(() => Object.entries(this.m().fields)
    .filter(([name]) => name !== this.m().pk)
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
        // …and one holding a field the card has just refused, for the same
        // reason: folded away, the message under the box says nothing to anybody.
        mustFill: (loaded && fields.some(fd => fd.f.required && !this.values()[fd.name]))
          || fields.some(fd => this.badFields().has(fd.name)),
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
  /**
   * The boxes as the card filled them in — the stored record, or a new one's
   * pre-fill from the URL. What `dirty()` compares against, so a calendar
   * slot's hour and a child record's link are not "unsaved work" and leaving
   * an untouched card asks nothing.
   */
  private baseline = signal<Values>({});
  /** The same for a visit's materials, which are saved with the record itself. */
  private materialsBaseline = signal<MaterialRow[]>([]);
  /** And for a prescription's medicines, saved with it in the same way. */
  private itemsBaseline = signal<MedicineRow[]>([]);
  /**
   * On the way out for good (saved, deleted, merged): the question has either
   * been asked already or there is nothing left to ask about. Cleared by
   * `load()`, which is also what a merge lands in.
   */
  private leaving = false;
  /**
   * The fields this card refused, and what is wrong with each — read by the
   * template for the message under the box, and by `groups()`, which opens the
   * folding part holding one. Cleared field by field as they are typed into.
   */
  protected badFields = signal<Map<string, string>>(new Map());
  /** Linked boxes left holding text that names no record (shared/combobox.ts). */
  private unmatchedFields = signal<Set<string>>(new Set());
  protected stored = signal<Values | null>(null);
  /**
   * Fields of the saved row that may not change now, and why, in the reader's
   * language (the Registry's `locker`: a vet's address while an invitation
   * waits on it or a colleague signs in as them [454]). The box is drawn
   * disabled with the reason under it; the server refuses the change anyway.
   */
  protected locked = signal<Record<string, string>>({});
  protected options = signal<Partial<Record<string, Option[]>>>({});
  protected errors = signal<string[]>([]);
  protected saving = signal(false);
  /**
   * How many records hang off this one, per table: the number in each folding
   * headline. It comes with the record itself now (`?children=1`, one COUNT
   * per child on the server) rather than from each list reporting its own
   * total — a list that is not drawn until it is opened can report nothing,
   * and a headline with no number beside it is worse than the request it
   * saved. A list that **is** open keeps it up to date all the same
   * (setChildTotal), so adding or deleting a row still moves the headline.
   */
  protected childTotals = signal<Partial<Record<string, number>>>({});
  /**
   * The parts of the card that have been opened at least once, by the name
   * each is known by here — a child table, 'files', or 'weight' for the
   * chart over the visits. What costs a request is drawn only once its part
   * has been opened, and stays drawn afterwards: folding it away again
   * throws nothing away, and opening it a second time asks for nothing.
   *
   * A patient's card used to make eleven requests on the way in, six of them
   * for parts that start folded shut — the five related lists and the files,
   * which on an animal with a few X-rays behind it was 101 kB of file rows
   * nobody had asked to see.
   */
  protected openedSections = signal<ReadonlySet<string>>(new Set());
  /** The names of the records this one links to, as the show route answers them (for the pet.gov block). */
  private storedLabels = signal<Record<string, Record<string, string>>>({});
  /** A visit's materials, edited in its form. */
  protected materials = signal<MaterialRow[]>([]);
  protected isVisit = computed(() => this.table() === 'clinical_history');
  /**
   * A new batch: scanning its pack fills in the material, the lot and the
   * expiry (shared/pack-scan.ts). Only a new one — a batch on the shelf is
   * already what its pack says.
   */
  protected packScan = computed(() => this.table() === 'stock_batches' && this.isNew());
  /**
   * A scanned barcode none of the clinic's materials carries yet: once the
   * batch is saved with the material the reader chose, the material is given
   * it, so the next pack of it is recognised by itself.
   */
  private newBarcode: string | null = null;
  /** What the camera on a material's «Barcode» made of what it read. */
  protected barcodeSaid = signal<{ text: string; bad: boolean } | null>(null);
  /** A prescription's medicines, written in its form and saved with it. */
  protected items = signal<MedicineRow[]>([]);
  protected isPrescription = computed(() => this.table() === 'prescriptions');
  /**
   * A saved prescription: the sheet it is printed from (/prescriptions/Q001).
   * Not on a new one — there is nothing to print until it has been written —
   * and not on the form either: the document is a page of its own, laid out
   * for paper, because that is what is handed over and signed.
   */
  protected printable = computed(() => (this.isPrescription() && !this.isNew() ? this.id() : null));
  /**
   * The two other sheets a card prints, by the same rule as the prescription's:
   * a saved **owner** has the statements they sign (/statements/O001 — the GDPR
   * information and consent, and the consents to treatment, to anaesthesia and
   * to euthanasia), and a saved **patient** has its clinical history
   * (/history/P001), which is what an owner asks for and what goes with an
   * animal referred on. Each is a page of its own and nothing is stored by
   * either: the signed paper is the record (App\Services\DocumentService).
   */
  protected statementsFor = computed(() => (this.table() === 'owners' && !this.isNew() ? this.id() : null));
  protected historyFor = computed(() => (this.table() === 'patients' && !this.isNew() ? this.id() : null));
  /**
   * A new prescription renewing a medication: `?from_medication=T003`, which
   * the medication's own card puts there. Only on a new one — a saved
   * prescription has its medicines already — and read here rather than in the
   * medicines themselves, which are a part of this form like any other.
   */
  protected renewFrom = computed(() => (this.isPrescription() && this.isNew() ? this.query().get('from_medication') : null));
  /**
   * A saved stay: the monitoring sheet of it, written and read on its own
   * card (shared/hospital-sheet.ts) — the only part of a stay that is not a
   * field of it.
   */
  protected savedStay = computed(() => (this.table() === 'hospitalizations' && !this.isNew() ? this.id() : null));
  /** Come from a cage's code (`?sheet=1`, pages/cage-scan-page.ts): the sheet's next check is what is wanted [449]. */
  protected sheetFirst = computed(() => this.query().get('sheet') === '1');
  /** A saved cage: the code for its card (shared/cage-qr.ts) [449]. */
  protected savedCage = computed(() => (this.table() === 'cages' && !this.isNew() ? this.id() : null));
  /**
   * A saved patient: whether it is in the clinic right now, said under the
   * heading (shared/in-hospital.ts). The card's own folding parts can only say
   * how many stays there have been, and a shut one says nothing at all.
   */
  protected savedPatient = computed(() => (this.table() === 'patients' && !this.isNew() ? this.id() : null));
  /**
   * A saved medication, which its card says two things about that no other
   * card does: the prescription that wrote it, under the heading
   * (shared/medication-origin.ts), and the button that writes the next one.
   * A medication is renewed far more often than it is first written — the
   * course runs out, the owner rings, the same medicine is prescribed again —
   * and the vet was retyping the drug, the dose and the frequency they were
   * reading on the card in front of them.
   */
  protected savedMedication = computed(() => (this.table() === 'medications' && !this.isNew() ? this.id() : null));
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
   * A saved delivery: what it cost the clinic, and paying the supplier for it.
   * There are no charge lines here — the cost is a field of the batch itself,
   * which `LedgerService::fromBatch` turns into the expense — so the card
   * carries the bill block alone, the same one a visit's charges sit over.
   */
  protected costFor = computed(() => (this.table() === 'stock_batches' && !this.isNew() ? this.id()! : null));
  /**
   * A saved entry of the books, on its own card: the payments against it, and
   * the taking of one more — in place of the list of related payments the card
   * would otherwise draw. The point of it being in place is `entryPaid()`
   * below: the Paid and Status boxes an inch above move as the payment is
   * taken, instead of the reader having to leave the card and come back.
   */
  protected paymentsFor = computed(() => (this.table() === 'ledger_entries' && !this.isNew() ? this.id()! : null));
  /**
   * A saved order from the owners' portal: what is on it, and the clinic's
   * answers (shared/portal-order.ts), below the card as a bill's payments are.
   * The state is read-only in the form above and moves only there.
   */
  protected savedOrder = computed(() => (this.table() === 'product_orders' && !this.isNew() ? this.id()! : null));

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
    stock_batches: ['ledger_entries'], // its cost is the bill block above
    ledger_entries: ['payments'], // taken and listed in the payments card above
    services: ['charges'],
    prescriptions: ['prescription_items'], // the medicines are written in the form itself
    // The one line that points at a medication is said under its heading
    // instead (shared/medication-origin.ts): there is only ever one, and a
    // list of them would offer to add a prescribed medicine from here, which
    // is not a thing anybody can do.
    medications: ['prescription_items'],
    // The sheet is written and read in the block above, where it can be added
    // to without leaving the card; a second list of the same lines underneath
    // would say it all twice.
    hospitalizations: ['hospital_entries'],
    // As a service would otherwise list every charge ever made from it: a
    // material would list every prescription that has ever named it.
    products: ['prescription_items'],
  };

  /**
   * The related lists a card draws before the rest, in this order, where the
   * Registry's own order of the tables is not the order they are read in: an
   * animal's reminders are what is still owed to it — the vaccination due, the
   * next dose — and are looked at before the appointments already in the book.
   * Everything a table does not name keeps the order it has.
   */
  private readonly firstChildren: Record<string, string[]> = {
    patients: ['reminders'],
  };

  /** Related lists, less the ones this card shows better itself, in the order it reads them. */
  protected children = computed(() => {
    const first = this.firstChildren[this.table()] ?? [];
    // Array.prototype.sort is stable, so everything it does not name stays put.
    const rank = (table: string) => (first.includes(table) ? first.indexOf(table) : first.length);
    return this.isNew() ? [] : Object.entries(this.m().children)
      .filter(([table]) => !(this.hiddenChildren[this.table()] ?? []).includes(table))
      .map(([table, fk]) => ({ table, fk }))
      .sort((a, b) => rank(a.table) - rank(b.table));
  });
  /** Filter per related table, e.g. appointments → {patient_id: 'P001'} (one stable object each). */
  protected childFilters = computed(() => Object.fromEntries(this.children().map(ch => [ch.table, { [ch.fk]: this.id()! }])));
  /** A saved patient: their photo on the card. */
  protected photoFor = computed(() => (this.table() === 'patients' && !this.isNew() ? this.id() : null));
  /**
   * The animal as it was read, for the pet.gov block — which used to ask for
   * exactly this a second time. A computed and not an object written in the
   * template: a new one every change detection would set its input again and
   * send it back to the server for the owner.
   */
  protected storedRow = computed(() => {
    const data = this.stored();

    return data ? { data, labels: this.storedLabels() } : null;
  });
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
   * A saved stay: the **ward** week it came in on, and the bar itself
   * (`?tab=ward&at=Y001`) — the same button an appointment's card carries,
   * on the other of the calendar's two weeks [301].
   *
   * The day the animal came in and not today's week: it is the stay's own
   * date, the one the row is named and sorted by, and the bar is drawn in
   * that week whatever has happened since — running on past its right-hand
   * edge, with the «…» that says so, where the animal is in there still.
   */
  protected calendarStay = computed(() => (this.table() === 'hospitalizations' && !this.isNew()
    ? this.datePart(this.stored()?.['admitted_at'])
    : null));
  /**
   * A saved room: the calendar narrowed to it (`?room=W001`), the same button
   * an appointment's card carries — from the other end. This week, since a
   * room is a place and not a date; and it is offered even to a clinic with
   * the one room, where the calendar then draws no room list, because the
   * week it opens is the same week either way.
   */
  protected calendarRoom = computed(() => (this.table() === 'rooms' && !this.isNew() ? this.id() : null));
  /** A saved vet: whether they sign in to the clinic, read again when the card's address is saved [441]. */
  protected vetAccount = computed(() => {
    const id = this.id();
    if (this.isNew() || !id || this.table() !== 'veterinarians') return null;
    return { id, stored: String(this.stored()?.['email'] ?? '') };
  });
  /**
   * The vet-account card invited, took back or linked [454]: what the card may
   * change is read again, in the background — the boxes and what was typed in
   * them stay as they are.
   */
  protected async reloadLocked(): Promise<void> {
    const [table, id] = [this.table(), this.id()];
    if (this.isNew() || !id) return;
    try {
      const r = await this.api.get<{ locked?: Record<string, string> }>(`records/${table}/${encodeURIComponent(id)}`, {}, true);
      if (this.table() === table && this.id() === id) this.locked.set(r.locked ?? {});
    } catch {
      // The save still refuses what may not change: the card is only less helpful.
    }
  }
  protected title = computed(() => this.i18n.t((this.isNew() ? 'New ' : 'Edit ') + this.m().singular));
  /**
   * A saved record the owner can be told about (an appointment): the card
   * carries the same SMS and email buttons as the calendar and the dashboard,
   * so the owner can be written to from the record itself. A new one has
   * nothing to send about yet, and no id to send it by.
   */
  protected tellOwner = computed(() => (!this.isNew() && this.m().notify ? this.id() : null));

  /**
   * A saved appointment with a vet: the card sending it to them as a calendar
   * invitation (shared/vet-invite.ts), read again whenever the vet, the hour or
   * the status saved on it changes.
   */
  protected tellVet = computed(() => {
    const stored = this.stored();
    const id = this.id();
    if (this.isNew() || !id || this.table() !== 'appointments' || !stored?.['veterinarian_id']) return null;
    return { id, stored: [stored['veterinarian_id'], stored['start_time'], stored['end_time'], stored['status'], this.vetSent()].join('|') };
  });

  /**
   * A saved **appointment request** the clinic may still book [205]: the same
   * button the dashboard's queue carries, on the record's own card, because a
   * request opened from a list or from the search box is where a clinic is
   * looking when it decides to give it an hour — and from there the only way
   * on was back to the dashboard to find the row again.
   *
   * Null once it has been answered (there is nothing left to book) and null
   * for one whose animal has been deleted: a request keeps the pet's **name**
   * and not the link, so there is no animal left to book for, which is why
   * the dashboard disables its own button in that case too.
   */
  protected bookableRequest = computed(() => {
    const row = this.stored();
    if (this.isNew() || this.table() !== 'appointment_requests' || !row || row['status'] !== 'pending') {
      return null;
    }
    const patient = String(row['patient_id'] ?? '');

    return patient === '' ? null : {
      id: this.id()!,
      patient,
      day: String(row['preferred_date'] ?? '').slice(0, 10),
      reason: String(row['reason'] ?? ''),
    };
  });

  /**
   * Booking one. There is still **no second booking path** — it opens the
   * calendar on the day the owner asked for, exactly as the dashboard's
   * button does (`pages/dashboard-page.ts`), and the quick dialog opened on
   * the slot the clinic clicks is what saves the appointment and stamps the
   * request. The hour is chosen where a clinic chooses hours.
   */
  protected bookRequest(): void {
    const ask = this.bookableRequest();
    if (!ask) {
      return;
    }
    void this.router.navigate(['/calendar'], {
      queryParams: {
        week: ask.day,
        view: 'day',
        request: ask.id,
        patient_id: ask.patient,
        reason: ask.reason || null,
      },
    });
  }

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
      // The owner said no to messages (owners.notify), the link among them: as
      // stored, for the button, and as about to be saved, for a changed address.
      optedOut: stored['notify'] === 'no',
      willOptOut: this.values()['notify'] === 'no',
    };
  });

  /**
   * Whether anything on the card has been typed into since it was loaded or
   * last saved — the one question `mayLeave()` and the `beforeunload` below
   * both turn on.
   */
  protected dirty = computed(() => {
    const [values, baseline] = [this.values(), this.baseline()];
    const changed = [...new Set([...Object.keys(values), ...Object.keys(baseline)])]
      .some(name => (values[name] ?? '') !== (baseline[name] ?? ''));

    return changed
      || (this.isVisit() && JSON.stringify(this.materials()) !== JSON.stringify(this.materialsBaseline()))
      || (this.isPrescription() && JSON.stringify(this.items()) !== JSON.stringify(this.itemsBaseline()));
  });

  constructor() {
    effect(() => {
      const [table, id] = [this.table(), this.id()];
      untracked(() => this.load(table, id));
    });
    // The words in a dropdown may be the server's own (see loadOptions): a
    // change of language asks for them again, for the card already open.
    let shown = this.i18n.lang();
    effect(() => {
      const lang = this.i18n.lang();
      if (lang === shown) return;
      shown = lang;
      untracked(() => this.loadOptions(this.table(), false));
    });
    this.watchConfirmation();
    this.watchUnload();
  }

  /**
   * Leaving the card with work on it asks first (core/unsaved.ts registers the
   * router's half of this on the route). False keeps the reader where they are
   * with everything they typed still in the boxes.
   */
  mayLeave(): boolean | Promise<boolean> {
    if (this.leaving || !this.dirty()) return true;

    return this.dialog.confirm({
      title: this.i18n.t('Leave without saving?'),
      message: this.i18n.t('What you typed will be lost.'),
      confirm: this.i18n.t('Leave'),
      danger: true,
    });
  }

  /**
   * **Escape puts the card back the way it is stored** [304] — the card read
   * again from the server, so the boxes hold what is actually saved and a
   * colleague's edit arrives with it. It is the other half of [303]: Ctrl+Enter
   * is «keep this» and Escape is «forget it», which is what the key means
   * everywhere else in the app (a dialog, a dropdown, the search, the drawer
   * all step back out of something on it).
   *
   * **It asks before throwing typed work away**, exactly as leaving the card
   * does (`mayLeave`) and for the same reason: the boxes are written from a
   * signal, so a value put back is not something the browser's own undo can
   * return, and a stray Escape on a half-written visit would otherwise be the
   * worst keystroke in the app. With nothing typed it reloads at once, there
   * being nothing to lose.
   *
   * Everything a key must stand clear of is here, as it is for Backspace in
   * `app.ts`: nothing drawn **over** the page, which answers Escape for itself
   * (`covered()`, the one copy of that list) and a dropdown's own list beside
   * it (`.combo-list`, which Escape shuts), nothing while the drawer is open
   * (`.sidebar-veil`, drawn only then — Escape closes it), and nothing from the
   * rail or the bar, whose keys are their own. A **new** card is left alone:
   * there is no stored record to go back to, and Cancel is the way out of it.
   *
   * A `@HostListener` of its own is safe here — Angular keys them by event
   * name and `keydown.escape` is this component's only one (see `App.onKey`,
   * where a second listener for one event cost Backspace its way back).
   */
  @HostListener('document:keydown.escape', ['$event'])
  protected async reloadOnEscape(event: Event): Promise<void> {
    const target = event.target as HTMLElement | null;
    if (this.isNew() || this.saving() || covered() || document.querySelector('.combo-list, .sidebar-veil')) return;
    if (target?.closest('aside.sidebar') || target?.closest('.app-top')) return;
    await this.reloadStored();
  }

  /**
   * A new card emptied [437], after asking: every box back to what a blank
   * card of this table opens with — its default where the Registry names one,
   * the first word of a list that must be answered, and nothing otherwise.
   * What the address filled in (a pet passed from its card, an hour from the
   * calendar) goes too: the reader asked for the fields to be cleared. A
   * visit's materials and a prescription's medicines go back to the empty
   * list they opened with.
   */
  protected async clearFields(): Promise<void> {
    if (!this.isNew() || this.saving()) return;
    if (!(await this.dialog.confirm({
      title: this.i18n.t('Clear all the fields?'),
      message: this.i18n.t('What you typed will be lost.'),
      confirm: this.i18n.t('Clear'),
      danger: true,
    }))) return;
    const blank: Values = {};
    for (const [name, f] of Object.entries(this.m().fields)) {
      if (name === this.m().pk) continue;
      if (f.default !== undefined) blank[name] = String(f.default);
      else if (f.type === 'enum' && f.required) blank[name] = Object.keys(f.options ?? {})[0] ?? '';
    }
    this.values.set(blank);
    this.errors.set([]);
    this.badFields.set(new Map());
    this.unmatchedFields.set(new Set());
    if (this.isVisit()) this.materials.set(this.materialsBaseline());
    if (this.isPrescription()) this.items.set(this.itemsBaseline());
  }

  /**
   * The card read again as it is stored — what Escape does, and what the
   * «Revert» button beside Cancel does [436], so the one rule is in one place:
   * it asks before throwing typed work away, and with nothing typed it reloads
   * at once.
   */
  protected async reloadStored(): Promise<void> {
    if (this.isNew() || this.saving()) return;
    if (this.dirty() && !(await this.dialog.confirm({
      title: this.i18n.t('Reload the saved record?'),
      message: this.i18n.t('What you typed will be lost.'),
      confirm: this.i18n.t('Reload'),
      danger: true,
    }))) return;

    await this.load(this.table(), this.id(), true);
  }

  /**
   * **Delete deletes the record** [310] — the key the thing is named after,
   * on the card of the thing. It is the third of the card's keys and sits
   * beside the other two: Ctrl+Enter is «keep this» [303], Escape is «forget
   * what I typed» [304], and this is «this record should not exist».
   *
   * It presses the card's **own** Delete button (`[data-delete]`) rather than
   * calling `remove()`, which is how Ctrl+Enter reaches Save and is what keeps
   * the key from being a looser way in: the question is asked exactly as it is
   * asked of the mouse — what goes with the record, named, confirmed — and a
   * **disabled** button refuses the key exactly as it refuses a click, whether
   * it is disabled because a save is in flight or because the record may not
   * be deleted at all (a past appointment, whose button carries the reason as
   * its title). A **new** card has no such button and so no such key.
   *
   * Everything a key must stand clear of is here, as for Escape above:
   * nothing drawn **over** the page (`covered()`, a dropdown's list, the open
   * drawer), nothing from the rail or the bar, and nothing a box is using. A
   * box **typing** uses it as a forward rubber (`editing()`, the one copy of
   * that question), and a **date** box uses it for its own value [262] — a
   * reader pressing Delete on a date means the date and not the card, so the
   * field keeps the key whether its month is open or shut.
   *
   * **A row of a list on the card keeps the key for its own record** [314]:
   * the child lists hear the press first (`RecordTable.deleteOnKey`, a
   * listener on the table's own element rather than the document's) and take
   * it, so this stands aside for a key already taken — `defaultPrevented`, as
   * `App.moveKey` stands aside for the same reason. Otherwise Delete on a
   * visit in the patient's list would have asked twice: once about the visit
   * and once about the patient.
   *
   * A `@HostListener` of its own is safe here for the reason the Escape one
   * is: Angular keys them by event name, and `keydown.delete` is a key of its
   * own in that map (see `App.onKey`, where a second listener for one event
   * cost Backspace its way back).
   */
  @HostListener('document:keydown.delete', ['$event'])
  protected deleteOnKey(event: Event): void {
    const target = event.target as HTMLElement | null;
    if (event.defaultPrevented) return;
    if (this.isNew() || this.saving() || covered() || document.querySelector('.combo-list, .sidebar-veil')) return;
    if (editing(target) || target?.closest('aside.sidebar') || target?.closest('.app-top') || target?.closest('app-date-picker')) return;
    const button = document.querySelector<HTMLButtonElement>('button[data-delete]:not([disabled])');
    if (!button) return;
    event.preventDefault();
    button.click();
  }

  /**
   * The other half, for a closed tab, a reload or an address typed over the
   * one in the bar — where the router never hears about it. The browser words
   * the question itself and ignores anything we would put in it; `preventDefault`
   * is the whole of our say in it.
   */
  private watchUnload(): void {
    const ask = (e: BeforeUnloadEvent) => {
      if (!this.leaving && this.dirty()) e.preventDefault();
    };
    window.addEventListener('beforeunload', ask);
    this.destroy.onDestroy(() => window.removeEventListener('beforeunload', ask));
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
    pollWhileVisible(() => this.checkConfirmation(), CONFIRM_POLL_MS);
  }

  /**
   * Choices for every linked field of $table. $fresh is a new record, which is
   * the only time a field the server fills in by itself is pre-filled here.
   *
   * It is asked again on a change of language, because a dropdown's labels are
   * not always the clinic's own data: an entry of the books is named by the
   * server in the language it is read in («Visit 2026-11-03 — Λούνα», «Ραντεβού
   * …» — the Registry's 'describer'), so the card follows the flag as the rest
   * of the page does instead of keeping the words it opened with.
   */
  private loadOptions(table: string, fresh: boolean): void {
    for (const [name, f] of Object.entries(this.meta.table(table)?.fields ?? {})) {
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
        if (fresh && f.default_first && !this.values()[name] && opts.length) {
          const first = opts.map(o => o.id).sort()[0];
          this.set(name, first);
          // The card filled this in, not the reader: it is part of what the
          // boxes started as, or a new appointment would be "unsaved work"
          // before anybody had touched it.
          this.baseline.update(b => ({ ...b, [name]: first }));
        }
      });
    }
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

  /**
   * `again` is the **same** record being read a second time (Escape, [304]):
   * the parts the reader has opened stay open and their counts stay drawn.
   * `openedSections` is only «what has been unfolded, and so is drawn at all»
   * — the headline's own open/shut is the section component's, keyed by the
   * record's id — so clearing it under a card that has not moved would leave
   * an open part with nothing in it.
   */
  private async load(table: string, id: string | null, again = false): Promise<void> {
    this.errors.set([]);
    this.stored.set(null);
    if (!again) this.childTotals.set({});
    if (!again) this.openedSections.set(new Set());
    this.storedLabels.set({});
    this.locked.set({});
    this.badFields.set(new Map());
    this.unmatchedFields.set(new Set());
    this.leaving = false; // a merge lands here, on the record it was merged into
    const m = this.meta.table(table);
    if (!m) {
      this.router.navigate(['/']);
      return;
    }
    this.loadOptions(table, id === null);
    if (id === null) {
      const prefill: Values = {};
      for (const [name, f] of Object.entries(m.fields)) {
        const v = this.query().get(name);
        if (name !== m.pk && v !== null) prefill[name] = toInput(f, v);
        else if (f.default !== undefined) prefill[name] = String(f.default);
        // A list that must be answered opens on an answer [252]. Where the
        // Registry names no default the first word of the list is it — which
        // is the one the box would draw anyway with no «—» in it, and the
        // record now holds what the reader can see rather than nothing.
        else if (f.type === 'enum' && f.required) prefill[name] = Object.keys(f.options ?? {})[0] ?? '';
      }
      this.values.set(prefill);
      this.baseline.set(prefill);
    } else {
      try {
        // With the children's counts: the folding headlines are written from
        // them, and nothing below is loaded until it is opened.
        const r = await this.api.get<{ data: Values; labels?: Record<string, Record<string, string>>;
          children?: Partial<Record<string, number>>; locked?: Record<string, string> }>(`records/${table}/${encodeURIComponent(id)}`, { children: '1' });
        const v: Values = {};
        for (const [name, f] of Object.entries(m.fields)) v[name] = toInput(f, r.data[name]);
        this.values.set(v);
        this.baseline.set(v);
        this.stored.set(r.data);
        this.storedLabels.set(r.labels ?? {});
        this.locked.set(r.locked ?? {});
        this.childTotals.set(r.children ?? {});
        // **Every part's first page is fetched now, in the background** [399]:
        // marked opened, each part's list (and the files) is drawn — folded,
        // unseen — and asks for its first page as the card opens, so a press
        // finds its rows already in the box and the part unfolds at once
        // (`shared/section.ts` waits only for a box that is empty). The lists
        // in a card are `quiet` and the files ask in the background, so none
        // of it puts the loading screen up. A record read again keeps its own.
        if (!again) this.openedSections.set(new Set([...this.children().map(c => c.table), 'files']));
        this.mergeInto.set('');
        this.mergeOptions.set([]);
        if (m.mergeable) {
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

  /**
   * A payment was taken or taken back on this entry's card: move the Paid and
   * the Status with it, in the boxes the reader is looking at. Only those two
   * — they are the books' own rollups (`LedgerService::recount`) and never the
   * clinic's typing, so nothing anybody is writing can be overwritten, and the
   * amount, the description and the notes are left exactly as they are.
   *
   * Written into the **baseline** as well as the values, or the card would
   * count a figure it moved itself as unsaved work and ask about leaving it;
   * and into the stored row, which is what the card's own buttons read.
   */
  /** An order answered below: its read-only boxes above say what it now is. */
  protected orderMoved(order: PortalOrderCard): void {
    const moved = { status: order.status, entry_id: order.entry_id };
    this.values.update(v => ({ ...v, ...moved }));
    this.baseline.update(v => ({ ...v, ...moved }));
    this.stored.update(s => (s === null ? s : { ...s, ...moved }));
  }

  protected entryPaid(entry: Entry): void {
    const moved = { paid_amount: entry.paid_amount, status: entry.status };
    this.values.update(v => ({ ...v, ...moved }));
    this.baseline.update(v => ({ ...v, ...moved }));
    this.stored.update(s => (s === null ? s : { ...s, ...moved }));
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

  /** A pack scanned on a new batch: what it says goes into the boxes, and an unknown barcode waits for the save. */
  protected onPack(p: Pack): void {
    if (p.product) this.set('product_id', p.product.product_id);
    if (p.lot) this.set('lot_number', p.lot);
    if (p.expiry) this.set('expiry_date', p.expiry);
    this.newBarcode = p.product ? null : p.gtin;
  }

  /**
   * The camera on a material's «Barcode»: what it read is asked of the
   * server as a scanned pack is (`GET /api/stock/scan`), which finds the GTIN
   * in a 2D code as well as a plain one, and the box takes it as the digits
   * under the bars. Another material carrying it already is said here and now;
   * the save would refuse it anyway (StockService::rowErrors).
   */
  protected async onBarcodeRead(code: string): Promise<void> {
    this.barcodeSaid.set(null);
    try {
      const p = await this.api.get<Pack>('stock/scan', { code: code.trim() }, true);
      this.set('gtin', p.gtin.replace(/^0+(?=\d{13})/, ''));
      if (p.product && p.product.product_id !== this.id()) {
        this.barcodeSaid.set({ text: this.i18n.t('«%s» already has this barcode.', p.product.name), bad: true });
      }
    } catch (e) {
      this.barcodeSaid.set({ text: apiErrors(e).map(m => this.i18n.t(m)).join(' '), bad: true });
    }
  }

  /**
   * After a new batch is saved: the scanned barcode no material had goes on
   * the material the batch was saved with — through the material's own save
   * (`PUT /records/products/…`), so it is checked, logged and kept unique like
   * a barcode typed on its card. A material that already has one keeps it: a
   * second pack size is a second barcode, and which one the card shows is the
   * clinic's to choose.
   */
  private async learnBarcode(): Promise<{ said: string[]; failed: boolean }> {
    const gtin = this.newBarcode;
    const product = String(this.values()['product_id'] ?? '');
    this.newBarcode = null;
    if (!gtin || !product) return { said: [], failed: false };
    try {
      const path = `records/products/${encodeURIComponent(product)}`;
      const stored = (await this.api.get<{ data: Values }>(path, {}, true)).data;
      if (stored['gtin']) return { said: [], failed: false };
      await this.api.put(path, { ...stored, gtin });
      this.meta.invalidate('products');

      return { said: [this.i18n.t('The material now carries the barcode %s.', gtin.replace(/^0+(?=\d{13})/, ''))], failed: false };
    } catch (e) {
      return { said: apiErrors(e).map(m => this.i18n.t(m)), failed: true };
    }
  }

  protected set(name: string, value: string | null): void {
    this.values.update(v => {
      const next = { ...v, [name]: value };
      // A field this one decides (the Registry's 'forced') takes its value with it:
      // «No» to messages is «No» to the portal's invitation, there and then, as
      // the server would save it anyway (RecordService::normalize).
      for (const [other, f] of Object.entries(this.m().fields)) {
        if (f.forced?.by === name && value === f.forced.when) next[other] = f.forced.value;
      }

      return next;
    });
    // Typing into a refused field takes the message away: it was about what
    // was in the box, and the box has changed.
    if (this.badFields().has(name)) {
      this.badFields.update(b => {
        const left = new Map(b);
        left.delete(name);

        return left;
      });
    }
  }

  /** Whether another field decides this one right now (the Registry's 'forced'), so its box is locked. */
  protected forced(f: FieldMeta): boolean {
    return !!f.forced && this.values()[f.forced.by] === f.forced.when;
  }

  /** A linked box left holding text that names no record (shared/combobox.ts). */
  protected setUnmatched(name: string, bad: boolean): void {
    this.unmatchedFields.update(s => {
      const now = new Set(s);
      if (bad) {
        now.add(name);
      } else {
        now.delete(name);
      }

      return now;
    });
  }

  /** A visit's materials as they were stored, said by the form that loaded them. */
  protected materialsLoaded(rows: MaterialRow[]): void {
    this.materialsBaseline.set(rows);
  }

  /** The same for a prescription's medicines — the empty one a new card opens with included. */
  protected itemsLoaded(rows: MedicineRow[]): void {
    this.itemsBaseline.set(rows);
  }

  /**
   * The card after a save it stays on: the row the server wrote back into the
   * boxes, so they say what was saved rather than what was typed — a phone
   * stripped to its digits, a decimal to its two places, the description an
   * entry is named by, and the columns the app keeps itself (its paid amount
   * and status). Into the **baseline** as well, or the card would count its
   * own save as unsaved work and ask about it on the way out; and nothing is
   * left of the way out itself, since the reader is still here.
   *
   * A visit's materials stay as they are drawn — they were just saved in the
   * same transaction — so the baseline takes them as they stand, and a
   * prescription's medicines likewise.
   */
  private settle(data?: Values): void {
    if (!data) return;
    const v: Values = {};
    for (const [name, f] of Object.entries(this.m().fields)) v[name] = toInput(f, data[name]);
    this.values.set(v);
    this.baseline.set(v);
    this.stored.set(data);
    if (this.isVisit()) this.materialsBaseline.set(this.materials());
    if (this.isPrescription()) this.itemsBaseline.set(this.items());
    this.leaving = false;
  }

  /**
   * The question before saving was cancelled [427]: nothing is saved, and the
   * boxes go back to what the record holds — the saved row, as it was loaded
   * or last saved (`baseline`) — rather than keeping a change the clinic has
   * just said no to.
   */
  private revert(): void {
    this.values.set({ ...this.baseline() });
    this.errors.set([]);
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

  /**
   * The name this record **kept** of a linked one that has since been deleted
   * (the Registry's `keeps_name`, in `patient_id` → `patient_name`): the card
   * says under the empty box what it was, so a charge or an appointment whose
   * pet is gone still reads as what it was about. Off the **stored** row, since
   * it is not a field and nothing types into it — and only while the box is
   * empty: choosing a record here says what this is about now, and saving
   * clears the kept name (App\Support\Tenant::links).
   */
  protected keptName(name: string): string {
    const stored = this.stored();
    return stored && !this.values()[name] ? (stored[name.replace(/_id$/, '_name')] ?? '') : '';
  }

  /** Delete this record (asking first, with what goes with it), then back to the page the user came from. */
  protected async remove(): Promise<void> {
    this.errors.set([]);
    try {
      if (await this.deleter.confirmAndDelete(this.table(), this.id()!, this.describeStored())) {
        this.leaving = true; // the record is gone: nothing to save and nothing to ask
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
      this.leaving = true; // this record has been merged away; load() clears the flag
      this.router.navigate(['/records', this.table(), r.id]);
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.merging.set(false);
    }
  }

  /** One stored value as the card says it: a linked record by name, an option by its label, a time to the minute. */
  private shown(col: string): string {
    const f = this.m().fields[col];
    const v = (this.stored() ?? {})[col];
    if (v == null || v === '') return '';
    if (f?.type === 'fk') return this.options()[col]?.find(o => o.id === v)?.label ?? '';
    if (f?.type === 'enum') return this.meta.enumLabel(f, String(v));
    return f?.type === 'datetime' ? String(v).slice(0, 16).replace('T', ' ') : String(v);
  }

  /**
   * A field the card only reads (the Registry's `readonly`: an entry's paid
   * amount and its status, which a payment moves and nothing else), as the
   * card says it — money as the language writes euro, an option by its label,
   * a linked record by name. Read off `values()` and not off the stored row,
   * so a new record shows what it is being created with and a payment taken on
   * the card below moves the figure where the reader is looking.
   */
  protected readText(name: string): string {
    const f = this.m().fields[name];
    const v = (this.values()[name] ?? '').trim();
    if (!f || v === '') return '—';
    if (f.type === 'enum') return this.meta.enumLabel(f, v);
    if (f.type === 'fk') return this.options()[name]?.find(o => o.id === v)?.label ?? v;

    return f.type === 'decimal' && f.money ? money(+v, this.i18n.lang()) : v;
  }

  /**
   * The column that names a record of this table: the display one — or, for a
   * record named by its own code (a use of a material), the material, since
   * the code is shown nowhere any more.
   */
  private nameCol = computed(() => {
    const m = this.m();

    return m.display === m.pk && m.fields['product_id'] ? 'product_id' : m.display;
  });

  /** What the card is about, and now the heading itself: «Λούνα», «2026-11-03». */
  protected name = computed(() => (this.stored() ? this.shown(this.nameCol()) : ''));

  /**
   * The line under the heading, from the fields the Registry names
   * ('subtitle'): each said the way the card itself says it, empties
   * dropped, and an animal's age worked out from its date of birth — the one
   * thing here that is not a field, and the thing a vet reads most.
   */
  protected subtitle = computed<string[] | null>(() => {
    if (!this.stored()) return null;
    const parts = (this.m().subtitle ?? [])
      .map(c => (c === 'age' ? ageText(this.i18n, this.stored()?.['date_of_birth'] as string | undefined) : this.plain(c)))
      .filter(Boolean);

    return parts.length ? parts : null;
  });

  /**
   * A field for the subtitle. The same as shown(), except that a linked
   * record is named plainly: shown() reads the **dropdown's** label, which
   * for owners carries the phone to tell namesakes apart («Μαρία
   * Παπαδοπούλου (6901234567)»), and a line of facts under a heading is not
   * a dropdown. The option's `info` holds the plain name where a field asks
   * for one (show_parent / show_contact).
   */
  private plain(col: string): string {
    const f = this.m().fields[col];
    if (f?.type !== 'fk') return this.shown(col);
    const v = (this.stored() ?? {})[col];
    const option = v == null ? undefined : this.options()[col]?.find(o => o.id === v);
    // Only where that `info` is a record of the field's **own** table, which
    // is what an owner's is. A patient's is the record shown under the box
    // instead — its owner ('show_parent') — so reading the name off it
    // called a stay's «Λέων» «Δήμητρα Λοιμπράκη», the first thing a ward's
    // card said about an animal being whose it is.
    const info = option?.info;
    const plain = info && info.table === f.ref ? info.label : undefined;

    return plain ?? option?.label ?? '';
  }

  /**
   * The record as the delete question names it: its name (or time…), with its
   * patient when it has one — and with the name it **kept** of either where
   * that record has been deleted, so the question never falls back to the
   * row's own code.
   */
  private describeStored(): string {
    const col = this.nameCol();
    const name = this.shown(col) || this.keptName(col);
    // A link to a pet, never a pet's own code: on a patient's card `patient_id` is
    // its own, and the question read «Διαγραφή του ασθενή «Άρης — P019»;».
    const patient = col !== 'patient_id' && this.m().fields['patient_id']?.type === 'fk'
      ? this.shown('patient_id') || this.keptName('patient_id') : '';

    return patient ? `${name} — ${patient}` : name;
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

  /**
   * What the form itself refuses, before anything is sent: a required box left
   * empty, a linked box holding text that names no record, and a value that
   * doesn't fit its kind of field. The browser used to do this — the form
   * carries `novalidate` now — and it said so in its own language and its own
   * bubble, naming nothing a reader could act on. This says which field and
   * why, in the clinic's language, opens the folding part holding it (through
   * `groups()`'s `mustFill`) and puts the reader in the box.
   *
   * It pre-empts the browser and no more: lengths, dates against each other
   * and every cross-field rule stay the server's, which is the only place they
   * can be trusted anyway.
   */
  private validate(): boolean {
    const bad = new Map<string, string>();
    for (const fd of this.fields()) {
      // A field the reader cannot type into is never the thing to put right:
      // whatever it holds is the app's own (the server fills it in from the
      // stored row), and there is no box here to send them to.
      if (fd.f.readonly) continue;
      const value = (this.values()[fd.name] ?? '').trim();
      if (this.unmatchedFields().has(fd.name)) {
        bad.set(fd.name, 'Choose an option from the list');
      } else if (fd.f.required && value === '') {
        bad.set(fd.name, 'This field needs filling in.');
      } else if (value !== '' && !fits(fd.f, value)) {
        bad.set(fd.name, 'Check this value.');
      }
    }
    this.badFields.set(bad);
    if (!bad.size) return true;
    const first = [...bad.keys()][0];
    this.flash.next(bad.size === 1
      ? this.i18n.t('Check «%s».', this.meta.fieldLabel(this.table(), first))
      : this.i18n.t('%d fields need your attention.', bad.size), 'danger');
    // After the part holding it has been opened, which is this same change.
    setTimeout(() => {
      const box = document.getElementById(`f-${first}`);
      box?.scrollIntoView({ block: 'center', behavior: 'smooth' });
      box?.focus();
    });

    return false;
  }

  protected async save(event: Event): Promise<void> {
    event.preventDefault();
    if (this.saving()) return;
    if (!this.validate()) return;
    this.saving.set(true);
    this.errors.set([]);
    const table = this.table();
    try {
      // Calling it off (an appointment set to Cancelled): ask about telling the
      // owner while there is still a chance to say no. Cancelling the question
      // saves nothing at all.
      const tell = await this.askCalledOff();
      if (tell === null) return this.revert();
      // Moved to another time, and not called off at the same moment: the owner
      // heard the old time, so offer to write to them about the new one.
      const retell = this.beingCalledOff() ? [] : await this.askMoved();
      if (retell === null) return this.revert();
      // A visit goes with its materials, and a prescription with its medicines
      // (one transaction either way: a refused row saves nothing).
      const [path, body] = this.isVisit()
        ? ['visits', { ...this.values(), materials: this.materials() }]
        : this.isPrescription()
          ? ['prescriptions', { ...this.values(), items: this.items() }]
          : [`records/${table}`, this.values()];
      const r = this.isNew()
        ? await this.api.post<Saved>(path, body)
        : await this.api.put<Saved>(`${path}/${encodeURIComponent(this.id()!)}`, body);
      this.meta.invalidate(table);
      // The menu's badges count what is pending and what is in the ward, and
      // this may have been one of them: an ask answered here leaves «pending»,
      // an ask the clinic typed in itself arrives in it, an animal admitted
      // joins the ward and a stay discharged — or put back in — is an ordinary
      // save of its status (core/nav-counts.ts).
      this.counts.changed(table);
      if (this.isVisit()) {
        ['stock_usage', 'stock_batches', 'products'].forEach(t => this.meta.invalidate(t));
      }
      if (this.isPrescription()) {
        // The medicines, and what a ticked one has just put among the animal's own.
        ['prescription_items', 'medications'].forEach(t => this.meta.invalidate(t));
      }
      // Only now that it really is off: the record is still there to be marked.
      const picked = [...tell, ...retell];
      const told = await this.off.tell(this.m().notify?.about, this.id()!, picked.filter(c => !VET_CHOICES.includes(c)));
      // And the vets, where their boxes were left ticked: the change, the
      // cancellation, or both for an appointment given to another vet.
      const vet = this.isNew() ? { said: [] as string[], failed: false, sent: false } : await this.vetRetell.send(this.id()!, picked);
      if (vet.sent) this.vetSent.update(n => n + 1);
      // A new appointment with a vet who has an email: whether to invite them [434].
      const invited = this.isNew() && table === 'appointments'
        ? await this.vetRetell.offerNew(String(r.data?.[this.m().pk] ?? ''), String(this.values()['veterinarian_id'] ?? ''),
          String(this.values()['start_time'] ?? ''))
        : { said: [] as string[], failed: false };
      // A batch whose pack's barcode was on no material: the material now carries it.
      const learnt = table === 'stock_batches' && this.isNew() ? await this.learnBarcode() : { said: [] as string[], failed: false };
      // Saved, and still worth a word: a room booked twice over is a warning,
      // never a refusal, so it rides with the message in amber.
      const warned = r.warnings ?? [];
      this.flash.next([r.message, ...warned, ...told.said, ...vet.said, ...invited.said, ...learnt.said].join(' '),
        warned.length || told.failed || vet.failed || invited.failed || learnt.failed ? 'warning' : 'success');
      this.leaving = true; // saved: nothing left to ask about on the way out
      // **Saving never takes the reader off the record.** A new one opens on
      // its own card — what was just created is what they are working on, and
      // the card is where everything a list hasn't got is: the files, the
      // photo, the charges, the related records, the owner's own contact block
      // — and an edit simply stays where it is, which is the same rule read at
      // the other end. A save is a comma and not a full stop: the reader is
      // still on the card, usually with more to do on it, and being put back
      // on the list meant finding the row again and clicking in.
      // The way out is unchanged either way: ?return= travels onto the new
      // card, so Cancel — and the Delete — still go back where the reader
      // started (a calendar, an owner's card, a list), and only `return`
      // travels, the rest of a new record's address being the pre-fill it has
      // now been saved with.
      const created = this.isNew() ? String(r.data?.[this.m().pk] ?? '') : '';
      if (created) {
        const back = this.query().get('return');
        // `replaceUrl` [246]: the card the record was just created on takes the
        // **place** of the empty form in the trail instead of being pushed
        // after it. The form is gone — what it was for has been saved, and it
        // would open blank again (its pre-fill is in the address, not the
        // record) — so going back from here, by the bar's arrow or by the
        // browser's own button, is going back to where the reader *started*:
        // the list, the calendar, the owner's card. Nothing points into an
        // entry once it is replaced, so the one «new» page in the trail is the
        // one that is still being typed into.
        await this.router.navigate(['/records', table, created], { queryParams: back ? { return: back } : {}, replaceUrl: true });
        // At the card's top. The form just left was every section open and as
        // tall as the record is long, the card it lands on is folded and short,
        // and a pushState keeps the scroll it had — so without this the reader
        // is put down somewhere near its foot.
        window.scrollTo({ top: 0 });
      } else {
        this.settle(r.data);
      }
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
    // The owner's boxes, and the vet's where the vet had it in their calendar.
    const owner = this.off.choices(await this.off.offer(this.table(), this.id()!, this.m().notify!.about));
    const choices = [...owner, ...(this.table() === 'appointments' ? await this.vetRetell.cancelChoices(this.id()!) : [])];
    if (!choices.length) return [];
    const answer = await this.dialog.ask({
      title: this.i18n.t(`Cancel the ${this.m().singular.toLowerCase()} «%s»?`, this.describeStored()),
      choices,
      // The owner's heading only over the owner's boxes: the vet's carries its own.
      choicesTitle: owner.length ? this.off.title() : undefined,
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
    const at2 = at(this.values()[notify.due]);
    const moved = at2 !== '' && at2 !== at(stored[notify.due]) ? at2 : '';
    // The owner is told about the hour only; the vet's calendar holds the
    // event's end, its animal and its reason as well, so any of them changing
    // leaves the vet's copy out of date [419].
    const values = this.values();
    const text = (f: string): string => String(values[f] ?? '').trim();
    // Given to another vet (or to none) [421]: the one who has it is sent the
    // cancellation and the new one the invitation, whatever else changed.
    const vetChanged = text('veterinarian_id') !== String(stored['veterinarian_id'] ?? '').trim();
    const vetStale = this.table() === 'appointments' && (vetChanged || !!moved || at(values['end_time']) !== at(stored['end_time'])
      // The room too [426]: it is in the event's place and in its details.
      || ['patient_id', 'reason', 'room_id'].some(f => text(f) !== String(stored[f] ?? '').trim()));
    const owner = moved ? this.off.choices(await this.off.offer(this.table(), this.id()!, notify.about, moved)) : [];
    // Given a vet for the first time, still scheduled: whether to invite them [435].
    const firstVet = vetChanged && !String(stored['veterinarian_id'] ?? '').trim() && !!text('veterinarian_id')
      && text('status') === 'scheduled';
    const vet = this.table() !== 'appointments' ? []
      : firstVet ? await this.vetRetell.firstChoices(text('veterinarian_id'), text('start_time'))
        : vetStale ? await this.vetRetell.changeChoices(this.id()!, vetChanged ? text('veterinarian_id') : undefined) : [];
    const choices = [...owner, ...vet];
    if (!choices.length) return [];
    const answer = await this.dialog.ask({
      // An edit on the card is an update, whatever it changed [422]; the new
      // hour, where there is one, is said under it.
      title: this.i18n.t('Update the appointment?'),
      message: [this.describeStored(), moved ? this.i18n.t('New time: %s', moved) : ''].filter(part => !!part).join(' · '),
      choices,
      choicesTitle: owner.length ? this.off.movedTitle() : undefined,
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

  /**
   * A new prescription renewing this medication: the animal it is for, the
   * medication to write the first medicine out of, and this card to come back
   * to. The pet is passed as the pre-fill any new record takes from the URL;
   * the medicine itself is the medicines' own doing (shared/prescription-items.ts).
   */
  protected renewParams(medication: string): Record<string, string> {
    const patient = this.stored()?.['patient_id'];
    return { ...(patient ? { patient_id: patient } : {}), from_medication: medication, return: this.router.url };
  }

  protected viewAllParams(fk: string): Record<string, string> {
    return { [fk]: this.id()!, sort: this.meta.table(this.table())!.pk, dir: 'desc' };
  }

  /** Whether a part of the card has been opened, and so whether what it holds is drawn at all. */
  protected sectionOpen(name: string): boolean {
    return this.openedSections().has(name);
  }

  /** It has been opened: what it holds is drawn from now on, and loads itself. */
  protected openSection(name: string): void {
    if (this.openedSections().has(name)) return;
    this.openedSections.update(open => new Set(open).add(name));
  }

  protected setChildTotal(table: string, total: number): void {
    this.childTotals.update(t => ({ ...t, [table]: total }));
  }

  /**
   * How many rows have been deleted out of the lists on this card, counted so
   * that a card drawn from the **same** rows can be read again. A list keeps
   * itself (§3), but «Current medications» over a patient's Medications list
   * is a second reading of those rows and had no way of hearing that one of
   * them was gone — it went on naming a medicine the list below no longer
   * held, which is the card contradicting itself on one screen.
   *
   * Only the medications are counted, because that is the one card here that
   * reads a child list's rows: a delete anywhere else would be a read nobody
   * is waiting for.
   */
  protected medicationDeletes = signal(0);
  protected childRowDeleted(table: string): void {
    if (table === 'medications') this.medicationDeletes.update(n => n + 1);
  }
}

function hhmm(min: number): string {
  return `${String(Math.floor(min / 60)).padStart(2, '0')}:${String(min % 60).padStart(2, '0')}`;
}

/**
 * Whether a typed value is the shape its kind of field takes — exactly what
 * the browser checked off the `type`, `pattern`, `min` and `max` the boxes
 * still carry, now that the form tells it to keep quiet (`novalidate`). The
 * boxes already refuse most of this as it is typed (`setDigits`,
 * `setDecimal`), so this is the last word rather than the first, and anything
 * it lets through the server still checks.
 */
function fits(f: FieldMeta, v: string): boolean {
  switch (f.type) {
    case 'email':
      return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v);
    case 'phone':
      return /^\d{3,20}$/.test(v);
    case 'vat':
      return /^\d{9}$/.test(v);
    case 'integer':
      return /^\d+$/.test(v) && Number(v) >= (f.min ?? 0) && (f.max === undefined || Number(v) <= f.max);
    case 'decimal':
      return new RegExp(`^\\d+([.,]\\d{1,${f.decimals ?? 2}})?$`).test(v);
    default:
      return true;
  }
}

/** Database value → form value (date-and-time fields are held as "YYYY-MM-DDTHH:mm"). */
function toInput(f: FieldMeta, v: string | number | null | undefined): string | null {
  if (v == null) return null;
  v = String(v);
  return f.type === 'datetime' ? v.slice(0, 16).replace(' ', 'T') : v;
}
