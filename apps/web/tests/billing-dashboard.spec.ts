import AxeBuilder from '@axe-core/playwright';
import type { BrowserContext } from '@playwright/test';
import { parseBillingOverview, type BillingOverview, type PlanOption } from '../lib/billing';
import { test, expect, setFixtureCoverage, type Session } from './support/fixtures';

const billingPath = '**/api/v1/me/billing';
const testPrice = { amount_minor: 999, currency: 'GBP' } as const;
const freeFeatures = { cards_total: 2, cards_non_archived: 2, templates: ['minimal'], analytics_days: [7, 30] };
const proFeatures = { cards_total: 10, cards_non_archived: 10, templates: ['minimal', 'premium'], analytics_days: [7, 30, 90] };
const plans: PlanOption[] = [
  { plan_id: 'free', interval: null, price: null, features: freeFeatures },
  { plan_id: 'pro', interval: 'month', price: null, features: proFeatures },
  { plan_id: 'pro', interval: 'year', price: null, features: proFeatures },
];

const overview: BillingOverview = {
  effective_plan: 'free', enforcement_enabled: false, subscription: null, reconciliation: 'none',
  management: { portal_available: false }, catalogue: { billing_available: false, plans },
};
const paidSubscription: NonNullable<BillingOverview['subscription']> = {
  status: 'active', interval: 'month', cancel_at_period_end: false,
  paid_period_starts_at: '2026-12-23T12:30:00.000000Z',
  paid_through_at: '2027-01-23T12:30:00.000000Z',
  renewal_payment_failed: false, grace_until_at: null,
};

async function signIn(context: BrowserContext, session: Session) {
  await context.addCookies((await session.api.storageState()).cookies);
}

test.beforeEach(async ({ context }) => {
  await context.route(/^https:\/\/[^/]*stripe\.com\//, async route => {
    await route.abort();
    throw new Error('Browser attempted to contact Stripe');
  });
});

test('real Free overview links from Your cards, with accessible responsive navigation and disabled actions', async ({ context, page, session }) => {
  await signIn(context, session);
  const actionRequests: string[] = [];
  await page.route('**/api/v1/billing/{checkout,portal}', async route => {
    actionRequests.push(route.request().url());
    await route.abort();
  });
  await page.goto('/dashboard');
  await expect(page.getByRole('heading', { name: 'Your cards.' })).toBeVisible();
  const billing = page.getByRole('navigation', { name: 'Dashboard' }).getByRole('link', { name: 'Billing' });
  await billing.focus();
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/\/dashboard\/billing$/);
  await expect(page.getByRole('heading', { name: 'Current plan: Free' })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Billing', exact: true })).toHaveAttribute('aria-current', 'page');
  await expect(page.getByText('No verified Stripe subscription.')).toBeVisible();
  await expect(page.getByText('Plan limits aren’t currently enforced.', { exact: false })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Pro monthly' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Pro yearly' })).toBeVisible();
  await expect(page.getByText('Pricing unavailable')).toHaveCount(2);
  await expect(page.getByText('Online subscription management isn’t available for this account.')).toBeVisible();
  await expect(page.getByText(/we must be able to verify that the account owns a test subscription with a paid period/)).toBeVisible();
  await expect(page.getByRole('button', { name: /checkout|manage subscription/i })).toHaveCount(0);
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

  const skip = page.getByRole('link', { name: 'Skip to billing' });
  await skip.focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('main')).toBeFocused();
  expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([]);
  expect(actionRequests).toEqual([]);
});

test('real Pro entitlement without payments is not presented as a Stripe subscription', async ({ context, page, session }) => {
  setFixtureCoverage(session.card, 'pro');
  await signIn(context, session);
  await page.goto('/dashboard/billing');
  await expect(page.getByRole('heading', { name: 'Current plan: Pro' })).toBeVisible();
  await expect(page.getByText('No verified Stripe subscription.')).toBeVisible();
  await expect(page.getByText('Paid through', { exact: true })).toHaveCount(0);
});

