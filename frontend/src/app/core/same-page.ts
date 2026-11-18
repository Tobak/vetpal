import { ActivatedRoute, Params, Router } from '@angular/router';

/**
 * **Reading the same page differently is not going somewhere** [292].
 *
 * A good deal of what a page is narrowed to lives in its address, on purpose:
 * the calendar's week, vet, room, tab and view; a list's search, its sort and
 * the period it is read over; the dashboard's day and vet; a report's two
 * dates; which statement is on screen. That is what makes a narrowed page a
 * link somebody can be sent and what a reload comes back to — but **none of
 * it is a place the reader went to**. They are still on the calendar.
 *
 * So each of those is written with `replaceUrl`: it takes the **place** of the
 * entry it is on instead of pushing another one after it. Back — the bar's
 * arrow, Backspace [252], the browser's own button — then leaves the page for
 * the one before it: the dashboard the calendar was opened from, the card a
 * list was reached by. Pushing them made Back walk the reader's own fiddling
 * backwards instead, a room and a vet and three weeks at a time, and the page
 * they had actually come from was as far away as they had been thorough.
 *
 * It is the rule `pages/edit-page.ts` already writes for a record just created
 * [246] and `pages/statements-page.ts` for choosing a sheet, said once here
 * for every page that narrows itself. What it is **not** is a way of changing
 * pages: a navigation to somewhere else is pushed, as it always was.
 *
 * `merge` is how the page says which half of the query it is writing: merged,
 * only the parameters named are touched and the rest of the address is left
 * alone (the calendar's room, a list's sort); whole, the query is written out
 * in full, where stepping must not carry something along with it (the
 * calendar's ‹ › keeping the tab and dropping the rest, the reports' two
 * dates).
 *
 * `NavBack` is already built for this — a replace keeps the depth of the entry
 * it replaced — and so is `ScrollMemory`, which leaves a page that wrote its
 * own address where it was standing.
 */
export function samePage(router: Router, route: ActivatedRoute, params: Params, merge = true): void {
  void router.navigate([], {
    relativeTo: route,
    queryParams: params,
    replaceUrl: true,
    ...(merge ? { queryParamsHandling: 'merge' as const } : {}),
  });
}
