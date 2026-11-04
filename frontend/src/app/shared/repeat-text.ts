import { I18n } from '../core/i18n';

/**
 * How often a reminder comes round, said in one phrase: «every 3 months»,
 * «every 10 days», «once». The reminders list drew the three 'every_…' fields
 * as three columns whose titles were wider than the 0 in nearly every row
 * (Registry: reminders.computed), and this is what it draws instead; the form
 * still asks for the three numbers.
 *
 * Each unit is a string of its own rather than the field's own label, because
 * a language does not say «κάθε» and «μήνας» the way it says them apart:
 * «κάθε μήνα» wants the accusative, and only the whole phrase can be
 * translated. Two units set read on from each other («every 1 year 6 months»),
 * which is rare but legal — an interval is years + months + days.
 */
export function repeatText(row: Record<string, string | null>, i18n: I18n): string {
  const units: [number, string, string][] = [
    [number(row['every_years']), 'year', '%d years'],
    [number(row['every_months']), 'month', '%d months'],
    [number(row['every_days']), 'day', '%d days'],
  ];
  const parts = units.filter(([n]) => n > 0).map(([n, one, many]) => (n === 1 ? i18n.t(one) : i18n.t(many, n)));

  // All three zero: it happens once, which is what the reminder itself says.
  return parts.length ? i18n.t('every %s', parts.join(' ')) : i18n.t('once');
}

function number(value: string | null | undefined): number {
  const n = Number(value ?? 0);
  return Number.isFinite(n) && n > 0 ? Math.trunc(n) : 0;
}