test('verified test period shows an interval and UTC paid-through, not a renewal date', async ({ context, page, session }) => {
  await signIn(context, session);
  await page.route(billingPath, route => route.fulfill({ json: { data: {
    ...overview, effective_plan: 'pro', subscription: paidSubscription,
  } } }));
  await page.goto('/dashboard/billing');
  await expect(page.getByText('Status: Active')).toBeVisible();
  await expect(page.getByText('Billing interval')).toBeVisible();
  const end = page.locator('time').filter({ hasText: /23 Jan 2027.*12:30.*UTC/ });
  await expect(end).toHaveAttribute('datetime', paidSubscription.paid_through_at!);
  await expect(page.getByText('Paid through', { exact: true })).toBeVisible();
  await expect(page.getByText(/next renewal|renews on/i)).toHaveCount(0);
  await expect(page.getByText(/does not show a live charge/)).toBeVisible();
});

test('pending payment remains unverified and unavailable pricing is not advertised', async ({ context, page, session }) => {
  await signIn(context, session);
  await page.route(billingPath, route => route.fulfill({ json: { data: {
    ...overview, reconciliation: 'pending',
    catalogue: { ...overview.catalogue, plans: [plans[0], { ...plans[1], price: testPrice }, plans[2]] },
  } } }));
  await page.goto('/dashboard/billing');
  await expect(page.getByText('Payment confirmation is pending.')).toBeVisible();
  await expect(page.getByText('No verified Stripe subscription.')).toBeVisible();
  await expect(page.getByText('Paid through', { exact: true })).toHaveCount(0);
  await expect(page.getByText('Pricing unavailable')).toHaveCount(2);
  await expect(page.getByText('£9.99', { exact: false })).toHaveCount(0);
  await expect(page.getByText(/we must be able to verify that the account owns a test subscription with a paid period/)).toBeVisible();
  await expect(page.getByRole('button', { name: 'Manage subscription' })).toHaveCount(0);
});

for (const scenario of [
  { name: 'failed renewal and grace', subscription: { ...paidSubscription, status: 'past_due', renewal_payment_failed: true,
    grace_until_at: '2027-01-30T12:30:00.000000Z' }, expected: ['Status: Past due', 'The latest renewal payment failed.', 'Access grace period ends'] },
  { name: 'scheduled cancellation', subscription: { ...paidSubscription, cancel_at_period_end: true },
    expected: ['Status: Active', 'Cancellation scheduled for the end of the subscription period.'] },
  { name: 'cancelled subscription', subscription: { ...paidSubscription, status: 'canceled' }, expected: ['Status: Cancelled'] },
]) {
  test(`${scenario.name} preserves the verified paid period`, async ({ context, page, session }) => {
    await signIn(context, session);
    await page.route(billingPath, route => route.fulfill({ json: { data: { ...overview, subscription: scenario.subscription } } }));
    await page.goto('/dashboard/billing');
    for (const message of scenario.expected) await expect(page.getByText(message, { exact: true })).toBeVisible();
    await expect(page.getByText('Paid through', { exact: true })).toBeVisible();
    if (scenario.subscription.cancel_at_period_end || scenario.subscription.status === 'canceled') {
      await expect(page.getByText(/Cancellation does not erase the verified paid period/)).toBeVisible();
      await expect(page.locator('time').filter({ hasText: /23 Jan 2027/ })).toHaveAttribute('datetime', paidSubscription.paid_through_at!);
    }
    if (scenario.subscription.status === 'canceled') await expect(page.getByText(/cancellation scheduled|status: unpaid/i)).toHaveCount(0);
  });
}

test('loading, server errors and malformed data are recoverable without exposing private billing state', async ({ context, page, session }) => {
  await signIn(context, session);
  let release!: () => void;
  const first = new Promise<void>(resolve => { release = resolve; });
  let requests = 0;
  await page.route(billingPath, async route => {
    requests++;
    if (requests === 1) {
      await first;
      return route.fulfill({ status: 503, json: {} });
    }
    if (requests === 2) return route.fulfill({ json: { data: { ...overview, subscription: { ...paidSubscription, paid_through_at: 'bad date' } } } });
    return route.continue();
  });
  await page.goto('/dashboard/billing');
  await expect(page.getByRole('status').filter({ hasText: 'Loading billing' })).toBeVisible();
  release();
  const error = page.getByRole('main').getByRole('alert');
  await expect(error).toHaveText('We couldn’t load your billing information.');
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect.poll(() => requests).toBe(2);
  await expect(error).toBeVisible();
  await expect(page.getByText('Paid through', { exact: true })).toHaveCount(0);
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(page.getByRole('heading', { name: 'Current plan: Free' })).toBeVisible();
});

