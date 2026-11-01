/**
 * Money and the numbers a chart's axis is built from — the two things
 * everything that shows a figure needs and nothing that shows one should
 * write twice.
 *
 * `money()` lived in shared/bill-table.ts, where VetPal's own charging periods
 * are drawn. It is here because the clinic's books (pages/accounting-page.ts,
 * pages/debtors-page.ts, shared/record-table.ts) show euro too, and importing
 * them from that module would pull a whole component into their lazy chunk for
 * one line of formatting.
 */

/** Euro with the cents, and the separators of the language the app is in. */
export function money(eur: number, lang: string): string {
  return '€' + eur.toLocaleString(lang, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

/**
 * A round step (…0.1, 0.2, 0.25, 0.5, 1, 2, 5, 10…) of at least `raw`, for an
 * axis whose gridlines land on numbers a reader recognises.
 */
export function niceStep(raw: number): number {
  const base = 10 ** Math.floor(Math.log10(raw));
  return [1, 2, 2.5, 5, 10].map(f => f * base).find(s => s >= raw) ?? 10 * base;
}
