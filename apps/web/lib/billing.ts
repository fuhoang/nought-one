import { apiRequest } from './browser-api';

export const subscriptionStatuses = [
  'active', 'past_due', 'canceled', 'unpaid', 'incomplete', 'incomplete_expired', 'trialing', 'paused',
] as const;

export type Interval = 'month' | 'year';
export type CheckoutReturn = 'returned' | 'cancelled';
type Plan = 'free' | 'pro';
type Subscription = {
  status: (typeof subscriptionStatuses)[number] | null;
  cancel_at_period_end: boolean;
  paid_period_starts_at: string | null;
  paid_through_at: string | null;
  interval: Interval | null;
  renewal_payment_failed: boolean;
  grace_until_at: string | null;
};

export type PlanOption = {
  plan_id: Plan;
  interval: Interval | null;
  price: { amount_minor: number; currency: 'GBP' | 'EUR' | 'USD' } | null;
  features: { cards_total: number; cards_non_archived: number; templates: string[]; analytics_days: number[] };
};

export type BillingOverview = {
  effective_plan: Plan;
  enforcement_enabled: boolean;
  subscription: Subscription | null;
  reconciliation: 'none' | 'pending' | 'unavailable';
  management: { portal_available: boolean };
  catalogue: { billing_available: boolean; plans: PlanOption[] };
};

function object(value: unknown): value is Record<string, unknown> {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function count(value: unknown): value is number {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= 0;
}

function utcDate(value: unknown): value is string {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/.test(value)) return false;
  const date = new Date(value);
  return Number.isFinite(date.getTime()) && date.toISOString().slice(0, 19) === value.slice(0, 19);
}

function validSubscription(value: unknown): value is Subscription {
  if (!object(value)) return false;
  const { status, cancel_at_period_end: cancel, paid_period_starts_at: start, paid_through_at: end,
    interval, renewal_payment_failed: failed, grace_until_at: grace } = value;
  if (!(status === null || subscriptionStatuses.some(known => known === status))
      || typeof cancel !== 'boolean' || typeof failed !== 'boolean'
      || (cancel && (status === null || status === 'canceled' || status === 'incomplete_expired'))
      || !(interval === null || interval === 'month' || interval === 'year')) return false;

  if (end === null) return start === null && interval === null && !failed && grace === null;
  return utcDate(start) && utcDate(end) && Date.parse(start) < Date.parse(end)
    && (grace === null || (failed && utcDate(grace) && Date.parse(grace) > Date.parse(end)));
}

function validPlan(value: unknown): value is PlanOption {
  if (!object(value)) return false;
  const { plan_id: plan, interval, price, features } = value;
  return ((plan === 'free' && interval === null && price === null)
       || (plan === 'pro' && (interval === 'month' || interval === 'year')))
    && (price === null || (object(price) && count(price.amount_minor) && price.amount_minor > 0
      && (price.currency === 'GBP' || price.currency === 'EUR' || price.currency === 'USD')))
    && object(features) && count(features.cards_total) && count(features.cards_non_archived)
    && features.cards_non_archived <= features.cards_total
    && Array.isArray(features.templates) && features.templates.every(template => typeof template === 'string')
    && Array.isArray(features.analytics_days) && features.analytics_days.every(days => count(days) && days > 0);
}

export function parseBillingOverview(response: unknown): BillingOverview {
  const data = object(response) ? response.data : null;
  if (object(data)) {
    const { effective_plan: plan, enforcement_enabled: enforcement, subscription, reconciliation, management, catalogue } = data;
    if ((plan === 'free' || plan === 'pro') && typeof enforcement === 'boolean'
        && (subscription === null || validSubscription(subscription))
        && (reconciliation === 'none' || reconciliation === 'pending' || (reconciliation === 'unavailable' && subscription === null))
        && object(management) && typeof management.portal_available === 'boolean'
        && object(catalogue) && typeof catalogue.billing_available === 'boolean'
        && Array.isArray(catalogue.plans) && catalogue.plans.length === 3 && catalogue.plans.every(validPlan)
        && new Set(catalogue.plans.map(option => option.interval)).size === 3) {
      return { effective_plan: plan, enforcement_enabled: enforcement, subscription, reconciliation,
        management: { portal_available: management.portal_available },
        catalogue: { billing_available: catalogue.billing_available, plans: catalogue.plans } };
    }
  }
  throw new Error('Invalid billing overview.');
}

export async function getBillingOverview(origin: string, signal: AbortSignal): Promise<BillingOverview> {
  return parseBillingOverview(await apiRequest<unknown>(origin, '/api/v1/me/billing', { signal }));
}

export async function openTestCheckout(origin: string, interval: Interval, signal: AbortSignal): Promise<string> {
  const response = await apiRequest<unknown>(origin, '/api/v1/billing/checkout', {
    method: 'POST', data: { plan_id: 'pro', interval }, signal,
  });
  const url = object(response) ? response.url : null;
  // Accept only the hosted test Checkout URL shape used by the backend, including Stripe's optional fragment.
  if (typeof url === 'string' && url.trim() === url) {
    const match = /^https:\/\/checkout\.stripe\.com\/c\/pay\/(cs_test_[A-Za-z0-9]{1,200})(?:#[A-Za-z0-9%._~!$&'()*+,;=:@/?-]+)?$/.exec(url);
    if (match && object(response) && match[1] === response.session_id) return url;
  }
  throw new Error('Invalid test Checkout URL.');
}

export async function openTestPortal(origin: string, signal: AbortSignal): Promise<string> {
  const response = await apiRequest<unknown>(origin, '/api/v1/billing/portal', { method: 'POST', signal });
  const url = object(response) ? response.url : null;
  if (typeof url !== 'string' || !/^https:\/\/billing\.stripe\.com\/p\/session\/test_[A-Za-z0-9_-]{1,512}$/.test(url) || url.trim() !== url) {
    throw new Error('Invalid test billing portal URL.');
  }
  return url;
}
