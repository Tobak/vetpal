import { CanDeactivateFn } from '@angular/router';

/**
 * A page that may be holding work nobody has saved yet — the record card
 * (pages/edit-page.ts) is the only one today.
 */
export interface MayLeave {
  /** True to go; false to stay. Asks the reader when there is something to lose. */
  mayLeave(): boolean | Promise<boolean>;
}

/**
 * Leaving a card that has been typed into asks first.
 *
 * The question is the page's own (it is the page that knows what has been
 * typed and what the record used to be), so the guard is one line: everything
 * it would do, `mayLeave()` does better. It is the router's half of the pair —
 * the other is the `beforeunload` the card registers for a closed tab or a
 * reload, which the browser words itself and we cannot.
 *
 * It fires on a navigation away from the route **and** on one from a record to
 * another of the same shape (/records/patients/P001 → /records/owners/O001):
 * the route keeps its configuration there and the component is reused, but the
 * parameters change, which is `runGuardsAndResolvers`' default and so is
 * checked all the same.
 */
export const unsavedGuard: CanDeactivateFn<MayLeave> = component => component.mayLeave();
