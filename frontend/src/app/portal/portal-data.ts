import { BACKEND } from '../core/api';
import { Lang } from '../core/i18n';

/**
 * What the portal's two reads hand over (App\Services\PortalService), and the
 * few things both its pages do with it.
 *
 * Every row carries the clinic it belongs to, because that is what makes it
 * one record rather than another: codes repeat between practices, so
 * `clinic_id` and the code together are a pet, a visit or an appointment, and
 * both are in every link the portal draws.
 */

export interface PortalClinic {
  id: number;
  name: string;
  email: string;
  /** The practice's letterhead details; null where it has not filled one in. */
  phone: string | null;
  address: string | null;
  town: string | null;
  postal_code: string | null;
}

export interface PortalPet {
  clinic_id: number;
  id: string;
  name: string;
  species: string;
  breed: string;
  breed_note?: string | null;
  sex: string | null;
  date_of_birth: string | null;
  microchip: string | null;
  color: string | null;
  sterilized: string | null;
  rabies_vaccinated_on: string | null;
  passport_number: string | null;
  died_on: string | null;
  /** The attachment id of the animal's picture, if the clinic has one; null: none. */
  photo_id: number | null;
  /**
   * Its stay **still going** [367], or null: when it came in, why, when the
   * clinic expects it home and who is looking after it. Never the cage, the
   * ward's orders or the clinic's notes (PortalRepository::currentStays).
   * Not sent with the history sheet's pet, which lists every stay itself.
   */
  in_hospital?: PortalCurrentStay | null;
}

export interface PortalCurrentStay {
  id: string;
  admitted_at: string;
  reason: string | null;
  /** A date: what the owner is told to expect. */
  expected_discharge: string | null;
  vet: string | null;
}

export interface PortalAppointment {
  clinic_id: number;
  id: string;
  patient_id: string;
  patient: string;
  start_time: string;
  end_time: string | null;
  status: string;
  reason: string | null;
  vet: string | null;
}

export interface PortalReminder {
  clinic_id: number;
  id: number;
  patient_id: string;
  patient: string;
  due_date: string;
  title: string;
}

export interface PortalVisit {
  clinic_id: number;
  id: string;
  patient_id: string;
  patient: string;
  visit_date: string;
  weight_kg: string | null;
  complaint: string | null;
  diagnosis: string | null;
  treatment: string | null;
}

/**
 * A prescription their vet wrote, with the medicines on it. The one thing in
 * the portal an owner is not merely shown but entitled to hold — so it is read
 * in full here, and printable.
 *
 * What the clinic wrote to itself (the prescription's notes) is not in it, as
 * a visit's notes are not: what is meant for the owner is on the medicines.
 */
export interface PortalPrescription {
  clinic_id: number;
  id: string;
  patient_id: string;
  patient: string;
  issued_on: string;
  valid_until: string | null;
  cascade_use: string;
  vet: string | null;
  medicines: PortalMedicine[];
}

export interface PortalMedicine {
  id: string;
  medicine: string;
  form: string | null;
  strength: string | null;
  quantity: string | null;
  dose: string | null;
  frequency: string | null;
  route: string | null;
  days: number | null;
  warnings: string | null;
  withdrawal_period: string | null;
}

/**
 * What the animal is taking at home **right now** — the one thing on its
 * page the owner is not reading about but doing. The clinic's own notes on
 * it, and the visit it came off, are not in the payload.
 */
export interface PortalMedication {
  clinic_id: number;
  id: string;
  patient_id: string;
  drug: string;
  dose: string | null;
  frequency: string | null;
  route: string | null;
  start_date: string;
  end_date: string | null;
}

/**
 * An appointment the owner has **asked** their clinic for — the one thing in
 * the portal they wrote themselves.
 *
 * It carries a day and a part of the day and **no hour**, and that is not a
 * simplification: VetPal has one set of clinic hours for every practice, no
 * opening days, no holidays, no vet schedules and no stored appointment
 * length, so a grid of free hours would be a guess shown as a fact — and the
 * only honest version of one would show a client when the practice is empty.
 * The clinic reads the ask and books the time; the owner then learns the hour
 * the way they always have, from the appointment itself.
 *
 * `appointment_id` is what it became, once the clinic has answered. The
 * clinic's own note on a request is not here, and never comes down the wire.
 */
