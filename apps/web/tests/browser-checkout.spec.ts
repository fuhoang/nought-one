import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';
import type { BillingOverview, Interval } from '../lib/billing';

const checkoutUrl = 'https://checkout.stripe.com/c/pay/cs_test_Fictional#fake%2Fstate';
const checkoutResponse = { url: checkoutUrl, session_id: 'cs_test_Fictional', expires_at: 1800000000 };
const features = { cards_total: 10, cards_non_archived: 10, templates: ['minimal'], analytics_days: [7, 30] };
const overview: BillingOverview = {
  effective_plan: 'free', enforcement_enabled: false, subscription: null, reconciliation: 'none',
  management: { portal_available: false },
  catalogue: { billing_available: true, plans: [
    { plan_id: 'free', interval: null, price: null, features },
    { plan_id: 'pro', interval: 'month', price: { amount_minor: 725, currency: 'GBP' }, features },
    { plan_id: 'pro', interval: 'year', price: { amount_minor: 6850, currency: 'EUR' }, features },
  ] },
};

async function mockBilling(page: Page, getOverview: () => BillingOverview = () => overview, authenticated = true) {
  await page.context().addCookies([
    { name: 'XSRF-TOKEN', value: 'fake%3Dcsrf', domain: 'localhost', path: '/' },
    { name: 'fake-session', value: 'local-test', domain: 'localhost', path: '/', httpOnly: true },
  ]);
  await page.route('**/api/v1/me', route => route.fulfill(authenticated
    ? { json: { user: { id: 'test-user', name: 'Test User', email: 'test@example.test', email_verified_at: null } } }
    : { status: 401, json: {} }));
  await page.route('**/api/v1/me/billing', route => route.fulfill({ json: { data: getOverview() } }));
  let csrfReads = 0;
  await page.route('**/sanctum/csrf-cookie', route => {
    csrfReads++;
    return route.fulfill({ status: 204 });
  });
  return { csrfReads: () => csrfReads };
}

test.beforeEach(async ({ context }) => {
  await context.route(url => url.hostname !== 'localhost', async route => {
    await route.abort();
    throw new Error('Unexpected external browser request');
  });
});

