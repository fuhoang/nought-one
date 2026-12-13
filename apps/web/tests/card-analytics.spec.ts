import AxeBuilder from '@axe-core/playwright';
import { test, expect, setFixtureCoverage, type Session } from './support/fixtures';
import type { Page } from '@playwright/test';

async function open(page: Page, session: Session) {
  await page.context().addCookies((await session.api.storageState()).cookies);
  await page.goto(`/dashboard/cards/${session.card.id}/analytics`);
}
async function seedActivity(session: Session) {
  expect((await session.mutate('POST', `/api/v1/cards/${session.card.id}/links`, { type: 'website', label: 'Work', url: 'https://example.com' })).status()).toBe(201);
  for (const event_type of ['view', 'view', 'link_click']) {
    expect((await session.api.post(`/api/v1/public/cards/${session.card.slug}/events`, { data: { event_type } })).status()).toBe(204);
  }
}

test('dashboard links to owner analytics including unpublished history with accessible UTC periods', async ({ page, session }, testInfo) => {
  await seedActivity(session);
  await session.mutate('PATCH', `/api/v1/cards/${session.card.id}`, { is_published: false });
  await page.context().addCookies((await session.api.storageState()).cookies);
  await page.goto('/dashboard');
  await page.getByRole('link', { name: `View analytics for ${session.card.display_name}` }).click();
  await expect(page.getByRole('heading', { name: 'Card analytics.' })).toBeVisible();
  await expect(page.getByText('Your card is unpublished.', { exact: false })).toBeVisible();
  await expect(page.locator('.analytics-totals dd')).toHaveText(['2', '1']);
  await expect(page.locator('tbody tr')).toHaveCount(7);
  await expect(page.getByRole('status')).toContainText('UTC · Includes today');
  const selector = page.getByRole('radio', { name: 'Last 7 days', exact: true });
  await selector.focus();
  await page.keyboard.press('ArrowRight');
  await expect(page.getByRole('radio', { name: 'Last 30 days', exact: true })).toBeChecked();
  await expect(page.locator('tbody tr')).toHaveCount(30);
  await expect(page.locator('.analytics-totals dd')).toHaveText(['2', '1']);
  expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([]);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await page.screenshot({ path: testInfo.outputPath('analytics.png'), fullPage: true });
  await page.getByRole('link', { name: 'Edit card', exact: true }).click();
  await expect(page).toHaveURL(new RegExp(`/dashboard/cards/${session.card.id}/edit$`));
});

test('empty analytics shows zeros and useful guidance', async ({ page, session }) => {
  if (process.env.ENTITLEMENT_ENFORCEMENT_ENABLED !== 'true') setFixtureCoverage(session.card, 'pro');
  await open(page, session);
  await expect(page.getByRole('heading', { name: 'No activity yet.' })).toBeVisible();
  await expect(page.locator('.analytics-totals dd')).toHaveText(['0', '0']);
  await expect(page.locator('tbody tr')).toHaveCount(7);
  await expect(page.getByText(/Share your public card to get started/)).toBeVisible();
  await expect(page.getByRole('radio', { name: 'Last 90 days' })).toHaveCount(0);
  await expect(page.getByRole('region', { name: 'Individual link performance' })).toHaveCount(0);
});

test('Pro analytics shows retained history and attributed clicks, then falls back after downgrade', async ({ page, session }, testInfo) => {
  test.skip(process.env.ENTITLEMENT_ENFORCEMENT_ENABLED !== 'true', 'Requires the isolated enforcement-enabled API.');
  await seedActivity(session);
  setFixtureCoverage(session.card, 'pro');
  await page.context().route('https://example.com/', route => route.fulfill({ body: 'Fixture destination' }));
  await page.goto(`/c/${session.card.slug}`);
  const click = page.waitForResponse(response =>
    response.url().endsWith('/events') && response.request().postDataJSON().event_type === 'link_click');
  await page.getByRole('link', { name: 'Work', exact: false }).click();
  const event = await click;
  expect(event.status()).toBe(204);
  expect(event.request().postDataJSON().link_id).toMatch(/^[a-f0-9-]{36}$/i);

  await page.clock.install();
  await open(page, session);
  const ninetyDays = page.getByRole('radio', { name: 'Last 90 days' });
  const performance = page.getByRole('region', { name: 'Individual link performance' });
  await ninetyDays.check();
  await expect(page.getByText(/History before .* is unavailable/)).toBeVisible();
  await expect(performance.getByRole('row', { name: 'Work 1' })).toBeVisible();
  await expect(performance.getByText('Unattributed clicks: 1')).toBeVisible();
  expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([]);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await page.screenshot({ path: testInfo.outputPath('premium-analytics.png'), fullPage: true });

  setFixtureCoverage(session.card, 'expired');
  await page.clock.fastForward(60_001);
  await expect(page.getByRole('radio', { name: 'Last 30 days' })).toBeChecked();
  await expect(ninetyDays).toHaveCount(0);
  await expect(performance).toHaveCount(0);
  await expect(page.locator('.analytics-totals dd').nth(1)).toHaveText('2');
});

