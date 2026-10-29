/**
 * The plans by their code, as they are written everywhere (never translated —
 * they are the names we sell, and they match plans.txt and the backend's
 * App\Services\AccountService::PLANS).
 */
export const PLAN_NAMES: Partial<Record<string, string>> = { trial: 'Trial', basic: 'Basic', clinic: 'Clinic', pro: 'Pro' };