for (const { interval, label, price, result } of [
  { interval: 'month', label: 'monthly', price: '£7.25 / month', result: 'cancelled' },
  { interval: 'year', label: 'yearly', price: '€68.50 / year', result: 'returned' },
] as const) {
  test(`${label} Checkout requires a secured explicit action and handles ${result}`, async ({ page, baseURL, isMobile }) => {
    const { csrfReads } = await mockBilling(page);
    const selections: { plan_id: 'pro'; interval: Interval }[] = [];
    let release!: () => void;
    const delayed = new Promise<void>(resolve => { release = resolve; });
    await page.route('**/api/v1/billing/checkout', async route => {
      const request = route.request();
      expect(request.method()).toBe('POST');
      expect(await request.headerValue('x-xsrf-token')).toBe('fake=csrf');
      expect(await request.headerValue('cookie')).toContain('fake-session=local-test');
      selections.push(request.postDataJSON());
      await delayed;
      if (selections.at(-1)?.interval !== interval) {
        return route.fulfill({ status: 409, json: { message: 'Another Checkout selection is reserved.' } });
      }
      return route.fulfill({ json: checkoutResponse });
    });
    await page.route('https://checkout.stripe.com/c/pay/cs_test_Fictional', route => route.fulfill({
      contentType: 'text/html', body: `<h1>Fake hosted Checkout</h1><a href="${baseURL}/dashboard/billing?checkout=${result}">Return to billing</a>`,
    }));

    await page.goto('/dashboard/billing');
    const choose = page.getByRole('button', { name: `Choose Pro ${label}` });
    await expect(page.getByText(price, { exact: true })).toBeVisible();
    await expect(choose).toBeEnabled();
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    expect(selections).toEqual([]);
    expect(csrfReads()).toBe(0);
    if (isMobile) await choose.tap();
    else {
      await choose.focus();
      await page.keyboard.press('Enter');
    }
    await expect(page.getByRole('button', { name: 'Opening test Checkout…' })).toBeDisabled();
    const other = page.getByRole('button', { name: `Choose Pro ${interval === 'month' ? 'yearly' : 'monthly'}` });
    await expect(other).toBeDisabled();
    await other.click({ force: true });
    await expect.poll(() => selections.length).toBe(1);
    release();
    await expect(page.getByRole('heading', { name: 'Fake hosted Checkout' })).toBeVisible();
    await expect(page).toHaveURL(checkoutUrl);
    await page.getByRole('link', { name: 'Return to billing' }).click();
    await expect(page.getByRole('heading', { name: 'Current plan: Free' })).toBeVisible();
    expect(selections).toEqual([{ plan_id: 'pro', interval }]);
    expect(csrfReads()).toBe(1);
    if (result === 'cancelled') {
      await expect(page.getByRole('status').filter({ hasText: 'The original Stripe Checkout session may still be open.' }))
        .toContainText('Choose the same monthly or yearly plan to try to resume it.');
      await other.click();
      const conflict = page.getByRole('main').getByRole('alert');
      await expect(conflict).toContainText('You can’t switch while that session is still open.');
      await expect(conflict).toContainText('choose the same monthly or yearly plan');
      await choose.click();
      await expect(page).toHaveURL(checkoutUrl);
      expect(selections.map(selection => selection.interval)).toEqual(['month', 'year', 'month']);
    } else {
      await expect(page.getByRole('status').filter({ hasText: 'No payment has been verified' })).toBeVisible();
      await expect(page.getByRole('button', { name: 'Choose Pro yearly' })).toBeDisabled();
    }
  });
}

test('unavailable billing and guests cannot start Checkout', async ({ page }) => {
  await page.route('**/api/v1/billing/checkout', async route => {
    await route.abort();
    throw new Error('Checkout must not be requested');
  });
  await mockBilling(page, () => ({ ...overview, catalogue: { ...overview.catalogue, billing_available: false } }));
  await page.goto('/dashboard/billing');
  await expect(page.getByText('Pro subscriptions aren’t available to purchase yet.')).toBeVisible();
  await expect(page.getByRole('button', { name: /Choose Pro/ })).toHaveCount(0);
  await expect(page.getByText('Pricing unavailable')).toHaveCount(2);
  await mockBilling(page, () => overview, false);
  await page.goto('/dashboard/billing?checkout=returned');
  await expect(page).toHaveURL(/\/login$/);
});

