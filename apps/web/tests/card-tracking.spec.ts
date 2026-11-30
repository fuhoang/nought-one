import { test, expect, type Session } from './support/fixtures';

async function totals(session: Session) {
  const response = await session.api.get(`/api/v1/cards/${session.card.id}/analytics`);
  expect(response.status()).toBe(200);
  return (await response.json()).data.totals;
}
async function addLink(session: Session, visible = true) {
  expect((await session.mutate('POST', `/api/v1/cards/${session.card.id}/links`, {
    type: 'website', label: visible ? 'Tracked work' : 'Hidden work', url: 'https://example.com/work', is_visible: visible,
  })).status()).toBe(201);
}

test('visible page counts once, reloads count, and owner cookies are omitted', async ({ page, context, session }) => {
  await context.addCookies((await session.api.storageState()).cookies);
  const events: import('@playwright/test').Request[] = [];
  page.on('request', request => { if (request.url().endsWith('/events') && request.method() === 'POST') events.push(request); });
  await page.goto(`/c/${session.card.slug}`);
  await expect.poll(() => totals(session)).toEqual({ views: 1, link_clicks: 0 });
  await page.evaluate(() => {
    document.dispatchEvent(new Event('visibilitychange'));
    document.dispatchEvent(new Event('visibilitychange'));
  });
  await page.getByRole('button', { name: /Show QR code/ }).click();
  await expect(page.getByRole('dialog')).toBeVisible();
  await page.keyboard.press('Escape');
  expect(await totals(session)).toEqual({ views: 1, link_clicks: 0 });
  expect(events).toHaveLength(1);
  const headers = await events[0].allHeaders();
  expect(headers.cookie).toBeUndefined();
  expect(headers.referer).toBeUndefined();
  expect(headers.origin).toBe('http://localhost:3011');
  expect(events[0].postDataJSON()).toEqual({ event_type: 'view' });
  await page.reload();
  await expect.poll(() => totals(session)).toEqual({ views: 2, link_clicks: 0 });
});

test('hidden documents wait until visible and anonymous tracking creates no cookies', async ({ page, context, session }) => {
  await page.addInitScript(() => Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' }));
  await page.goto(`/c/${session.card.slug}`);
  await expect(page.getByRole('button', { name: /Show QR code/ })).toBeVisible();
  await page.getByRole('button', { name: /Show QR code/ }).click();
  await expect(page.getByRole('dialog')).toBeVisible();
  expect(await totals(session)).toEqual({ views: 0, link_clicks: 0 });
  await page.evaluate(() => {
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'visible' });
    document.dispatchEvent(new Event('visibilitychange'));
  });
  await expect.poll(() => totals(session)).toEqual({ views: 1, link_clicks: 0 });
  expect(await context.cookies()).toEqual([]);
});

test('only Elsewhere activation counts and normal mouse and keyboard navigation work', async ({ page, context, session, isMobile }) => {
  await addLink(session);
  await addLink(session, false);
  await context.route('https://example.com/**', route => route.fulfill({ contentType: 'text/html', body: '<h1>Destination</h1>' }));
  await page.goto(`/c/${session.card.slug}`);
  await expect.poll(() => totals(session)).toEqual({ views: 1, link_clicks: 0 });
  await expect(page.getByRole('link', { name: /Hidden work/ })).toHaveCount(0);
  for (const keyboard of [false, true]) {
    const popup = page.waitForEvent('popup');
    const link = page.getByRole('link', { name: /Tracked work/ });
    if (keyboard) { await link.focus(); await page.keyboard.press('Enter'); }
    else await link.click();
    const destination = await popup;
    await expect(destination).toHaveURL('https://example.com/work');
    await destination.close();
  }
  if (!isMobile) {
    // Headless Chromium does not consistently open a tab on middle-click.
    // Verify its activation is counted; primary/keyboard navigation is checked above.
    const link = page.getByRole('link', { name: /Tracked work/ });
    await expect(link).toHaveAttribute('href', 'https://example.com/work');
    await expect(link).toHaveAttribute('target', '_blank');
    await link.click({ button: 'middle' });
  }
  const clicks = isMobile ? 2 : 3;
  await expect.poll(() => totals(session)).toEqual({ views: 1, link_clicks: clicks });
  const popup = page.waitForEvent('popup');
  await page.getByRole('link', { name: /Website example.com/ }).click();
  await (await popup).close();
  const download = page.waitForEvent('download');
  await page.getByRole('button', { name: 'Save contact', exact: true }).click();
  await download;
  expect(await totals(session)).toEqual({ views: 1, link_clicks: clicks });
});

for (const failure of ['blocked', '429', '500']) {
  test(`tracking ${failure} does not block navigation or show visitor errors`, async ({ page, context, session }) => {
    await addLink(session);
    await context.route('https://example.com/**', route => route.fulfill({ contentType: 'text/html', body: '<h1>Destination</h1>' }));
    const attempts: string[] = [];
    await page.route('**/events', route => {
      attempts.push(route.request().postDataJSON().event_type);
      return failure === 'blocked' ? route.abort() : route.fulfill({ status: Number(failure), body: '{}' });
    });
    await page.goto(`/c/${session.card.slug}`);
    await expect.poll(() => attempts).toEqual(['view']);
    const popup = page.waitForEvent('popup');
    await page.getByRole('link', { name: /Tracked work/ }).click();
    const destination = await popup;
    await expect(destination).toHaveURL('https://example.com/work');
    await destination.close();
    await expect.poll(() => attempts).toEqual(['view', 'link_click']);
    await expect(page.getByRole('heading', { name: session.card.display_name, exact: true })).toBeVisible();
    expect(await totals(session)).toEqual({ views: 0, link_clicks: 0 });
  });
}

test('metadata downloads previews and unavailable pages do not create events', async ({ page, context, session }) => {
  const path = `/c/${session.card.slug}`;
  for (const suffix of ['', '/opengraph-image', '/qr.png', '/contact.vcf']) expect((await page.request.get(path + suffix)).status()).toBe(200);
  expect(await totals(session)).toEqual({ views: 0, link_clicks: 0 });
  await context.addCookies((await session.api.storageState()).cookies);
  await page.goto(`/dashboard/cards/${session.card.id}/edit`);
  await page.getByRole('radio', { name: 'Dark', exact: true }).check();
  await page.getByRole('button', { name: 'Discard appearance changes' }).click();
  expect(await totals(session)).toEqual({ views: 0, link_clicks: 0 });
  expect((await session.mutate('PATCH', `/api/v1/cards/${session.card.id}`, { is_published: false })).status()).toBe(200);
  await page.goto(path);
  await expect(page.getByText('CARD UNAVAILABLE', { exact: true })).toBeVisible();
  expect(await totals(session)).toEqual({ views: 0, link_clicks: 0 });
});

test('stale published page cannot add clicks after unpublishing', async ({ page, context, session }) => {
  await addLink(session);
  await context.route('https://example.com/**', route => route.fulfill({ contentType: 'text/html', body: '<h1>Destination</h1>' }));
  await page.goto(`/c/${session.card.slug}`);
  await expect.poll(() => totals(session)).toEqual({ views: 1, link_clicks: 0 });
  await session.mutate('PATCH', `/api/v1/cards/${session.card.id}`, { is_published: false });
  const rejected = page.waitForResponse(response => response.url().endsWith('/events') && response.request().method() === 'POST');
  const popup = page.waitForEvent('popup');
  await page.getByRole('link', { name: /Tracked work/ }).click();
  await (await popup).close();
  expect((await rejected).status()).toBe(404);
  expect(await totals(session)).toEqual({ views: 1, link_clicks: 0 });
});
