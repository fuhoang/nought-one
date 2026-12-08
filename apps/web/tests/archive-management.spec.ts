import { randomUUID } from 'node:crypto';
import type { Page } from '@playwright/test';
import { test, expect, setFixtureCoverage, type CardFixture, type Session } from './support/fixtures';

const enforced = process.env.ENTITLEMENT_ENFORCEMENT_ENABLED === 'true';

function tile(page: Page, name: string) {
  return page.getByRole('listitem').filter({ has: page.getByRole('heading', { name, exact: true }) });
}

async function signIn(page: Page, session: Session) {
  await page.goto('/login');
  await page.getByLabel('Email', { exact: true }).fill(session.email);
  await page.getByLabel('Password', { exact: true }).fill(session.password);
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Your cards.' })).toBeVisible();
}

async function addCard(session: Session, name: string, published = false): Promise<CardFixture> {
  const response = await session.mutate('POST', '/api/v1/cards', {
    slug: `archive-ui-${randomUUID()}`, display_name: name, is_published: published,
  });
  expect(response.status()).toBe(201);
  return (await response.json()).data;
}

function archivePath(card: CardFixture) {
  return `/api/v1/cards/${card.id}/archive`;
}

async function selectFilter(page: Page, name: string) {
  await page.getByRole('group', { name: 'Filter cards' }).getByRole('button', { name, exact: true }).click();
}