test('return hints cannot grant access and checking status reads verified billing again', async ({ page }) => {
  let billing = overview;
  await mockBilling(page, () => billing);
  await page.goto('/dashboard/billing?checkout=returned&paid=true&plan=pro');
  await expect(page.getByRole('heading', { name: 'Current plan: Free' })).toBeVisible();
  const status = page.getByRole('status').filter({ hasText: /payment/i });
  await expect(status).toContainText('No payment has been verified');
  expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([]);
  const checkPayment = page.getByRole('button', { name: 'Check payment status' });
  billing = { ...overview, reconciliation: 'pending' };
  await checkPayment.focus();
  await page.keyboard.press('Enter');
  await expect(status).toContainText('Payment verification is pending.');
  await expect(page.getByText('Payment confirmation is pending.')).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Current plan: Free' })).toBeVisible();
  await expect(checkPayment).toBeFocused();
  billing = { ...overview, effective_plan: 'pro', subscription: {
    status: 'active', cancel_at_period_end: false, paid_period_starts_at: '2026-12-22T12:00:00Z',
    paid_through_at: '2027-01-22T12:00:00Z', interval: 'month', renewal_payment_failed: false, grace_until_at: null,
  } };
  await checkPayment.click();
  await expect(page.getByRole('heading', { name: 'Current plan: Pro' })).toBeVisible();
  await expect(status).toContainText('a verified test payment');
  await expect(page.getByText('Paid through', { exact: true })).toBeVisible();

  billing = { ...billing, effective_plan: 'free' };
  await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
  await expect(page.getByRole('heading', { name: 'Current plan: Free' })).toBeVisible();
  await expect(status).toContainText('a verified test payment');

  let release!: () => void;
  const response = new Promise<void>(resolve => { release = resolve; });
  let reads = 0;
  await page.route('**/api/v1/me/billing', async route => {
    reads++;
    await response;
    return route.fulfill(reads === 1
      ? { status: 503, json: {} }
      : reads === 2
        ? { json: { data: { ...overview, reconciliation: 'unavailable' } } }
        : { status: 401, json: {} });
  });
  await checkPayment.click();
  await expect(status).toContainText('Checking payment status');
  await expect(checkPayment).toBeDisabled();
  await expect(page.getByText('Paid through', { exact: true })).toHaveCount(0);
  await expect(page.getByRole('heading', { name: /Current plan/ })).toHaveCount(0);
  await page.keyboard.press('Enter');
  release();
  await expect(page.getByRole('main').getByRole('alert')).toContainText('We couldn’t check your payment status');
  await checkPayment.click();
  await expect(status).toContainText('We can’t verify payment');
  await expect(page.getByText('Paid through', { exact: true })).toHaveCount(0);
  await checkPayment.click();
  await expect(page).toHaveURL(/\/login$/);
  expect(reads).toBe(3);
});

test('rejects malformed, untrusted and live Checkout redirects', async ({ page }) => {
  await mockBilling(page);
  const responses: unknown[] = [
    {},
    { ...checkoutResponse, url: 'javascript:void(0)' },
    { ...checkoutResponse, url: checkoutUrl.replace('https:', 'http:') },
    { ...checkoutResponse, url: checkoutUrl.replace('stripe.com', 'stripe.com.example.test') },
    { ...checkoutResponse, url: checkoutUrl.replace('stripe.com', 'stripe.com@example.test') },
    { ...checkoutResponse, url: checkoutUrl.replace('stripe.com', 'stripe.com:443') },
    { ...checkoutResponse, url: checkoutUrl.replace('cs_test_', 'cs_live_') },
    { ...checkoutResponse, session_id: 'cs_test_Different' },
  ];
  let posts = 0;
  await page.route('**/api/v1/billing/checkout', route => route.fulfill({ json: responses[posts++] }));
  await page.goto('/dashboard/billing');
  const choose = page.getByRole('button', { name: 'Choose Pro monthly' });
  for (let count = 1; count <= responses.length; count++) {
    await choose.click();
    await expect.poll(() => posts).toBe(count);
    await expect(page.getByRole('alert').filter({ hasText: 'We couldn’t open test Checkout.' })).toBeVisible();
    await expect(choose).toBeEnabled();
    await expect(page).toHaveURL(/\/dashboard\/billing$/);
  }
});

test('backend errors allow explicit retry and a Customer conflict is handled without leaking details', async ({ page }) => {
  await mockBilling(page);
  let posts = 0;
  await page.route('**/api/v1/billing/checkout', route => {
    const status = [503, 409, 401][posts++];
    return route.fulfill({ status, json: { message: 'Internal Customer cus_private' } });
  });
  await page.goto('/dashboard/billing');
  const choose = page.getByRole('button', { name: 'Choose Pro monthly' });
  await choose.click();
  await expect(page.getByText('We couldn’t open test Checkout. Please try the same option again.')).toBeVisible();
  expect(posts).toBe(1);
  await choose.click();
  await expect(page.getByRole('main').getByRole('alert')).toContainText('If you already started Checkout');
  await expect(page.getByText(/cus_private/)).toHaveCount(0);
  expect(posts).toBe(2);
  await choose.click();
  await expect(page).toHaveURL(/\/login$/);
  expect(posts).toBe(3);
});