test('loading and failed requests hide prior data and retry preserves selected period', async ({ page, session }) => {
  await seedActivity(session);
  let release!: () => void;
  const gate = new Promise<void>(resolve => { release = resolve; });
  await page.route('**/analytics?days=7', async route => { await gate; await route.continue(); });
  await open(page, session);
  await expect(page.getByRole('status')).toHaveText('Loading analytics…');
  await expect(page.locator('.analytics-totals')).toHaveCount(0);
  release();
  await expect(page.locator('.analytics-totals dd')).toHaveText(['2', '1']);
  await page.route('**/analytics?days=30', route => route.fulfill({ status: 503, json: { message: 'Unavailable' } }));
  await page.getByRole('radio', { name: 'Last 30 days', exact: true }).check();
  await expect(page.locator('#analytics-main').getByRole('alert')).toHaveText('We couldn’t load your analytics. Please try again.');
  await expect(page.locator('.analytics-totals')).toHaveCount(0);
  await expect(page.getByRole('radio', { name: 'Last 30 days', exact: true })).toBeChecked();
  await page.unroute('**/analytics?days=30');
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(page.locator('tbody tr')).toHaveCount(30);
  await expect(page.locator('.analytics-totals dd')).toHaveText(['2', '1']);
});

test('rapid period changes cannot display stale results', async ({ page, session }) => {
  await open(page, session);
  await expect(page.locator('tbody tr')).toHaveCount(7);
  let release!: () => void;
  const gate = new Promise<void>(resolve => { release = resolve; });
  await page.route('**/analytics?days=30', async route => { await gate; await route.continue().catch(() => {}); });
  const started = page.waitForRequest('**/analytics?days=30');
  await page.getByRole('radio', { name: 'Last 30 days', exact: true }).check();
  await started;
  await expect(page.getByRole('status')).toHaveText('Loading analytics…');
  await page.getByRole('radio', { name: 'Last 7 days', exact: true }).check();
  await expect(page.locator('tbody tr')).toHaveCount(7);
  release();
  await expect(page.getByRole('radio', { name: 'Last 7 days', exact: true })).toBeChecked();
  await expect(page.locator('tbody tr')).toHaveCount(7);
});

test('session expiry clears private report and offers sign in without redirect loops', async ({ page, session }) => {
  await seedActivity(session);
  await open(page, session);
  await expect(page.locator('.analytics-totals dd')).toHaveText(['2', '1']);
  await page.request.get('http://localhost:8011/sanctum/csrf-cookie');
  const token = (await page.context().cookies()).find(cookie => cookie.name === 'XSRF-TOKEN')!.value;
  expect((await page.request.post('http://localhost:8011/logout', { headers: { Accept: 'application/json', Origin: 'http://localhost:3011', 'X-XSRF-TOKEN': decodeURIComponent(token) } })).status()).toBe(200);
  await page.getByRole('radio', { name: 'Last 30 days', exact: true }).check();
  await expect(page.locator('#analytics-main').getByRole('alert')).toContainText('Your session has ended.');
  await expect(page.locator('.analytics-totals')).toHaveCount(0);
  await page.getByRole('link', { name: 'Sign in', exact: true }).click();
  await expect(page).toHaveURL(/\/login$/);
  // Restore the fixture session so its cleanup remains authenticated.
  await session.mutate('POST', '/login', { email: session.email, password: session.password });
});

test('guests and another account cannot see a private report', async ({ page, session }) => {
  await page.goto(`/dashboard/cards/${session.card.id}/analytics`);
  await expect(page).toHaveURL(/\/login$/);
  await page.goto('/register');
  await page.getByLabel('Name', { exact: true }).fill('Other owner');
  await page.getByLabel('Email', { exact: true }).fill(`other-${session.email}`);
  await page.getByLabel('Password', { exact: true }).fill('IsolatedTesting123!');
  await page.getByLabel('Confirm password', { exact: true }).fill('IsolatedTesting123!');
  await page.getByRole('button', { name: 'Create account', exact: true }).click();
  await expect(page).toHaveURL(/\/dashboard$/);
  await page.goto(`/dashboard/cards/${session.card.id}/analytics`);
  await expect(page.getByRole('heading', { name: 'Card unavailable.' })).toBeVisible();
  await expect(page.getByText(session.card.display_name, { exact: true })).toHaveCount(0);
  await expect(page.locator('.analytics-totals')).toHaveCount(0);
});