test('archives the last active card and restores its public intent without losing private access', async ({ page, session }) => {
  await signIn(page, session);
  const card = tile(page, session.card.display_name);
  const actions = page.getByRole('group', { name: 'Filter cards' });
  await expect(actions.getByRole('button', { name: 'All', exact: true })).toHaveAttribute('aria-pressed', 'true');
  await selectFilter(page, 'Active');
  const archive = card.getByRole('button', { name: /^Archive / });
  await expect(archive).toBeEnabled();
  await archive.click();
  let dialog = page.getByRole('dialog');
  await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeFocused();
  await expect(dialog).toContainText('public card will become unavailable');
  await page.keyboard.press('Escape');
  await expect(dialog).toHaveCount(0);
  await expect(archive).toBeFocused();
  await archive.click();
  await page.getByRole('dialog').getByRole('button', { name: 'Archive card' }).click();

  await expect(page.getByRole('heading', { name: 'No active cards.' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Your cards.' })).toBeFocused();
  await expect(page.getByRole('status').filter({ hasText: 'Card archived.' })).toBeVisible();
  const publicPath = `/c/${session.card.slug}`;
  expect((await page.request.get(publicPath)).status()).toBe(404);

  await selectFilter(page, 'Archived');
  await expect(card.getByRole('link', { name: /^Edit card/ })).toBeVisible();
  await expect(card.getByRole('link', { name: /^View analytics/ })).toBeVisible();
  await expect(card.getByRole('link', { name: /^View public card/ })).toHaveCount(0);
  await expect(card.getByText('No active cards are available to swap.')).toBeVisible();
  await card.getByRole('button', { name: /^Restore / }).click();
  dialog = page.getByRole('dialog');
  await expect(dialog).toContainText('if it is published when restoration is processed', { ignoreCase: true });
  await dialog.getByRole('button', { name: 'Cancel' }).click();
  await expect(card.getByText('Archived', { exact: true })).toBeVisible();
  await card.getByRole('button', { name: /^Restore / }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Restore card' }).click();
  await expect(page.getByRole('heading', { name: 'No archived cards.' })).toBeVisible();
  expect((await page.request.get(publicPath)).status()).toBe(200);
});

test('requires consent to restore a draft and preserves its publication setting', async ({ page, session }) => {
  const draft = await addCard(session, 'Unpublished draft');
  await signIn(page, session);
  const card = tile(page, draft.display_name);
  await card.getByRole('button', { name: /^Archive / }).click();
  const dialog = page.getByRole('dialog');
  await expect(dialog).toContainText('stay private');
  await dialog.getByRole('button', { name: 'Archive card' }).click();
  await expect(card.getByText('Archived', { exact: true })).toBeVisible();
  let restores = 0;
  page.on('request', request => {
    if (request.method() === 'DELETE' && request.url().endsWith(archivePath(draft))) restores++;
  });
  await card.getByRole('button', { name: /^Restore / }).click();
  await expect(dialog).toContainText('If it is unpublished, it will remain a draft.');
  await dialog.getByRole('button', { name: 'Cancel' }).click();
  expect(restores).toBe(0);
  await card.getByRole('button', { name: /^Restore / }).click();
  await dialog.getByRole('button', { name: 'Restore card' }).click();
  await expect(card.getByText('Unpublished', { exact: true })).toBeVisible();
  expect(restores).toBe(1);
  await expect(dialog).toHaveCount(0);
  await expect(card.getByRole('link', { name: /^View public card/ })).toHaveCount(0);
  expect((await page.request.get(`/c/${draft.slug}`)).status()).toBe(404);
});

test('filters across pages and swaps with an unselected draft on the second candidate page', async ({ page, session }) => {
  test.skip(enforced, 'More than 15 active fixtures require default-off enforcement.');
  const outgoing = await addCard(session, 'Older outgoing draft');
  for (let i = 1; i <= 15; i++) await addCard(session, `Newer draft ${i}`);
  expect((await session.mutate('PUT', archivePath(session.card))).status()).toBe(200);
  await signIn(page, session);
  await page.getByRole('navigation', { name: 'Card pages' }).getByRole('button', { name: 'Next' }).click();
  await expect(page.getByText('Page 2 of 2')).toBeVisible();
  await selectFilter(page, 'Archived');
  const card = tile(page, session.card.display_name);
  await expect(page.getByText('Page 1 of 1')).toBeVisible();
  await expect(card.getByRole('button', { name: /^Swap/ })).toBeEnabled();
  await card.getByRole('button', { name: /^Swap/ }).click();
  let dialog = page.getByRole('dialog');
  await expect(dialog.getByRole('button', { name: 'Swap cards' })).toBeDisabled();
  await dialog.getByRole('button', { name: 'Cancel' }).click();
  await expect(card.getByRole('button', { name: /^Swap/ })).toBeFocused();
  await card.getByRole('button', { name: /^Swap/ }).click();
  dialog = page.getByRole('dialog');
  await dialog.getByRole('navigation', { name: 'Swap candidate pages' }).getByRole('button', { name: 'Next' }).click();
  await dialog.getByRole('radio', { name: /Older outgoing draft/ }).check();
  await dialog.getByRole('navigation', { name: 'Swap candidate pages' }).getByRole('button', { name: 'Previous' }).click();
  await expect(dialog.getByRole('status').filter({ hasText: 'Older outgoing draft' })).toBeVisible();
  await expect(dialog.getByRole('status').filter({ hasText: 'Older outgoing draft' })).toContainText('if it is published when the swap is processed');

  const mutations: string[] = [];
  page.on('request', request => {
    if (request.method() !== 'GET' && /\/api\/v1\/cards\/(swap|[^/]+\/archive)$/.test(request.url())) mutations.push(request.url());
  });
  await dialog.getByRole('button', { name: 'Swap cards' }).click();
  await expect(page.getByRole('status').filter({ hasText: 'Cards swapped.' })).toBeVisible();
  await expect(card).toHaveCount(0);
  await expect(tile(page, outgoing.display_name).getByText('Archived', { exact: true })).toBeVisible();
  expect(mutations).toHaveLength(1);
  expect(mutations[0]).toMatch(/\/cards\/swap$/);
  const outgoingStatus = await (await session.api.get(`/api/v1/cards/${outgoing.id}`)).json();
  expect(outgoingStatus.data.is_published).toBe(false);
  expect((await page.request.get(`/c/${session.card.slug}`)).status()).toBe(200);
});

test('capacity hints stay separate from creation and a stale full result offers swap recovery', async ({ page, session }) => {
  test.skip(!enforced, 'Requires commercial enforcement in the isolated API.');
  setFixtureCoverage(session.card, 'pro');
  const draft = await addCard(session, 'Outgoing draft');
  const extra = await addCard(session, 'Another active card', true);
  expect((await session.mutate('PUT', archivePath(session.card))).status()).toBe(200);
  await signIn(page, session);
  await expect(page.getByText(/Pro plan · 3 of 10 total cards/)).toBeVisible();
  const card = tile(page, session.card.display_name);
  await card.getByRole('button', { name: /^Restore / }).click();
  const dialog = page.getByRole('dialog');
  await expect(dialog).toBeVisible();
  setFixtureCoverage(session.card, 'expired');
  await dialog.getByRole('button', { name: 'Restore card' }).click();

  await expect(page.getByRole('alert').filter({ hasText: 'Your active-card allowance is full' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Create card', exact: true })).toBeDisabled();
  await card.getByRole('button', { name: /^Choose an active card to swap/ }).click();
  await page.getByRole('dialog').getByRole('radio', { name: /Outgoing draft/ }).check();
  await page.getByRole('dialog').getByRole('button', { name: 'Swap cards' }).click();
  await expect(page.getByRole('status').filter({ hasText: 'Cards swapped.' })).toBeVisible();
  await expect(tile(page, draft.display_name).getByText('Archived', { exact: true })).toBeVisible();
  await expect(tile(page, extra.display_name).getByRole('link', { name: /^View public card/ })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Create card', exact: true })).toBeDisabled();
});

test('keeps editor drafts on resume when archive and publication change in another browser session', async ({ page, session }) => {
  await signIn(page, session);
  await tile(page, session.card.display_name).getByRole('link', { name: /^Edit card/ }).click();
  const name = page.getByLabel('Display name');
  await expect(name).toHaveValue(session.card.display_name);
  await name.fill('Unsaved editor draft');
  const appearance = page.getByRole('radio', { name: 'Dark', exact: true });
  await appearance.check();
  await expect(page.getByRole('link', { name: /View public card/ })).toBeVisible();
  expect((await session.mutate('PUT', archivePath(session.card))).status()).toBe(200);
  await page.evaluate(() => window.dispatchEvent(new Event('focus')));
  await expect(page.getByRole('heading', { name: 'Archived', exact: true })).toBeVisible();
  await expect(page.getByRole('link', { name: /View public card/ })).toHaveCount(0);
  await expect(name).toHaveValue('Unsaved editor draft');
  await expect(appearance).toBeChecked();
  await expect(page.getByText('Unsaved profile changes')).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Live preview' })).toBeVisible();

  expect((await session.mutate('DELETE', archivePath(session.card))).status()).toBe(200);
  expect((await session.mutate('PATCH', `/api/v1/cards/${session.card.id}`, { is_published: false })).status()).toBe(200);
  await page.evaluate(() => window.dispatchEvent(new Event('focus')));
  await expect(page.getByRole('heading', { name: 'Unpublished', exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Publish card' })).toBeVisible();
  await expect(name).toHaveValue('Unsaved editor draft');
  await expect(appearance).toBeChecked();

  await page.route(`**/api/v1/cards/${session.card.id}`, route => route.request().method() === 'GET'
    ? route.fulfill({ status: 503, json: {} }) : route.continue());
  await page.evaluate(() => window.dispatchEvent(new Event('focus')));
  await expect(page.getByRole('button', { name: 'Retry public status' })).toBeVisible();
  await expect(name).toHaveValue('Unsaved editor draft');
  await expect(appearance).toBeChecked();
});

test('does not replay an atomic swap after the server commits but the response is lost', async ({ page, session }) => {
  const outgoing = await addCard(session, 'Another draft');
  expect((await session.mutate('PUT', archivePath(session.card))).status()).toBe(200);
  await signIn(page, session);
  const incomingTile = tile(page, session.card.display_name);
  await incomingTile.getByRole('button', { name: /^Swap/ }).click();
  const dialog = page.getByRole('dialog');
  await dialog.getByRole('radio', { name: /Another draft/ }).check();

  let writes = 0;
  await page.route('**/api/v1/cards/swap', async route => {
    if (route.request().method() !== 'POST') return route.continue();
    writes++;
    const response = await route.fetch();
    expect(response.status()).toBe(200);
    await route.abort();
  });
  await dialog.getByRole('button', { name: 'Swap cards' }).evaluate(button => {
    if (!(button instanceof HTMLButtonElement)) throw new Error('Expected the swap submit button.');
    button.click();
    button.click();
  });
  await expect(page.getByRole('alert').filter({ hasText: 'We couldn’t confirm the change' })).toBeVisible();
  await expect(incomingTile.getByRole('link', { name: /^View public card/ })).toBeVisible();
  await expect(tile(page, outgoing.display_name).getByText('Archived', { exact: true })).toBeVisible();
  expect(writes).toBe(1);
});

test('keeps a confirmed archive when the list refresh fails', async ({ page, session }) => {
  await signIn(page, session);
  let failRefresh = false;
  await page.route('**/api/v1/cards?*', route => failRefresh
    ? route.fulfill({ status: 503, json: {} }) : route.continue());
  let writes = 0;
  await page.route(`**${archivePath(session.card)}`, async route => {
    if (route.request().method() !== 'PUT') return route.continue();
    writes++;
    const response = await route.fetch();
    failRefresh = true;
    await route.fulfill({ response });
  });
  const card = tile(page, session.card.display_name);
  await card.getByRole('button', { name: /^Archive / }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Archive card' }).click();

  await expect(page.getByRole('status').filter({ hasText: 'Card archived.' })).toBeVisible();
  await expect(page.getByRole('alert').filter({ hasText: 'We couldn’t refresh your cards' })).toBeVisible();
  await expect(card.getByText('Archived', { exact: true })).toBeVisible();
  await expect(card.getByRole('link', { name: /^View public card/ })).toHaveCount(0);
  failRefresh = false;
  await page.getByRole('button', { name: 'Retry refresh' }).click();
  await expect(card.getByRole('button', { name: /^Restore / })).toBeEnabled();
  expect(writes).toBe(1);
});

test('refreshes the picker after an outgoing card becomes archived', async ({ page, session }) => {
  const outgoing = await addCard(session, 'Changing outgoing card');
  expect((await session.mutate('PUT', archivePath(session.card))).status()).toBe(200);
  await signIn(page, session);
  const card = tile(page, session.card.display_name);
  await card.getByRole('button', { name: /^Swap/ }).click();
  await page.getByRole('dialog').getByRole('radio', { name: /Changing outgoing card/ }).check();
  expect((await session.mutate('PUT', archivePath(outgoing))).status()).toBe(200);
  await page.getByRole('dialog').getByRole('button', { name: 'Swap cards' }).click();
  await expect(page.getByRole('alert').filter({ hasText: 'One of these cards changed' })).toBeVisible();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(card.getByText('No active cards are available to swap.')).toBeVisible();
  await expect(card.getByRole('button', { name: /^Swap/ })).toHaveCount(0);
});

test('hides over-limit transition swap after a stale selection receives the capacity conflict', async ({ page, session }) => {
  test.skip(!enforced, 'Requires commercial enforcement in the isolated API.');
  setFixtureCoverage(session.card, 'pro');
  const outgoing = await addCard(session, 'Transition outgoing');
  await addCard(session, 'Transition active two', true);
  await addCard(session, 'Transition active three', true);
  expect((await session.mutate('PUT', archivePath(session.card))).status()).toBe(200);
  await signIn(page, session);
  const card = tile(page, session.card.display_name);
  await card.getByRole('button', { name: /^Swap/ }).click();
  await page.getByRole('dialog').getByRole('radio', { name: /Transition outgoing/ }).check();
  setFixtureCoverage(session.card, 'transition');
  await page.getByRole('dialog').getByRole('button', { name: 'Swap cards' }).click();
  await expect(page.getByRole('alert').filter({ hasText: 'A swap would leave you above your active-card allowance' })).toBeVisible();
  await expect(page.getByText(/above your active-card allowance.*reach it before swapping/)).toBeVisible();
  await expect(card.getByRole('button', { name: /^Swap/ })).toHaveCount(0);
  await expect(card.getByRole('button', { name: /^Restore / })).toBeDisabled();

  setFixtureCoverage(session.card, 'expired');
  await page.reload();
  await selectFilter(page, 'Archived');
  const effectiveOnly = await (await session.api.get(`/api/v1/cards/${outgoing.id}`)).json();
  expect(effectiveOnly.data.archived_at).toBeNull();
  expect(effectiveOnly.data.effective_archived).toBe(true);
  await expect(tile(page, outgoing.display_name).getByText('Archived', { exact: true })).toBeVisible();
  await expect(tile(page, outgoing.display_name).getByRole('button', { name: /^Archive / })).toHaveCount(0);
});

test('corrects the last filtered page after restore and ignores an obsolete filter request', async ({ page, session }) => {
  test.skip(enforced, 'More than 15 archive fixtures require default-off enforcement.');
  expect((await session.mutate('PUT', archivePath(session.card))).status()).toBe(200);
  for (let i = 1; i <= 15; i++) {
    const draft = await addCard(session, `Archived draft ${i}`);
    expect((await session.mutate('PUT', archivePath(draft))).status()).toBe(200);
  }
  await signIn(page, session);
  await selectFilter(page, 'Archived');
  await page.getByRole('navigation', { name: 'Card pages' }).getByRole('button', { name: 'Next' }).click();
  await expect(page.getByText('Page 2 of 2')).toBeVisible();
  const card = tile(page, session.card.display_name);
  await card.getByRole('button', { name: /^Restore / }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Restore card' }).click();
  await expect(page.getByText('Page 1 of 1')).toBeVisible();
  await expect(page.getByRole('list', { name: 'Your cards' }).getByRole('listitem')).toHaveCount(15);

  const blocked = Promise.withResolvers<void>();
  const release = Promise.withResolvers<void>();
  await page.route('**/api/v1/cards?*', async route => {
    if (new URL(route.request().url()).searchParams.get('archive_state') !== 'all') return route.continue();
    blocked.resolve();
    await release.promise;
    await route.fulfill({ status: 503, json: {} }).catch(() => {});
  });
  try {
    await selectFilter(page, 'All');
    await blocked.promise;
    await selectFilter(page, 'Active');
    await expect(card.getByRole('link', { name: /^View public card/ })).toBeVisible();
  } finally {
    release.resolve();
  }
  await expect(page.getByRole('button', { name: 'Active', exact: true })).toHaveAttribute('aria-pressed', 'true');
  await expect(page.getByText('We couldn’t load your cards. Please try again.')).toHaveCount(0);
});

test('a pending editor status read cannot replace a newer save result', async ({ page, session }) => {
  await signIn(page, session);
  await tile(page, session.card.display_name).getByRole('link', { name: /^Edit card/ }).click();
  const field = page.getByLabel('Display name');
  await expect(field).toHaveValue(session.card.display_name);
  const captured = Promise.withResolvers<void>();
  const release = Promise.withResolvers<void>();
  const refreshed = Promise.withResolvers<void>();
  let reads = 0;
  await page.route(`**/api/v1/cards/${session.card.id}`, async route => {
    if (route.request().method() !== 'GET') return route.continue();
    if (++reads > 1) {
      await route.continue();
      refreshed.resolve();
      return;
    }
    const old = await route.fetch();
    captured.resolve();
    await release.promise;
    await route.fulfill({ response: old }).catch(() => {});
  });
  try {
    await page.evaluate(() => window.dispatchEvent(new Event('focus')));
    await captured.promise;
    expect((await session.mutate('PUT', archivePath(session.card))).status()).toBe(200);
    await field.fill('Saved during status read');
    const saved = page.waitForResponse(response => new URL(response.url()).pathname === `/api/v1/cards/${session.card.id}`
      && response.request().method() === 'PATCH', { timeout: 20_000 });
    await page.getByRole('button', { name: 'Save profile' }).click();
    expect((await saved).status()).toBe(200);
    await refreshed.promise;
    await expect(page.getByRole('heading', { name: 'Archived', exact: true })).toBeVisible();
  } finally {
    release.resolve();
  }
  await expect(page.getByRole('link', { name: /View public card/ })).toHaveCount(0);
  await expect(field).toHaveValue('Saved during status read');
  expect(reads).toBe(2);
});

test('draft restoration requires consent even when publication changes after preflight', async ({ page, session }) => {
  const draft = await addCard(session, 'Changing draft');
  expect((await session.mutate('PUT', archivePath(draft))).status()).toBe(200);
  await signIn(page, session);
  const resource = `/api/v1/cards/${draft.id}`;
  const writes: string[] = [];
  await page.route(`**${archivePath(draft)}`, async route => {
    if (route.request().method() === 'DELETE') {
      writes.push('restore');
      expect((await session.mutate('PATCH', resource, { is_published: true })).status()).toBe(200);
    }
    await route.continue();
  });
  await tile(page, draft.display_name).getByRole('button', { name: /^Restore / }).click();
  const dialog = page.getByRole('dialog');
  await expect(dialog).toContainText('may become publicly available again');
  expect(writes).toEqual([]);
  await dialog.getByRole('button', { name: 'Restore card' }).click();
  await expect(tile(page, draft.display_name).getByRole('link', { name: /^View public card/ })).toBeVisible();
  expect(writes).toEqual(['restore']);
});

test('coalesces resumes while a save and while a deferred status read are pending', async ({ page, session }) => {
  await signIn(page, session);
  await tile(page, session.card.display_name).getByRole('link', { name: /^Edit card/ }).click();
  const name = page.getByLabel('Display name');
  await expect(name).toHaveValue(session.card.display_name);
  await name.fill('Keep this unsaved profile');
  const appearance = page.getByRole('radio', { name: 'Dark', exact: true });
  await appearance.check();

  const saveEntered = Promise.withResolvers<void>();
  const saveRelease = Promise.withResolvers<void>();
  const readEntered = Promise.withResolvers<void>();
  const readRelease = Promise.withResolvers<void>();
  const secondRead = Promise.withResolvers<void>();
  let reads = 0;
  await page.route(`**/api/v1/cards/${session.card.id}`, async route => {
    if (route.request().method() === 'PATCH') {
      saveEntered.resolve();
      await saveRelease.promise;
      return route.fulfill({ status: 503, json: {} });
    }
    if (route.request().method() !== 'GET') return route.continue();
    if (++reads === 1) {
      readEntered.resolve();
      await readRelease.promise;
      return route.fulfill({ status: 503, json: {} });
    }
    await route.continue();
    secondRead.resolve();
  });
  const resume = () => page.evaluate(async () => {
    window.dispatchEvent(new Event('focus'));
    document.dispatchEvent(new Event('visibilitychange'));
    window.dispatchEvent(new Event('pageshow'));
    await new Promise<void>(resolve => requestAnimationFrame(() => resolve()));
  });

  try {
    await page.getByRole('button', { name: 'Save profile' }).click();
    await saveEntered.promise;
    await resume();
    expect(reads).toBe(0);
    saveRelease.resolve();
    await readEntered.promise;
    await resume();
    expect(reads).toBe(1);
    expect((await session.mutate('PUT', archivePath(session.card))).status()).toBe(200);
    readRelease.resolve();
    await secondRead.promise;
    await expect(page.getByRole('heading', { name: 'Archived', exact: true })).toBeVisible();
    await expect(name).toHaveValue('Keep this unsaved profile');
    await expect(appearance).toBeChecked();
    await expect(page.getByText('Unsaved profile changes')).toBeVisible();
    await expect(page.getByRole('link', { name: /View public card/ })).toHaveCount(0);
    expect(reads).toBe(2);
  } finally {
    saveRelease.resolve();
    readRelease.resolve();
  }
});

test('swap consent remains conditional when publication changes after final preflight', async ({ page, session }) => {
  const incoming = await addCard(session, 'Incoming unpublished draft');
  expect((await session.mutate('PUT', archivePath(incoming))).status()).toBe(200);
  await signIn(page, session);
  const card = tile(page, incoming.display_name);
  let swaps = 0;
  await page.route('**/api/v1/cards/swap', async route => {
    swaps++;
    expect(route.request().postDataJSON()).toEqual({ archive_card_id: session.card.id, restore_card_id: incoming.id });
    expect((await session.mutate('PATCH', `/api/v1/cards/${incoming.id}`, { is_published: true })).status()).toBe(200);
    await route.continue();
  });
  await card.getByRole('button', { name: /^Swap/ }).click();
  let dialog = page.getByRole('dialog');
  await dialog.getByRole('radio', { name: /Alex Morgan/ }).check();
  await expect(dialog).toContainText('may become publicly available if it is published when the swap is processed');
  await dialog.getByRole('button', { name: 'Cancel' }).click();
  expect(swaps).toBe(0);
  await card.getByRole('button', { name: /^Swap/ }).click();
  dialog = page.getByRole('dialog');
  await dialog.getByRole('radio', { name: /Alex Morgan/ }).check();
  await dialog.getByRole('button', { name: 'Swap cards' }).click();
  await expect(card.getByRole('link', { name: /^View public card/ })).toBeVisible();
  await expect(tile(page, session.card.display_name).getByText('Archived', { exact: true })).toBeVisible();
  expect(swaps).toBe(1);
});

test('leaving the editor clears queued status work for the previous card', async ({ page, session }) => {
  const nextCard = await addCard(session, 'Different editor card');
  await signIn(page, session);
  await tile(page, session.card.display_name).getByRole('link', { name: /^Edit card/ }).click();
  await expect(page.getByLabel('Display name')).toHaveValue(session.card.display_name);
  const entered = Promise.withResolvers<void>();
  const release = Promise.withResolvers<void>();
  const settled = Promise.withResolvers<void>();
  let previousReads = 0;
  await page.route(`**/api/v1/cards/${session.card.id}`, async route => {
    if (route.request().method() !== 'GET') return route.continue();
    previousReads++;
    entered.resolve();
    await release.promise;
    await route.abort().catch(() => {});
    settled.resolve();
  });
  try {
    await page.evaluate(() => window.dispatchEvent(new Event('focus')));
    await entered.promise;
    await page.evaluate(async () => {
      window.dispatchEvent(new Event('focus'));
      await new Promise<void>(resolve => requestAnimationFrame(() => resolve()));
    });
    await page.goto(`/dashboard/cards/${nextCard.id}/edit`);
    await expect(page.getByLabel('Display name')).toHaveValue(nextCard.display_name);
  } finally {
    release.resolve();
  }
  await settled.promise;
  expect(previousReads).toBe(1);
  await expect(page.getByText('Your card is private until you publish it.')).toBeVisible();
});
