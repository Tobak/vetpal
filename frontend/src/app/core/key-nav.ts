/**
 * Moving about VetPal with the keyboard [255]: **Tab belongs to the rail and
 * the arrows to the page**.
 *
 * The app is three pieces of furniture (app.html) and each answers the
 * keyboard in its own way:
 *
 * - the **rail** on the left is the menu, and Tab walks it and nothing else —
 *   item to item, wrapping at the ends, never stepping off into the page
 *   behind it (`railRing` here, the trap itself in app.ts). **↑/↓ walk it
 *   too** [257], a menu in a column being the one place those two keys mean
 *   something without being told; → is the way out of it, opening the item it
 *   is on, and ← is the way back into the page, opening nothing [312];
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
 * value (and never while something is selected) — and a **dropdown**, which
 * arrives with its whole text selected, is given a caret by the first ←/→
 * rather than left by it [273], a box that is typed into being a box that can
 * be edited by keyboard; ↑/↓ are a textarea's lines and a number box's own
 * step, and **nothing else** [308] — **a list is not changed by them**,
 * neither a `select`'s nor a dropdown's: those two keys move about the page
 * there like anywhere else, and the options are reached by **opening** the
 * list (Enter) rather than stepped through blind. It was the other way round
 * between [263] and [308], which made every dropdown on a card a field that
 * answered itself under a reader walking down it. Nothing is shut out by it:
 * ←/→ carry on into the row before and the row after at a row's ends, so a
 * field that does keep ↑/↓ — a textarea, a number box — is still a field the
 * whole page can be walked past. Anything drawn **over** the page — a dialog,
 * the lightbox, the search's list, a dropdown, the date picker, the DICOM
 * viewer — answers the arrows for itself, and this does nothing at all while
 * one is up. A dropdown is only ever up because the reader opened it with
 * Enter [257], so that is no longer something an arrow can walk into by
 * accident.
 *
 * **And a box nothing can be typed into keeps no key at all** [261][263]: a
 * date field is readonly, being picked from its calendar, and nothing is typed
 * into a `select`, so Backspace goes back and `/` reaches the search from both
 * of them exactly as it does from the page around them (`editing()`, the one
 * copy of that question).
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

/**
 * A part of a card, by its headline (shared/section.ts). **Open or folded**
 * [260]: only a folded one was a stop, so the arrows could open a part and
 * never fold it again, and the headlines of a card read down by keyboard
 * disappeared from it one by one as they were opened. Reaching a folded one
 * still opens it and reaching an open one still does nothing (app.ts presses
 * only what says `aria-expanded="false"`), which is what keeps walking past a
 * part from shutting it.
 */
const HEADS = '.section-head button';

/**
 * A list's column heading [260], which sorts by itself — and takes its
 * direction with it, `setSort` toggling when it is given none, so one stop is
 * the whole of what the three links there do. The ▲▼ beside it are out of the
 * keyboard's way altogether [258].
 */
const HEADER = 'th.sortable a';

/**
 * A link that goes to a record's own card: `/records/{table}/{id}`.
 *
 * **Written with or without the leading slash** [260], because the calendar
 * and the ward write theirs relative to the base href — `router.serializeUrl`
 * with the first character sliced off (`calendar-page.ts`) — and a pattern
 * that insisted on the slash quietly left every appointment in the diary and
 * every bar in the ward out of the keyboard's reach. The banding [255] was
 * built for them from the start («the appointments standing at the same hour
 * across a week» is one of the rows it describes); it had simply never been
 * given one to band.
 */