export interface PortalRequest {
  clinic_id: number;
  id: string;
  patient_id: string | null;
  patient: string;
  preferred_date: string;
  second_date: string | null;
  /** morning | midday | evening | any — the Registry's own options. */
  part_of_day: string;
  /** asap | this_week | whenever. */
  urgency: string;
  reason: string | null;
  /** pending | booked | declined | withdrawn. */
  status: string;
  appointment_id: string | null;
  requested_at: string | null;
  answered_at: string | null;
}

/**
 * A time the animal was kept in, as the **history sheet** reads it: when it
 * came in, when it went home, why, how it ended, and the discharge summary —
 * which the clinic writes for the owner to take away («how it went, what to
 * watch for, what to give»).
 *
 * The cage is not in it, for the reason an appointment's room is not: an owner
 * is told what was done, never where in the building. Nor are the ward's
 * standing orders or the clinic's own notes.
 */
export interface PortalStay {
  clinic_id: number;
  id: string;
  patient_id: string;
  admitted_at: string;
  discharged_at: string | null;
  /** in | discharged | died | referred — the Registry's own options. */
  status: string;
  reason: string | null;
  discharge_notes: string | null;
  vet: string | null;
}

export interface PortalFile {
  clinic_id: number;
  id: number;
  patient_id: string;
  patient: string;
  kind: string;
  title: string;
  document_date: string | null;
  original_name: string;
  mime: string;
  size: number;
  shared_at: string;
  /** DICOM: what makes a study one line of the list and one load of the viewer. */
  study_uid?: string | null;
  series_uid?: string | null;
  instance_number?: number | null;
  modality?: string | null;
  body_part?: string | null;
}

export interface PortalHomePayload {
  clinics: PortalClinic[];
  pets: PortalPet[];
  appointments: PortalAppointment[];
  reminders: PortalReminder[];
  files: PortalFile[];
  /** What they have asked for and not yet been given, at every practice. */
  requests: PortalRequest[];
  /** Whether any of their clinics sells anything in the portal (the «Order» button). */
  shop?: boolean;
  /** The names of the kinds of file, in English; the browser's dictionaries translate them. */
  kinds: Record<string, string>;
}

/**
 * Something a clinic sells in the portal (App\Services\ProductOrderService):
 * a material it has marked and priced. Whether there is any on the shelf,
 * never how many; nothing a prescription is needed for is ever here.
 */
export interface PortalProduct {
  clinic_id: number;
  id: string;
  name: string;
  unit: string | null;
  /** food | consumable | other. */
  category: string;
  /** VAT included, two decimals. */
  price: string;
  available: boolean;
}

/** One line of an order, as it was when it was placed. */
export interface PortalOrderLine {
  name: string;
  unit: string | null;
  quantity: number;
  price: string;
}

/**
 * An order to collect and pay for at the clinic. The clinic's own note on it
 * never comes down the wire.
 */
export interface PortalOrder {
  clinic_id: number;
  id: string;
  /** pending | ready | collected | declined | withdrawn. */
  status: string;
  message: string | null;
  total: string;
  ordered_at: string | null;
  ready_at: string | null;
  answered_at: string | null;
  lines: PortalOrderLine[];
}

export interface PortalShopPayload {
  clinics: { id: number; name: string }[];
  products: PortalProduct[];
  orders: PortalOrder[];
}

export interface PortalPetPayload {
  pet: PortalPet;
  clinic: PortalClinic;
  appointments: PortalAppointment[];
  past_appointments: PortalAppointment[];
  reminders: PortalReminder[];
  /** What it is taking at home today. */
  medications: PortalMedication[];
  visits: PortalVisit[];
  prescriptions: PortalPrescription[];
  files: PortalFile[];
  /** What has been asked for this animal, answered or not. */
  requests: PortalRequest[];
  kinds: Record<string, string>;
}

/**
 * What GET /api/portal/pets/{clinic}/{id}/history hands over: the clinic's own
 * clinical-history sheet (App\Services\DocumentService::history) read the
 * portal's way — the animal, the practice's letterhead, and what was done,
 * newest first, with nothing the clinic wrote to itself in any part of it.
 *
 * `cut` names the parts whose oldest rows are past the cap (`limit`), so the
 * page can say on screen — never on the paper — that it is not printing all
 * of them.
 */
export interface PortalHistoryPayload {
  pet: PortalPet;
  clinic: PortalClinic;
  /** Whom the sheet is about, as the practice that printed it writes their name. */
  owner: { name: string; email: string };
  practice: {
    name: string;
    address: string | null;
    town: string | null;
    postal_code: string | null;
    phone: string | null;
    vat_number: string | null;
    email: string;
  };
  visits: PortalVisit[];
  stays: PortalStay[];
  /** Every medication the animal has been on, not only today's. */
  medications: PortalMedication[];
  prescriptions: PortalPrescription[];
  cut: string[];
  limit: number;
}