test('a guest and a session expired during the overview read go to sign in', async ({ context, page, session }) => {
  await page.goto('/dashboard/billing');
  await expect(page).toHaveURL(/\/login$/);
  await signIn(context, session);
  let checkedBilling = false;
  await page.route('**/api/v1/me', route => checkedBilling ? route.fulfill({ status: 401, json: {} }) : route.continue());
  await page.route(billingPath, route => {
    checkedBilling = true;
    return route.fulfill({ status: 401, json: {} });
  });
  await page.goto('/dashboard/billing');
  await expect.poll(() => checkedBilling).toBe(true);
  await expect(page).toHaveURL(/\/login$/);
  await expect(page.getByRole('heading', { name: /current plan/i })).toHaveCount(0);
});

test('test portal submits once per activation and only opens the validated test URL', async ({ context, page, session, isMobile }) => {
  await signIn(context, session);
  await page.route(billingPath, route => route.fulfill({ json: { data: {
    ...overview, management: { portal_available: true },
  } } }));
  let posts = 0;
  let release!: () => void;
  const opening = new Promise<void>(resolve => { release = resolve; });
  const mockPortal = 'https://billing.stripe.com/p/session/test_Fictional';
  await page.route(mockPortal, route => route.fulfill({ contentType: 'text/html', body: '<h1>Mock test portal</h1>' }));
  await page.route('**/api/v1/billing/portal', async route => {
    expect(route.request().method()).toBe('POST');
    expect(route.request().postDataJSON()).toEqual({});
    expect(route.request().headers()['x-xsrf-token']).toBeTruthy();
    posts++;
    if (posts === 1) return route.fulfill({ status: 409, json: { message: 'Private billing details' } });
    if (posts === 2) return route.fulfill({ json: { url: 'https://billing.stripe.com/p/session/live_not_allowed' } });
    await opening;
    return route.fulfill({ json: { url: mockPortal } });
  });
  await page.goto('/dashboard/billing');
  const manage = page.getByRole('button', { name: 'Manage subscription' });
  await expect(manage).toBeEnabled();
  expect(posts).toBe(0);
  if (isMobile) await manage.tap();
  else {
    await manage.focus();
    await page.keyboard.press('Enter');
  }
  const alert = page.getByRole('main').getByRole('alert');
  await expect(alert).toContainText('Refresh billing to check whether you can open it.');
  expect(posts).toBe(1);
  await manage.click();
  await expect(alert).toHaveText('We couldn’t open the test portal. Please try again.');
  expect(posts).toBe(2);
  await expect(page).toHaveURL(/\/dashboard\/billing$/);
  await manage.click();
  const disabled = page.getByRole('button', { name: 'Opening test portal…' });
  await expect(disabled).toBeDisabled();
  await expect(page.getByRole('status').filter({ hasText: 'Opening the Stripe test portal' })).toBeVisible();
  await disabled.click({ force: true });
  await expect.poll(() => posts).toBe(3);
  release();
  await expect(page.getByRole('heading', { name: 'Mock test portal' })).toBeVisible();
  expect(posts).toBe(3);
});

test('response boundary rejects contradictory periods, lifecycle states and catalogue options', () => {
  expect(parseBillingOverview({ data: overview })).toEqual(overview);
  for (const subscription of [
    { ...paidSubscription, paid_through_at: null },
    { ...paidSubscription, paid_through_at: '2027-02-31T00:00:00Z' },
    { ...paidSubscription, status: 'paid' },
    { ...paidSubscription, status: 'canceled', cancel_at_period_end: true },
    { ...paidSubscription, grace_until_at: paidSubscription.paid_through_at },
  ]) {
    expect(() => parseBillingOverview({ data: { ...overview, subscription } })).toThrow('Invalid billing overview.');
  }
  expect(() => parseBillingOverview({ data: {
    ...overview, catalogue: { ...overview.catalogue, plans: [plans[0], plans[1], plans[1]] },
  } })).toThrow('Invalid billing overview.');
});
