import { I18n } from '../core/i18n';

/**
 * How long an animal has been in: «1 νύχτα», «4 νύχτες».
 *
 * Counted in **midnights** and not in hours, which is how a ward and an owner
 * both count a stay — an animal in at 23:00 and out at 09:00 has been in one
 * night, not «10 hours» — and counted in the **reader's own clock**, the way an
 * animal's age is worked out from its date of birth (shared/age-text.ts)
 * rather than by the server.
 *
 * One night and many are separate strings, as every other counted thing in the
 * app is: «1 νύχτες» is not Greek.
 *
 * `to` left out is now, which is what an open stay is read against: the
 * dashboard's board draws this figure for an animal still in the building. A
 * closed stay passes the hour it left, and nothing in between ever reads as a
 * negative number of nights.
 *
 * **Empty for a stay that has not seen a midnight**, rather than «0 nights»:
 * what to say about one is the reader's question and not the counter's. The
 * dashboard says «Came in today» of an animal that is still in; a report whose
 * two hours are printed right above the figure says nothing at all.
 */
export function nightsText(i18n: I18n, from: string | null | undefined, to?: string | null): string {
  if (!from) return '';
  const came = new Date(from.replace(' ', 'T'));
  const left = to ? new Date(to.replace(' ', 'T')) : new Date();
  if (isNaN(came.getTime()) || isNaN(left.getTime())) return '';

  const nights = Math.floor((midnight(left) - midnight(came)) / 86_400_000);
  if (nights < 1) return '';

  return nights === 1 ? i18n.t('1 night') : i18n.t('%d nights', nights);
}

/** The start of that day in the reader's own time zone. */
function midnight(d: Date): number {
  return new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
}