/**
 * How the clinic's codes read to an owner, who has never seen them. Written
 * out here rather than taken from the table definitions: the portal is outside
 * the clinic's app and has none of its metadata — its reader is in no clinic —
 * so the codes a row carries are turned into words the dictionaries already
 * hold (the tables' own options, in all three languages).
 *
 * Here and not in a page, because the pet's page and its history sheet read
 * the same codes and a second copy is the thing that drifts.
 */
export const SEX: Record<string, string> = { Male: 'Male', Female: 'Female', Unknown: 'Unknown' };

/** How a medicine is given (medications.route, prescription_items.route). */
export const ROUTE: Record<string, string> = {
  oral: 'By mouth', injection: 'Injection', topical: 'On the skin',
  eye: 'In the eye', ear: 'In the ear', other: 'Other',
};

/** How a stay ended (hospitalizations.status). */
export const STAY_STATUS: Record<string, string> = {
  in: 'In hospital', discharged: 'Discharged', died: 'Died', referred: 'Referred on',
};

/** The animal's picture, served by the portal's own signed-in route (never a public address). */
export function petPhotoUrl(pet: Pick<PortalPet, 'clinic_id' | 'id' | 'photo_id'>): string {
  return `${BACKEND}/api/portal/pets/${pet.clinic_id}/${encodeURIComponent(pet.id)}/photo?v=${pet.photo_id}`;
}

/** A shared file, likewise: the API streams it, the bucket stays private. */
export function fileUrl(id: number): string {
  return `${BACKEND}/api/portal/files/${id}`;
}

/**
 * A date as the reader's language writes it («2 Νοεμβρίου 2026»). The app's own
 * dates come from Intl everywhere (core/i18n.ts), and an owner reads a day, not
 * a code, so nothing here shows a bare Y-m-d.
 */
export function longDate(date: string, lang: Lang): string {
  const at = new Date(`${date.slice(0, 10)}T00:00:00`);
  if (isNaN(at.getTime())) {
    return date;
  }

  return at.toLocaleDateString(locale(lang), { day: 'numeric', month: 'long', year: 'numeric' });
}

/** A day and an hour, for an appointment («2 Νοεμβρίου 2026, 11:00»). */
export function dayAndTime(at: string, lang: Lang): string {
  const when = new Date(at.replace(' ', 'T'));
  if (isNaN(when.getTime())) {
    return at;
  }

  return `${longDate(at, lang)}, ${time(when, lang)}`;
}

/**
 * The hour on a 24-hour clock, whatever the language would do by itself: el-GR
 * writes «05:30 μ.μ.» for what the clinic's own calendar, its lists and its
 * messages all call 17:30, and the owner is reading about the same appointment.
 * It is five characters shorter in a column that must not wrap, as well.
 */
function time(when: Date, lang: Lang): string {
  return when.toLocaleTimeString(locale(lang), { hour: '2-digit', minute: '2-digit', hour12: false });
}

/**
 * The same two, written short for a narrow screen («5 Φεβ 2027»): the month
 * written out is half a phone's width in a column that cannot wrap, and it was
 * squeezing what the day is **about** into forty pixels. `shared/portal-when.ts`
 * is what chooses between them, so nothing here has to know the width.
 */
export function shortDate(date: string, lang: Lang): string {
  const at = new Date(`${date.slice(0, 10)}T00:00:00`);
  if (isNaN(at.getTime())) {
    return date;
  }

  return at.toLocaleDateString(locale(lang), { day: 'numeric', month: 'short', year: 'numeric' });
}

/** A short day and an hour («5 Φεβ 2027, 11:00»). */
export function shortDayAndTime(at: string, lang: Lang): string {
  const when = new Date(at.replace(' ', 'T'));
  if (isNaN(when.getTime())) {
    return at;
  }

  return `${shortDate(at, lang)}, ${time(when, lang)}`;
}

/** How many days from today, for a badge: 0 is today, below 0 is gone by. */
export function daysFromToday(date: string): number {
  const day = new Date(`${date.slice(0, 10)}T00:00:00`);
  const today = new Date();
  today.setHours(0, 0, 0, 0);

  return Math.round((day.getTime() - today.getTime()) / 86400000);
}

function locale(lang: Lang): string {
  return { en: 'en-GB', el: 'el-GR', es: 'es-ES', it: 'it-IT' }[lang];
}
