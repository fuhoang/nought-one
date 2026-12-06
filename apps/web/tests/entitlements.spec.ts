import { randomUUID } from 'node:crypto';
import type { Page } from '@playwright/test';
import { test, expect, setFixtureArchive, setFixtureCoverage, type Session } from './support/fixtures';

const enforced = process.env.ENTITLEMENT_ENFORCEMENT_ENABLED === 'true';

async function signIn(page: Page, session: Session) {
  await page.goto('/login');
  await page.getByLabel('Email', { exact: true }).fill(session.email);
  await page.getByLabel('Password', { exact: true }).fill(session.password);
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Your cards.' })).toBeVisible();
}

async function addCard(session: Session, name: string, published = false): Promise<string> {
  const response = await session.mutate('POST', '/api/v1/cards', {
    slug: `entitlements-${randomUUID()}`, display_name: name, is_published: published,
  });
  expect(response.status()).toBe(201);
  return (await response.json()).data.id;
}

test('disabled enforcement leaves creation available beyond the catalogue limit', async ({ page, session }) => {
  test.skip(enforced, 'Requires default-off enforcement.');
  await addCard(session, 'Second card');
  await addCard(session, 'Third card');
  setFixtureArchive(session.card, true);
  await signIn(page, session);
  await expect(page.getByText('3 cards', { exact: true })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Create card', exact: true })).toBeVisible();
  await expect(page.getByText(/Free plan|total card allowance/)).toHaveCount(0);
  const archived = page.getByRole('listitem').filter({ hasText: session.card.display_name });
  await expect(archived.getByText('Archived', { exact: true })).toBeVisible();
  await expect(archived.getByRole('link', { name: /View public card/ })).toHaveCount(0);
  await expect(page.getByRole('listitem').filter({ hasText: 'Third card' }).getByText('Unpublished')).toBeVisible();
});

test('Free dashboard refreshes capacity after deleting a card', async ({ page, session }) => {
  test.skip(!enforced, 'Requires commercial enforcement in the isolated API.');
  await signIn(page, session);
  await expect(page.getByText(/Free plan · 1 of 2 total cards/)).toBeVisible();
  await expect(page.getByRole('link', { name: 'Create card', exact: true })).toBeVisible();
  await addCard(session, 'Remove this card');
  await page.reload();
  await expect(page.getByRole('button', { name: 'Create card', exact: true })).toBeDisabled();
  await page.getByRole('link', { name: 'Edit card for Remove this card' }).click();
  await page.getByRole('button', { name: 'Delete card', exact: true }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Delete card' }).click();
  await expect(page.getByText(/Free plan · 1 of 2 total cards/)).toBeVisible();
  await expect(page.getByRole('link', { name: 'Create card', exact: true })).toBeVisible();
});

test('Pro capacity and scheduler-independent archives are reflected without losing private editing', async ({ page, session }) => {
  test.skip(!enforced, 'Requires commercial enforcement in the isolated API.');
  setFixtureCoverage(session.card, 'pro');
  for (let index = 2; index <= 9; index++) await addCard(session, `Card ${index}`, index <= 3);
  await signIn(page, session);
  await expect(page.getByText(/Pro plan · 9 of 10 total cards/)).toBeVisible();
  await expect(page.getByRole('link', { name: 'Create card', exact: true })).toBeVisible();
  await addCard(session, 'Card 10');
  await page.reload();
  await expect(page.getByText(/Pro plan · 10 of 10 total cards/)).toBeVisible();
  await expect(page.getByRole('button', { name: 'Create card', exact: true })).toBeDisabled();

  setFixtureCoverage(session.card, 'expired');
  await page.reload();
  await expect(page.getByText(/Free plan · 10 of 2 total cards · 2 non-archived · 8 archived/)).toBeVisible();
  const archived = page.getByRole('listitem').filter({ has: page.getByRole('heading', { name: 'Card 3', exact: true }) });
  await expect(archived.getByText('Archived', { exact: true })).toBeVisible();
  await expect(archived.getByRole('link', { name: /View public card/ })).toHaveCount(0);
  const privateCard = (await (await session.api.get('/api/v1/cards')).json()).data.find((item: { display_name: string }) => item.display_name === 'Card 3');
  expect(privateCard.archived_at).toBeNull();
  expect(privateCard.effective_archived).toBe(true);
  await archived.getByRole('link', { name: 'View analytics for Card 3' }).click();
  await expect(page.getByText('Your card is archived. Historical activity is still available; new activity is not collected.')).toBeVisible();
  await page.getByRole('link', { name: 'Edit card', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Archived', exact: true })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Live preview' })).toBeVisible();
  await expect(page.getByRole('link', { name: /View public card/ })).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Save profile' })).toBeEnabled();
});

test('a stale creation form handles the real quota conflict and preserves input', async ({ page, session }) => {
  test.skip(!enforced, 'Requires commercial enforcement in the isolated API.');
  await signIn(page, session);
  await page.getByRole('link', { name: 'Create card', exact: true }).click();
  await page.getByLabel('Display name').fill('Unsaved draft');
  await page.getByLabel('Public URL slug').fill(`stale-${randomUUID()}`);
  const second = await addCard(session, 'Concurrent card');
  const refresh = page.waitForResponse(response => response.url().endsWith('/me/entitlements') && response.ok());
  const conflict = page.waitForResponse(response => response.url().endsWith('/api/v1/cards') && response.status() === 409);
  await page.getByRole('button', { name: 'Create draft' }).click();
  expect((await (await conflict).json()).code).toBe('card_quota_exceeded');
  await refresh;
  await expect(page.getByRole('alert').filter({ hasText: 'total card allowance' })).toBeVisible();
  await expect(page.getByLabel('Display name')).toHaveValue('Unsaved draft');
  await expect(page.getByLabel('Public URL slug')).toHaveValue(/^stale-/);
  await expect(page.getByRole('button', { name: 'Create draft' })).toBeDisabled();

  expect((await session.mutate('DELETE', `/api/v1/cards/${second}`)).status()).toBe(204);
  await page.getByRole('button', { name: 'Check card allowance again' }).click();
  await expect(page.getByRole('button', { name: 'Create draft' })).toBeEnabled();
  await expect(page.getByLabel('Display name')).toHaveValue('Unsaved draft');
});

test('entitlement errors leave card management accessible and can be retried', async ({ page, session }) => {
  await page.route('**/api/v1/me/entitlements', route => route.fulfill({ status: 503, json: {} }));
  await signIn(page, session);
  await expect(page.getByText('Card allowance is temporarily unavailable.')).toBeVisible();
  await expect(page.getByRole('link', { name: `Edit card for ${session.card.display_name}` })).toBeVisible();
  await expect(page.getByText(/Free plan|Pro plan/)).toHaveCount(0);
  await page.unroute('**/api/v1/me/entitlements');
  const recovery = page.waitForResponse(response => response.url().endsWith('/me/entitlements') && response.ok());
  await page.getByRole('button', { name: 'Retry allowance check' }).click();
  await recovery;
  await expect(page.getByText('Card allowance is temporarily unavailable.')).toHaveCount(0);
});

test('an expired entitlement session uses the existing dashboard sign-in recovery', async ({ page, session }) => {
  // Simulate the session expiring between the successful session check and entitlement read.
  let expired = false;
  await page.route('**/api/v1/me', route => expired ? route.fulfill({ status: 401, json: {} }) : route.continue());
  await page.route('**/api/v1/me/entitlements', route => {
    expired = true;
    return route.fulfill({ status: 401, json: {} });
  });
  await page.goto('/login');
  await page.getByLabel('Email', { exact: true }).fill(session.email);
  await page.getByLabel('Password', { exact: true }).fill(session.password);
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await expect.poll(() => expired).toBe(true);
  await expect(page).toHaveURL(/\/login$/);
  await expect(page.getByRole('heading', { name: 'Your cards.' })).toHaveCount(0);
});