const RECORD = /(^|\/)records\/[^/?#]+\/[^/?#]+/;

/**
 * Something is drawn over the page and answers **every** arrow itself: a
 * question, a picture, the search's answers, the date picker's own month. The
 * viewer is in the list because it is a screen of its own over this one (it
 * steps through the images with ↑/↓ exactly as a radiology viewer does), even
 * though it is an ordinary route inside the frame.
 */
const OVER = '.dialog-backdrop, .lightbox, .search-hits, .datepicker-popup, .dicom-viewer';

/**
 * And one that owns the **up and down** alone: a dropdown's list, which moves
 * its highlight with ↑/↓ (shared/combobox.ts). ←/→ mean nothing to it, so they
 * go on moving about the page — by the caret's own rule, which is what lets the
 * arrows leave a box they have just arrived in at all.
 *
 * It owned them rather too well until [257], because the list opened the moment
 * the box had the focus: ↓ down a card stepped into a dropdown and every ↓
 * after that was the list's. It opens on Enter now, so this applies to a list
 * the reader asked for and never to a field they were only passing.
 */
const LIST = '.combo-list';

/**
 * A dropdown of ours (`shared/combobox.ts`), by the role it already carries
 * for a screen reader — nothing else in the app is a `combobox`.
 *
 * **←/→ put the caret in it** [273] rather than leaving at once: unlike a
 * `select` this box is *typed into*, and it arrives with its text selected,
 * so the press a reader makes to edit what is there has to be the press that
 * gives them somewhere to edit from. That is the whole of what this is read
 * for now: ↑/↓ were its own between [263] and [308] and are the page's again,
 * a shut list being something a reader walks past and not something they are
 * answering.
 */
const COMBO = '[role="combobox"]';

/** Input types nothing is written into: a tick, a button, a file, a slider. */
const UNTYPED = new Set(['checkbox', 'radio', 'button', 'submit', 'reset', 'file', 'range', 'color', 'image', 'hidden']);

/**
 * Whether something drawn over the page answers **every** navigation key for
 * itself. One copy of that rule, because there are two readers of it: the
 * arrows here, and Backspace in `app.ts` — a way out of the page exactly as
 * they are, and so owed the same list. Backspace kept a shorter one of its own
 * (no date picker, no viewer) for as long as it had a handler of its own.
 */
export function covered(): boolean {
  return !!document.querySelector(OVER);
}

/** Whether something drawn over the page answers this key instead. */
export function owned(dir: Dir): boolean {
  if (covered()) return true;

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

  // `[inert]` is a group of the rail **folding away** [288]: it is drawn for as
  // long as that takes and is part of the menu for none of it, so it is no more
  // a stop than a group that has already gone. The browser refuses it the focus
  // anyway; this is what keeps the ring's own count honest while it does.
  return [...rail.querySelectorAll<HTMLElement>('a[href], button:not([disabled])')]
    .filter(el => el.tabIndex !== -1 && el.getBoundingClientRect().height > 0 && !el.closest('[inert]'));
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
  for (const el of page.querySelectorAll<HTMLElement>(`${BOXES}, ${HEADS}, ${HEADER}, a[href]`)) {
    // A row's pencil and bin are actions on a record and not the record: they
    // go to the same card its name does, so taking them as stops would be the
    // same place twice in every row. A button is furniture by the same rule —
    // «+ Νέος ασθενής» opens a card and is still the toolbar, which is Tab's.
    // `[inert]` is a part of a card **folding away** [293] (and a group of the
    // rail, [288]): it is drawn for as long as that takes and is part of the
    // page for none of it, so it is no more a stop than what has already gone.
    if (el.hasAttribute('disabled') || el.tabIndex === -1 || el.closest('[hidden]')
      || el.closest('[inert]') || el.closest('.row-actions') || el.classList.contains('btn')) continue;
    // A link is a stop where it goes to a record — the diary's appointments and
    // the ward's bars among them — or where it is a column's own heading, which
    // goes nowhere and sorts the list under it [260].
    if (el.tagName === 'A' && !RECORD.test(el.getAttribute('href') ?? '') && !el.matches(HEADER)) continue;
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
 * Whether a key pressed here would be **typed into something**.
 *
 * The question Backspace (`app.ts`'s `backKey`) and `/` (the search's
 * `onShortcut`) each ask before taking a key for the app, and **one copy of
 * it** [263] because the two are owed the same answer: both may only have the
 * key while nothing is being written, Backspace being a rubber and `/` a
 * character in a pet called «Λ/2».
 *
 * They each used to ask it as `closest('input, textarea, select, …')`, which
 * is the **tag** and not the question — so the two boxes a toolbar is made of
 * swallowed both keys. A date field is readonly, being picked from its
 * calendar [261], and a filter is a `select`: nothing is typed into either, so
 * a clinic standing on one could neither go back nor search, and the key did
 * nothing whatsoever instead. That is `typing()`'s own rule one function down
 * — «a box nothing can be typed into keeps no key» — asked of the whole key
 * rather than of an arrow.
 */
export function editing(target: EventTarget | null): boolean {
  // The press's target, which is an element for every key a reader can press
  // (the body, where nothing has the focus) — asked as one rather than cast to
  // one, this being read by two document listeners and a crash in either
  // taking every key in the app down with it.
  const box = target instanceof Element ? target.closest<HTMLElement>('input, textarea, [contenteditable="true"]') : null;
  if (!box) return false;
  if (box.isContentEditable) return true;
  const field = box as HTMLInputElement | HTMLTextAreaElement;

  return !field.readOnly && !field.disabled && !UNTYPED.has(field.type);
}

/**
 * Whether the box being typed into keeps this key for itself.
 *
 * The caret is what ←/→ mean inside a value, so they are the box's until it is
 * at the end they are moving towards — and always while something is selected.
 * ↑/↓ are a textarea's lines and a number box's step, each of which is the
 * field being **answered** rather than the page being moved about; everywhere
 * else they move — a `select`'s and a dropdown's options among them [308], as
 * they were at [260], where ↑/↓ did not open a list but silently changed the
 * answer.
 */
export function typing(el: HTMLElement, dir: Dir): boolean {
  if (el.isContentEditable) return true;
  // **A box nothing can be typed into keeps no key** [261]. A date field is
  // picked from its calendar and is `readonly` for that reason, and a readonly
  // box still has a caret the arrows walk — so without this, ← in one moved an
  // invisible caret through a date nobody could edit and the field had to be
  // walked across before it could be left, which is the whole of what the
  // caret's rule was written to avoid.
  if ((el as HTMLInputElement | HTMLTextAreaElement).readOnly) return false;
  // **A `select` keeps no arrow at all** [308], and so falls out here with
  // every other tag nothing is typed into — there is no caret for ←/→ to be at
  // an end of, and ↑/↓ on a shut one do not open a list, they *change the
  // answer*, silently, on a field a reader is only walking down a card past.
  // That was the rule at [260], was turned round at [263] («the two keys every
  // program changes a list with») and is asked for again here: a value is not
  // to be moved by a key nobody meant to answer the field with, and a filter
  // moves the page under them as well, the calendar's vet and room and the
  // dashboard's vet each navigating on `change`. The options are still reached
  // from the keyboard by **opening** the list: Enter asks the browser for its
  // own (`app.ts`'s `pickerKey`), and while that is up the browser has every
  // key anyway, it being drawn outside the page. The browser's own stepping is
  // taken by `app.ts`'s `selectKey` [309], for all four arrows and wherever
  // the field is standing, because this question is only asked where the
  // arrows are the page's: a select on a card's last row, or one inside a
  // dialog, has no move to be taken by and was stepping its answer still.
  if (el.tagName !== 'INPUT' && el.tagName !== 'TEXTAREA') return false;
  const box = el as HTMLInputElement | HTMLTextAreaElement;
  const vertical = dir === 'up' || dir === 'down';
  // A dropdown of ours is a `select` in every way that matters to a hand, so
  // it keeps no ↑/↓ either [308] — `shared/combobox.ts` lets both keys through
  // while the list is shut, and owns them (`owned()`, `LIST`) while it is open,
  // where they walk the highlight and move no value.
  if (vertical) return el.tagName === 'TEXTAREA' || (box as HTMLInputElement).type === 'number';
  // A number, date or colour box has no caret to read (`selectionStart` is
  // null there): nothing to be at the end of, so the arrow is the page's.
  const { selectionStart: start, selectionEnd: end } = box;
  if (start === null || end === null) return false;
  // **The whole value selected has no caret to be at an end of** [259], so
  // both arrows are the page's — **except in a dropdown, where the press is
  // what puts the caret in** [273]. That selection is the state a dropdown is
  // *arrived in*, it selecting its text on the way in so that typing replaces
  // the answer; [259] read it as «no caret, so nothing to walk» and had ←/→
  // leave the field at once, which left a reader who wanted to *edit* what
  // was in the box — a name half typed, a letter to correct — with no way of
  // putting a caret in it by keyboard at all: every press jumped to the next
  // field. Taking the key here collapses the selection to the end it was
  // pressed towards, which is a caret where the reader asked for one, and the
  // ordinary rule below has the field from then on: the next press at that
  // end still leaves it. So a dropbox costs one press more to walk past
  // horizontally, and ↑/↓ [263] — the two keys that answer it — cost none.
  // Everywhere else [259] stands: a plain box is not arrived in selected, and
  // a selection the reader made themselves is theirs.
  if (end > start && start === 0 && end === box.value.length) return el.matches(COMBO);
  if (start !== end) return true;

  return dir === 'left' ? start > 0 : end < box.value.length;
}
