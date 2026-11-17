/**
 * Moving about VetPal with the keyboard [255]: **Tab belongs to the rail and
 * the arrows to the page**.
 *
 * The app is three pieces of furniture (app.html) and each answers the
 * keyboard in its own way:
 *
 * - the **rail** on the left is the menu, and Tab walks it and nothing else —
 *   item to item, wrapping at the ends, never stepping off into the page
 *   behind it (`railRing` here, the trap itself in app.ts). An arrow is the
 *   way out of it;
 * - the **page** on the right is what the clinic is actually doing — the boxes
 *   of a card and the records of a list — and the arrows move about it as a
 *   grid: ←/→ along a row, ↑/↓ between rows, and at a row's ends ← and → carry
 *   on into the row before and the row after, which is how a table is read;
 * - the **bar** over the page keeps the browser's own plain Tab, as asked: the
 *   back arrow, the search, the theme and the language are furniture about the
 *   app and not about the records, so they are not in either scheme.
 *
 * **What the arrows stop on is the work and not the furniture**: a card's
 * boxes, a folded part's headline, and the links that go to a record. Not the
 * pencil and the bin of a row, not the toolbar, not the filter chips — those
 * are Tab's, which is untouched everywhere but the rail. A **folded** part is
 * a stop of its own and opening it is all that reaching it does: its fields
 * are stops on the next press, which is how the arrows get inside a card that
 * opens as a list of its parts.
 *
 * **A box being typed into keeps the key it needs.** The caret is what ←/→
 * mean inside a word, so they move about the page only from an end of the
 * value (and never while something is selected); ↑/↓ are a textarea's lines,
 * a select's options and a number box's own step, so there they are left
 * alone. Anything drawn **over** the page — a dialog, the lightbox, the
 * search's list, a dropdown, the date picker, the DICOM viewer — answers the
 * arrows for itself, and this does nothing at all while one is up.
 */

/** The four keys, as a direction. */
export type Dir = 'left' | 'right' | 'up' | 'down';

export const ARROWS: Record<string, Dir> = {
  ArrowLeft: 'left', ArrowRight: 'right', ArrowUp: 'up', ArrowDown: 'down',
};

/** «The right»: the page's own area, never the rail and never the bar. */
const PAGE = 'main.app-main';

/** A card's boxes — a combobox and a date picker are inputs like any other. */
const BOXES = 'input:not([type="hidden"]), select, textarea';

/** A folded part of a card: reaching it opens it (shared/section.ts). */
const FOLDED = '.section-head button[aria-expanded="false"]';

