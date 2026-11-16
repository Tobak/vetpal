/**
 * How an owner's appointment request is **named**, in one place.
 *
 * The strings are the Registry's own labels, written exactly as `/api/meta`
 * hands them over in English, so they go through the three dictionaries like
 * any other label (`core/lang-{el,es,it}.ts`) and the four places that say
 * them cannot drift apart: the owner's own form in the portal
 * (`portal/portal-request.ts`), the list of what they asked for
 * (`portal/portal-requests.ts`), the clinic's dashboard queue
 * (`pages/dashboard-page.ts`) and an appointment's own card
 * (`shared/request-card.ts`).
 *
 * They were a copy each until [203], which is exactly when a fourth was about
 * to be written — the comment over three of them already said they had to
 * agree, which is a thing to state once rather than to promise in three
 * places.
 *
 * `PARTS` and `URGENCIES` are the same codes **in the order an owner reads
 * them**, for the form that offers them; the maps answer for a stored code
 * wherever one is being shown.
 */

/** The parts of a day an owner may ask for, in the order the form offers them. */
export const PARTS = ['morning', 'midday', 'evening', 'any'] as const;

/**
 * The hours each part means are the server's
 * (`App\Services\AppointmentRequestService::parts()`, worked out from the
 * Registry's own clinic hours); these are only the words for them.
 */
export const PART_WORDS: Words = {
  morning: 'Morning (08:00–12:00)',
  midday: 'Midday (12:00–16:00)',
  evening: 'Evening (16:00–20:00)',
  any: 'Any time',
};

export const URGENCIES = ['asap', 'this_week', 'whenever'] as const;

export const URGENCY_WORDS: Words = {
  asap: 'As soon as possible',
  this_week: 'This week',
  whenever: 'No hurry',
};

/** What became of an ask. The clinic never sees «withdrawn» as a choice; an owner makes it. */
export const STATUS_WORDS: Words = {
  pending: 'Pending',
  booked: 'Booked',
  declined: 'Declined',
  withdrawn: 'Withdrawn',
};

/**
 * Partial on purpose, and read through `wordFor` because of it: these are
 * looked up by a code that came **out of the database**, which a dictionary
 * written here cannot promise to know. A plain `Record<string, string>` would
 * say every string has a word, and then the `?? code` that keeps a strange
 * one readable looks like dead code to the compiler.
 */
type Words = Partial<Record<string, string>>;

/**
 * The badge an urgency wears. Red is for what will not wait and nothing else
 * (SKILLS §4: colour means state here), so only `asap` carries it.
 */
export function urgencyCss(urgency: string): string {
  return urgency === 'asap' ? 'text-bg-danger' : urgency === 'this_week' ? 'text-bg-warning' : 'text-bg-secondary';
}

/**
 * The code's word, falling back to the code itself for one nobody has named —
 * a row written before an option was renamed, say. Still goes through `t()`
 * at the call site like any other label.
 */
export function wordFor(words: Words, code: string): string {
  return words[code] ?? code;
}
