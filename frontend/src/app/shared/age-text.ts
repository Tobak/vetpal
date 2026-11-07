import { I18n } from '../core/i18n';

/**
 * How old an animal is, written out: «4 ετών», «7 μηνών», «3 εβδομάδων».
 *
 * A vet reads a patient's age constantly — it is the first thing a dose, a
 * vaccination schedule and a diagnosis hang on — and VetPal stored the date
 * of birth and never once said the age. [153] took the date off the list
 * because the card was where it was read; this is what the card should have
 * been saying all along.
 *
 * Built in the browser rather than by the server, for the reason
 * shared/repeat-text.ts is: the phrase is a translation and each language
 * puts it differently, so each unit is a string of its own and never a
 * number glued to a label. Under a month it counts weeks, because that is
 * how a litter is talked about; «0 months» tells a vet nothing.
 *
 * Empty for no date, and for a date in the future — a typo in a birthday
 * should read as nothing rather than as a negative age.
 */
export function ageText(i18n: I18n, dateOfBirth: string | null | undefined, on: Date = new Date()): string {
  if (!dateOfBirth) return '';
  const born = new Date(dateOfBirth + 'T00:00:00');
  if (Number.isNaN(born.getTime()) || born > on) return '';

  let months = (on.getFullYear() - born.getFullYear()) * 12 + (on.getMonth() - born.getMonth());
  if (on.getDate() < born.getDate()) months--;

  if (months >= 24) return i18n.t('%d years old', Math.floor(months / 12));
  if (months >= 12) {
    const rest = months - 12;
    // A year and a bit is said as both, which is the age that matters most:
    // «1 year 4 months» is a different animal from «1 year 11 months».
    return rest ? i18n.t('1 year %d months old', rest) : i18n.t('1 year old');
  }
  if (months >= 1) return i18n.t('%d months old', months);

  const days = Math.floor((on.getTime() - born.getTime()) / 86400000);
  const weeks = Math.floor(days / 7);
  if (weeks >= 1) return i18n.t('%d weeks old', weeks);

  return i18n.t('%d days old', Math.max(days, 0));
}
