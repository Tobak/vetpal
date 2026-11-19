/**
 * The plans by their code, as they are written everywhere (never translated —
 * they are the names we sell, and they match plans.txt and the backend's
 * App\Services\AccountService::PLANS).
 */
export const PLAN_NAMES: Partial<Record<string, string>> = { trial: 'Trial', basic: 'Basic', clinic: 'Clinic', pro: 'Pro' };

/**
 * One plan as the server offers it to this clinic (GET /user/plans): what it
 * costs, the room it comes with, and what moving there would come to —
 * `blocks` is the space the clinic's own files would need on top of it (the
 * server measures them), and `too_small` a plan it cannot move to from here
 * at all because they would need more than it may take on itself.
 */
export interface PlanOffer {
  plan: string; price_eur: number; gb: number; current: boolean;
  blocks: number; extra_gb: number; monthly_eur: number; too_small: boolean;
}

/**
 * How full the clinic is: the five figures a bar is drawn from, and the whole
 * of what three quite different readers need — the settings card's bar, the
 * dashboard's alert and the top bar's meter [326]
 * (`App\Services\StorageService::summary`, which is where all three come
 * from). Its own type because the meter is handed them by the dashboard as
 * well as by its own route, and the fields below are the settings card's
 * business alone.
 */
export interface SpaceUsed {
  used: number; limit: number; percent: number; warn: boolean; full: boolean;
}

/** How full the clinic is, and the room it may add to its plan by itself (GET /user/storage). */
export interface ClinicStorage extends SpaceUsed {
  /** GB: what the plan comes with, and the range the clinic may choose. */
  plan_gb: number; min_gb: number; max_gb: number;
  /** Room is added in blocks of this many GB, at this price a month. */
  block_gb: number; block_price_eur: number; blocks: number;
  /** What the plan itself costs a month, so the clinic sees its total (plans.txt). */
  plan_price_eur: number;
}

/**
 * What one plan carries and another doesn't (plans.txt, «ΤΙ ΠΕΡΙΛΑΜΒΑΝΕΙ»).
 * Everything else VetPal can do is in every plan, so it is not in here: this
 * list exists to answer one question — what a clinic would give up by moving
 * to a smaller plan — and a line that is in both plans answers nothing.
 *
 * Codes, not the words themselves: the words are drawn by the page that shows
 * them (pages/profile-page.ts's featureText), each written out in full inside
 * its own call to i18n.t, so
 * SetLocaleTest::test_every_string_the_app_draws_is_in_the_browsers_dictionaries
 * holds them to the three dictionaries like every other word in the app. A
 * string sitting in a data file here would be translated through a variable
 * and nothing would ever fail over a language that is missing it.
 *
 * They are the browser's and not the server's because nothing in VetPal gates
 * a feature by plan: no page is hidden and no upload refused. These are what
 * the plans say they include, and the clinic is told plainly what the smaller
 * one drops — which is the honest half we can keep today.
 */
export const PLAN_FEATURES: Partial<Record<string, string[]>> = {
  // The trial carries what Clinic carries (plans.txt), which is why leaving it
  // for Basic — dearer, and smaller — still drops something.
  trial: ['dicom', 'stock'],
  basic: [],
  clinic: ['dicom', 'stock'],
  pro: ['dicom', 'stock', 'priority'],
};

/** What a plan says it includes, as far as it differs from the others. */
export function planFeatures(plan: string): string[] {
  return PLAN_FEATURES[plan] ?? [];
}

/**
 * What moving from one plan to another gives up: the lines the first has and
 * the second has not. Worked out from the lists themselves and never from a
 * ranking of the plans, because the two don't agree — the trial is the
 * cheapest plan of the four and still carries more than Basic.
 *
 * The space is not in here: it is a figure the server knows (how full the
 * clinic is, what the plan comes with) and is said with those figures.
 */
export function planLosses(from: string, to: string): string[] {
  const kept = planFeatures(to);

  return planFeatures(from).filter(feature => !kept.includes(feature));
}