/** A link that goes to a record's own card: `/records/{table}/{id}`. */
const RECORD = /\/records\/[^/?#]+\/[^/?#]+/;

/**
 * Something is drawn over the page and answers **every** arrow itself: a
 * question, a picture, the search's answers, the date picker's own month. The
 * viewer is in the list because it is a screen of its own over this one (it
 * steps through the images with ↑/↓ exactly as a radiology viewer does), even
 * though it is an ordinary route inside the frame.
 */
const OVER = '.dialog-backdrop, .lightbox, .search-hits, .datepicker-popup, .dicom-viewer';

/**
 * And one that owns the **up and down** alone: a dropdown's list, which opens
 * the moment its box has the focus (shared/combobox.ts) and moves its highlight
 * with ↑/↓. ←/→ mean nothing to it, so they go on moving about the page — by
 * the caret's own rule, which is what lets the arrows leave a box they have
 * just arrived in at all.
 */
const LIST = '.combo-list';

/** Whether something drawn over the page answers this key instead. */
export function owned(dir: Dir): boolean {
  if (document.querySelector(OVER)) return true;

  return (dir === 'up' || dir === 'down') && !!document.querySelector(LIST);
}

/**
 * Everything in the rail Tab walks, in the order it is drawn: the mark, every
 * item and group heading, the pet.gov.gr card, the account and the way out.
 * Empty while the rail is off the side of the screen — on a phone it is a
 * drawer, and a ring of items nobody can see would be a prison rather than a
 * menu.
 */
export function railRing(): HTMLElement[] {
  const rail = document.querySelector<HTMLElement>('aside.sidebar');
  if (!rail || rail.getBoundingClientRect().right <= 0) return [];

  return [...rail.querySelectorAll<HTMLElement>('a[href], button:not([disabled])')]
    .filter(el => el.tabIndex !== -1 && el.getBoundingClientRect().height > 0);
}

/** A stop and where it is drawn: measured once per press, never per comparison. */
interface Stop {
  el: HTMLElement;
  top: number;
  bottom: number;
  middle: number;
}

/**
 * Everything on the page the arrows stop on, in reading order, each with the
 * box it is drawn in. The page is measured **once** for a key press and the
 * sorting and the banding below read those figures: asking an element where it
 * is makes the browser lay the page out, and a long list is four hundred of
 * them.
 */
function measured(): Stop[] {
  const page = document.querySelector(PAGE);
  if (!page) return [];
  const out: Stop[] = [];
  for (const el of page.querySelectorAll<HTMLElement>(`${BOXES}, ${FOLDED}, a[href]`)) {
    // A row's pencil and bin are actions on a record and not the record: they
    // go to the same card its name does, so taking them as stops would be the
    // same place twice in every row. A button is furniture by the same rule —
    // «+ Νέος ασθενής» opens a card and is still the toolbar, which is Tab's.
    if (el.hasAttribute('disabled') || el.tabIndex === -1 || el.closest('[hidden]')
      || el.closest('.row-actions') || el.classList.contains('btn')) continue;
    if (el.tagName === 'A' && !RECORD.test(el.getAttribute('href') ?? '')) continue;
    const r = el.getBoundingClientRect();
    if (r.width === 0 || r.height === 0) continue;
    out.push({ el, top: r.top, bottom: r.bottom, middle: r.left + r.width / 2 });
  }

  return out.sort((a, b) => Math.abs(a.top - b.top) > 2 ? a.top - b.top : a.middle - b.middle);
}

/**
 * The stops gathered into the rows they are drawn in: two boxes side by side
 * on a card, a record's row of links on a list, the appointments standing at
 * the same hour across a week. Two things are in one row when they overlap
 * down the page by more than half the shorter of them, which keeps a tall
 * textarea beside a short box in the row it looks as if it is in.
 */
function banded(all: Stop[]): Stop[][] {
  const rows: Stop[][] = [];
  let band: { top: number; bottom: number } | null = null;
  for (const stop of all) {
    const shared = band ? Math.min(band.bottom, stop.bottom) - Math.max(band.top, stop.top) : 0;
    if (band && shared > Math.min(band.bottom - band.top, stop.bottom - stop.top) / 2) {
      rows[rows.length - 1].push(stop);
      band = { top: Math.min(band.top, stop.top), bottom: Math.max(band.bottom, stop.bottom) };
    } else {
      rows.push([stop]);
      band = { top: stop.top, bottom: stop.bottom };
    }
  }

  return rows;
}

/**
 * Where this key lands, or null for nowhere to go.
 *
 * ←/→ walk the row and then carry on into the row before or the row after —
 * the whole page read as one line, which is what makes a long form and a table
 * both work. ↑/↓ cross to the stop in the next row nearest under or over the
 * one being left, and stop at the ends: a page is not a loop.
 *
 * Coming in from somewhere that is no stop at all — a toolbar button, or
 * nothing focused at all — it lands on the first stop in the direction being
 * pressed rather than always at the top of the page.
 */
export function step(from: Element | null, dir: Dir): HTMLElement | null {
  const all = measured();
  if (!all.length) return null;
  const forward = dir === 'right' || dir === 'down';
  const here = all.findIndex(s => s.el === from);
  if (here < 0) {
    const ends = forward ? all[0] : all.at(-1)!;
    if (!from) return ends.el;
    const beyond = all.filter(s => from.compareDocumentPosition(s.el)
      & (forward ? Node.DOCUMENT_POSITION_FOLLOWING : Node.DOCUMENT_POSITION_PRECEDING));

    return ((forward ? beyond[0] : beyond.at(-1)) ?? ends).el;
  }
  const rows = banded(all);
  const r = rows.findIndex(row => row.includes(all[here]));
  const row = rows[r];
  const i = row.indexOf(all[here]);
  if (dir === 'right') return (i + 1 < row.length ? row[i + 1] : rows[r + 1]?.[0])?.el ?? null;
  if (dir === 'left') return (i > 0 ? row[i - 1] : rows[r - 1]?.at(-1))?.el ?? null;
  const next = rows[dir === 'down' ? r + 1 : r - 1];
  if (!next) return null;
  const x = all[here].middle;

  return next.reduce((best, s) => Math.abs(s.middle - x) < Math.abs(best.middle - x) ? s : best).el;
}

/**
 * Whether the box being typed into keeps this key for itself.
 *
 * The caret is what ←/→ mean inside a value, so they are the box's until it is
 * at the end they are moving towards — and always while something is selected.
 * ↑/↓ are a textarea's lines, a select's own options and a number box's step,
 * each of which is the field being **answered** rather than the page being
 * moved about; everywhere else they move.
 */
export function typing(el: HTMLElement, dir: Dir): boolean {
  if (el.isContentEditable) return true;
  const vertical = dir === 'up' || dir === 'down';
  if (el.tagName === 'SELECT') return vertical;
  if (el.tagName !== 'INPUT' && el.tagName !== 'TEXTAREA') return false;
  const box = el as HTMLInputElement | HTMLTextAreaElement;
  if (vertical) return el.tagName === 'TEXTAREA' || (box as HTMLInputElement).type === 'number';
  // A number, date or colour box has no caret to read (`selectionStart` is
  // null there): nothing to be at the end of, so the arrow is the page's.
  const { selectionStart: start, selectionEnd: end } = box;
  if (start === null || end === null) return false;
  if (start !== end) return true;

  return dir === 'left' ? start > 0 : end < box.value.length;
}
