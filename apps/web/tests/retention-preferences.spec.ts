import { randomUUID } from 'node:crypto';
import type { Page, Route } from '@playwright/test';
import { test, expect, seedRetentionCandidates, setFixtureCoverage, setFixtureRetentionTransition, type Session } from './support/fixtures';

const enforced = process.env.ENTITLEMENT_ENFORCEMENT_ENABLED === 'true';
const endpoint = '/api/v1/me/retention-selections';
const settings = '/dashboard/retention';

async function login(page: Page, session: Session) {
  await page.goto('/login');
  await page.getByLabel('Email', { exact: true }).fill(session.email);
  await page.getByLabel('Password', { exact: true }).fill(session.password);
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Your cards.' })).toBeVisible();
}
async function open(page: Page, session: Session) {
  await login(page, session);
  await page.goto(settings);
  await expect(page.getByRole('heading', { name: 'Retention preferences', exact: true })).toBeVisible();
}
async function addCard(session: Session, display_name = 'An unpublished draft') {
  const response = await session.mutate('POST', '/api/v1/cards', { slug: `retention-${randomUUID()}`, display_name, is_published: false, template_key: 'minimal' });
  expect(response.status()).toBe(201);
  return (await response.json()).data as { id: string; slug: string; display_name: string };
}
function pair(slot: number, card_id: string) { return { slot, card_id }; }
function replace(session: Session, expected: ReturnType<typeof pair>[], desired: ReturnType<typeof pair>[]) {
  return session.mutate('PUT', endpoint, { expected_selections: expected, selections: desired });
}
function save(page: Page) { return page.getByRole('button', { name: 'Save preferences', exact: true }); }
function priority(page: Page, slot: number) { return page.getByRole('region', { name: `Priority ${slot}`, exact: true }); }
async function choose(page: Page, slot: number, name: string) {
  await priority(page, slot).getByRole('button', { name: /^(Choose|Replace) priority/ }).click();
  await page.getByRole('button', { name: new RegExp(`^Select ${name} `) }).click();
}
async function saved(session: Session) {
  return (await (await session.api.get(endpoint)).json()).data.selections;
}
async function unlock(page: Page, session: Session) {
  const browser = page.context();
  await page.request.get('http://localhost:8011/sanctum/csrf-cookie');
  const token = (await browser.cookies()).find(cookie => cookie.name === 'XSRF-TOKEN')!.value;
  expect((await page.request.post('http://localhost:8011/logout', { headers: {
    Accept: 'application/json', Origin: 'http://localhost:3011', 'X-XSRF-TOKEN': decodeURIComponent(token),
  } })).ok()).toBe(true);
  await page.evaluate(() => window.dispatchEvent(new Event('focus')));
  await expect(page.getByRole('heading', { name: 'Resume editing.' })).toBeVisible();
  const other = await browser.newPage();
  await login(other, session);
  await expect(page.getByRole('heading', { name: 'Retention preferences', exact: true })).toBeVisible();
  return other;
}
async function observePut(page: Page, action: (route: Route) => Promise<void>) {
  await page.route(`**${endpoint}`, route => route.request().method() === 'PUT' ? action(route) : route.fallback());
}

test('dashboard advance notice is informational, keyboard-accessible and uses fresh dates', async ({ page, session }) => {
  let mode: 'off' | 'scheduled' | 'changed' | 'error' | 'invalid' | 'active' = 'off';
  const start = '2090-02-01T10:00:00.000Z';
  const initialEnd = '2090-03-03T10:00:00.000Z';
  const changedEnd = '2090-03-04T10:00:00.000Z';
  await page.route('**/api/v1/me/entitlements', async route => {
    if (mode === 'error') return route.fulfill({ status: 503, json: {} });
    const response = await route.fetch();
    const { data } = await response.json();
    await route.fulfill({ response, json: { data: {
      ...data,
      enforcement_enabled: false,
      features: { ...data.features, dashboard_transition_notices: mode !== 'off' },
      transition: {
        status: mode === 'active' ? 'active' : 'scheduled',
        notice_starts_at: mode === 'invalid' ? 'invalid' : start,
        expires_at: mode === 'changed' ? changedEnd : initialEnd,
      },
    } } });
  });
  await login(page, session);
  const notice = page.getByRole('region', { name: 'A card-limit transition is scheduled' });
  await expect(page.getByRole('button', { name: 'All' })).toContainText('(1)');
  await expect(notice).toHaveCount(0);

  const writes: string[] = [];
  page.on('request', request => {
    if (!['GET', 'HEAD', 'OPTIONS'].includes(request.method())) writes.push(request.url());
  });
  mode = 'scheduled';
  await page.reload();
  await expect(notice).toContainText('Commercial card limits aren’t being applied right now.');
  await expect(notice.locator('time').nth(0)).toHaveAttribute('datetime', start);
  await expect(notice.locator('time').nth(1)).toHaveAttribute('datetime', initialEnd);
  await expect(notice.locator('time').nth(1)).toContainText('UTC');
  await expect(page.getByRole('link', { name: 'Retention preferences' })).toHaveCount(0);
  const review = notice.getByRole('link', { name: 'Review cards' });
  await review.focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('group', { name: 'Filter cards' })).toBeFocused();
  expect(await notice.evaluate(element => element.scrollWidth <= element.clientWidth)).toBe(true);

  mode = 'changed';
  await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
  await expect(notice.locator('time').nth(1)).toHaveAttribute('datetime', changedEnd);
  mode = 'error';
  await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
  await expect(page.getByRole('button', { name: 'Retry allowance check' })).toBeVisible();
  await expect(notice).toHaveCount(0);
  mode = 'invalid';
  await page.getByRole('button', { name: 'Retry allowance check' }).click();
  await expect(page.getByRole('button', { name: 'All' })).toContainText('(1)');
  await expect(notice).toHaveCount(0);
  mode = 'active';
  const activeRefresh = page.waitForResponse(response => response.url().endsWith('/me/entitlements') && response.ok());
  await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
  await activeRefresh;
  await expect(page.getByRole('button', { name: 'All' })).toContainText('(1)');
  await expect(page.getByRole('heading', { name: 'Review your cards before the transition ends' })).toHaveCount(0);
  expect(writes).toEqual([]);
});

test('active notice follows edit permission and an elapsed notice does not claim application', async ({ page, session }) => {
  let status = 'active';
  let editable = true;
  await page.route('**/api/v1/me/entitlements', async route => {
    const response = await route.fetch();
    const { data } = await response.json();
    await route.fulfill({ response, json: { data: {
      ...data,
      enforcement_enabled: true,
      features: { ...data.features, dashboard_transition_notices: true },
      transition: {
        status,
        notice_starts_at: '2026-02-01T10:00:00.000Z',
        expires_at: status === 'expired' ? '2026-03-03T10:00:00.000Z' : '2090-03-03T10:00:00.000Z',
      },
    } } });
  });
  await page.route(`**${endpoint}`, route => route.fulfill({ json: { data: {
    can_update: editable, max_selections: 2, selections: [],
  } } }));
  await login(page, session);
  const active = page.getByRole('region', { name: 'Review your cards before the transition ends' });
  await expect(active.getByRole('link', { name: 'Retention preferences' })).toBeVisible();
  await expect(active).toContainText('don’t guarantee');

  editable = false;
  const permission = page.waitForResponse(response => response.url().endsWith(endpoint));
  await page.reload();
  await permission;
  await expect(active.getByRole('link', { name: 'Retention preferences' })).toHaveCount(0);
  await expect(active.getByRole('link', { name: 'Review cards' })).toBeVisible();

  status = 'expired';
  await page.reload();
  const expired = page.getByRole('region', { name: 'The card-limit transition window has ended' });
  await expect(expired).toContainText('doesn’t tell you whether any cards changed');
  await expect(expired.getByRole('link', { name: 'Retention preferences' })).toHaveCount(0);
});

for (const scenario of ['scheduled start', 'active expiry', 'flag off'] as const) {
  test(`dashboard boundary clock skew: ${scenario}`, async ({ page, session }) => {
    const expiryCase = scenario === 'active expiry';
    const enabled = scenario !== 'flag off';
    const browserStart = Date.parse('2030-01-02T12:00:00Z');
    const boundary = browserStart + 60_000;
    const skew = 20_000;
    let serverNow = browserStart - skew;
    let entitlementReads = 0;
    const initialHeading = expiryCase ? 'Review your cards before the transition ends' : 'A card-limit transition is scheduled';
    const nextHeading = expiryCase ? 'The card-limit transition window has ended' : 'Review your cards before the transition ends';
    const start = new Date(expiryCase ? boundary - 86_400_000 : boundary).toISOString();
    const end = new Date(expiryCase ? boundary : boundary + 86_400_000).toISOString();

    await page.route('**/api/v1/me/entitlements', async route => {
      entitlementReads++;
      const response = await route.fetch();
      const { data } = await response.json();
      const status = serverNow < boundary ? (expiryCase ? 'active' : 'scheduled') : (expiryCase ? 'expired' : 'active');
      await route.fulfill({ response, json: { data: {
        ...data,
        enforcement_enabled: true,
        features: { ...data.features, dashboard_transition_notices: enabled },
        transition: { status, notice_starts_at: start, expires_at: end },
      } } });
    });
    await page.route(`**${endpoint}`, route => route.fulfill({ json: { data: {
      can_update: expiryCase ? serverNow < boundary : serverNow >= boundary,
      max_selections: 2, selections: [],
    } } }));
    await page.clock.install({ time: browserStart - 60_000 });
    await login(page, session);
    const initialNotice = page.getByRole('region', { name: initialHeading });
    const retention = page.getByRole('link', { name: 'Retention preferences' });
    if (!enabled) {
      await expect(page.getByText(/Transition scheduled/)).toBeVisible();
      await expect(initialNotice).toHaveCount(0);
      await page.clock.pauseAt(browserStart);
      await page.clock.runFor(100_000);
      expect(entitlementReads).toBe(1);
      return;
    }

    await expect(initialNotice).toBeVisible();
    await expect(retention).toHaveCount(expiryCase ? 1 : 0);
    // Let initial entitlement and permission reads render before freezing browser timers.
    await page.clock.pauseAt(browserStart);
    const earlyRefresh = page.waitForResponse(response => response.url().endsWith('/me/entitlements'));
    serverNow = boundary - skew;
    await page.clock.runFor(60_000);
    await earlyRefresh;
    await expect(initialNotice).toBeVisible();
    await expect(retention).toHaveCount(expiryCase ? 1 : 0);
    expect(entitlementReads).toBe(2);

    serverNow = boundary + 9_999;
    await page.clock.runFor(29_999);
    expect(entitlementReads).toBe(2);

    const authoritativeRefresh = page.waitForResponse(response => response.url().endsWith('/me/entitlements'));
    serverNow++;
    await page.clock.runFor(1);
    await authoritativeRefresh;
    await expect(page.getByRole('region', { name: nextHeading })).toBeVisible();
    await expect(initialNotice).toHaveCount(0);
    await expect(retention).toHaveCount(expiryCase ? 0 : 1);
    expect(entitlementReads).toBe(3);
  });
}

test('RT-01: enforcement off hides retention entry and keeps archive actions', async ({ page, session }) => {
  test.skip(enforced, 'Requires normal enforcement-disabled configuration.');
  let writes = 0;
  await observePut(page, async route => { writes++; await route.abort(); });
  await login(page, session);
  await expect(page.getByRole('link', { name: 'Retention preferences' })).toHaveCount(0);
  await page.getByRole('button', { name: /^Archive / }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Archive card' }).click();
  await expect(page.getByText('Card archived.', { exact: true })).toBeVisible();
  await page.goto(settings);
  await expect(page.getByRole('heading', { name: 'Retention preferences unavailable' })).toBeVisible();
  await expect(save(page)).toHaveCount(0);
  await expect(page.getByRole('link', { name: 'Back to cards' })).toBeVisible();
  expect(writes).toBe(0);
});

test.describe('enforcement-enabled retention', () => {
  test.skip(!enforced, 'Requires disposable local enforcement-enabled configuration.');

  test('RT-02: dashboard entry follows permission or saved choices, not plan alone', async ({ page, session }) => {
    await login(page, session);
    await expect(page.getByRole('link', { name: 'Retention preferences' })).toHaveCount(0);
    setFixtureCoverage(session.card, 'pro');
    await page.reload();
    await expect(page.getByRole('link', { name: 'Retention preferences' })).toBeVisible();
    expect((await replace(session, [], [pair(2, session.card.id)])).ok()).toBe(true);
    setFixtureCoverage(session.card, 'expired');
    await page.reload();
    await page.getByRole('link', { name: 'Retention preferences' }).click();
    await expect(priority(page, 2)).toContainText(session.card.display_name);
    await expect(page.getByText('retention updates aren’t available right now', { exact: false })).toBeVisible();
    await expect(save(page)).toHaveCount(0);
  });

  test('RT-03: independent transition permits editing on effective Free', async ({ page, session }) => {
    setFixtureRetentionTransition(session.card);
    await open(page, session);
    await expect(page.getByText(/Free plan/)).toBeVisible();
    await expect(page.getByText(/Transition active.*UTC/)).toBeVisible();
    await choose(page, 2, session.card.display_name);
    await save(page).click();
    await expect(page.getByText('Retention preferences saved.')).toBeVisible();
    expect(await saved(session)).toMatchObject([pair(2, session.card.id)]);
  });

  for (const pro of [false, true]) {
    test(`RT-04: expiry refresh preserves the draft and ${pro ? 'keeps Pro eligible' : 'revokes Free permission'}`, async ({ page, session }) => {
      setFixtureCoverage(session.card, pro ? 'pro' : 'transition');
      const expiry = new Date(Date.now() + 120_000).toISOString();
      let crossed = false;
      await page.route('**/api/v1/me/entitlements', async route => {
        const response = await route.fetch();
        const json = await response.json();
        if (!crossed) json.data.transition = { status: 'active', expires_at: expiry };
        else if (pro) json.data.transition = { status: 'expired', expires_at: expiry };
        await route.fulfill({ response, json });
      });
      await page.clock.install();
      await open(page, session);
      await choose(page, 1, session.card.display_name);
      if (!pro) setFixtureCoverage(session.card, 'expired');
      crossed = true;
      await page.clock.fastForward(125_000);
      await expect(priority(page, 1)).toContainText(session.card.display_name);
      if (pro) {
        await expect(page.getByText(/Transition expired/)).toBeVisible();
        await expect(save(page)).toBeEnabled();
      }
      else await expect(save(page)).toHaveCount(0);
    });
  }

  test('RT-05/06: slot gaps, explicit payload, archived pair, discard and clearing', async ({ page, session }) => {
    setFixtureCoverage(session.card, 'pro');
    const draft = await addCard(session);
    await open(page, session);
    await choose(page, 2, draft.display_name);
    await expect(priority(page, 1)).toContainText('No preference selected');
    await priority(page, 1).getByRole('button', { name: 'Choose priority 1' }).click();
    await expect(page.getByRole('button', { name: /Select An unpublished draft/ })).toBeDisabled();
    await page.getByRole('button', { name: 'Close card selection' }).click();
    const request = page.waitForRequest(req => req.method() === 'PUT' && req.url().endsWith(endpoint));
    await save(page).click();
    expect((await request).postDataJSON()).toEqual({ expected_selections: [], selections: [pair(2, draft.id)] });
    await expect(page.getByText('Retention preferences saved.')).toBeVisible();
    expect((await session.mutate('PUT', `/api/v1/cards/${draft.id}/archive`)).ok()).toBe(true);
    await page.evaluate(() => window.dispatchEvent(new Event('focus')));
    await expect(priority(page, 2)).toContainText('Ineligible while archived');
    await choose(page, 1, session.card.display_name);
    await save(page).click();
    await expect(priority(page, 1).getByText(/Saved choice/)).toBeVisible();
    expect(await saved(session)).toMatchObject([pair(1, session.card.id), { ...pair(2, draft.id), eligible: false }]);
    await page.getByRole('button', { name: 'Clear both preferences' }).click();
    await page.getByRole('button', { name: 'Discard changes' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Discard draft' }).click();
    await expect(priority(page, 2)).toContainText(draft.display_name);
    await page.getByRole('button', { name: 'Clear both preferences' }).click();
    await save(page).click();
    await expect(page.getByText('Retention preferences saved.')).toBeVisible();
    expect(await saved(session)).toEqual([]);
    expect((await (await session.api.get(`/api/v1/cards/${draft.id}`)).json()).data.effective_archived).toBe(true);
  });

  test('RT-07/18: paginated drafts and long duplicate names keep UUID identity', async ({ page, session }) => {
    setFixtureRetentionTransition(session.card);
    seedRetentionCandidates(session.card);
    await open(page, session);
    await priority(page, 1).getByRole('button', { name: 'Choose priority 1' }).click();
    await expect(page.getByText('Page 1 of 2')).toBeVisible();
    await page.getByRole('button', { name: 'Next page' }).click();
    await expect(page.getByText('Page 2 of 2')).toBeVisible();
    const names = await page.getByRole('button', { name: /^Select Long duplicate/ }).evaluateAll(buttons => buttons.map(button => button.getAttribute('aria-label')));
    expect(new Set(names).size).toBe(2);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await page.getByRole('button', { name: /^Select Long duplicate/ }).first().click();
    await expect(priority(page, 1)).toContainText('Draft or unpublished');
    await choose(page, 2, 'Retention draft 16');
    await save(page).click();
    await expect(page.getByText('Retention preferences saved.')).toBeVisible();
    expect(await saved(session)).toHaveLength(2);
  });

  test('RT-08: supplementary failures preserve the saved slot until an authoritative change', async ({ page, session }) => {
    setFixtureCoverage(session.card, 'pro');
    expect((await replace(session, [], [pair(2, session.card.id)])).ok()).toBe(true);
    const path = `**/api/v1/cards/${session.card.id}`;
    await page.route(path, route => route.abort());
    await open(page, session);
    await expect(priority(page, 2)).toContainText('Card details unavailable');
    await page.unroute(path);
    await page.route(path, route => route.fulfill({ status: 404, json: {} }));
    await priority(page, 2).getByRole('button', { name: /Retry priority 2/ }).click();
    await expect(priority(page, 2)).toContainText('Card unavailable');
    expect(await saved(session)).toMatchObject([pair(2, session.card.id)]);
    expect((await replace(session, [pair(2, session.card.id)], [])).ok()).toBe(true);
    await page.evaluate(() => window.dispatchEvent(new Event('focus')));
    await expect(priority(page, 2)).toContainText('No preference selected');
  });

  test('RT-09: dirty background refresh and 409 both require review and a separate save', async ({ page, session }) => {
    setFixtureCoverage(session.card, 'pro');
    const other = await addCard(session, 'Another card');
    await open(page, session);
    await choose(page, 1, session.card.display_name);
    let puts = 0;
    await observePut(page, async route => { puts++; await route.fallback(); });
    expect((await replace(session, [], [pair(2, other.id)])).ok()).toBe(true);
    await page.evaluate(() => window.dispatchEvent(new Event('focus')));
    const review = page.getByRole('region', { name: 'Review changed preferences' });
    await expect(review).toBeVisible();
    await expect(review).toContainText('Another card');
    await expect(review.getByRole('heading')).toBeFocused();
    await expect(priority(page, 1)).toContainText(session.card.display_name);
    await expect(save(page)).toBeDisabled();
    await review.getByRole('button', { name: 'Review and keep my draft' }).click();
    await expect(save(page)).toBeEnabled();
    expect(puts).toBe(0);
    await observePut(page, async route => {
      if (puts === 0) expect((await replace(session, [pair(2, other.id)], [])).ok()).toBe(true);
      await route.fallback();
    });
    await save(page).click();
    await expect(review).toBeVisible();
    await expect(review).toContainText('Priority 2: Empty');
    await review.getByRole('button', { name: 'Review and keep my draft' }).click();
    expect(puts).toBe(1);
    await save(page).click();
    await expect(page.getByText('Retention preferences saved.')).toBeVisible();
    expect(await saved(session)).toMatchObject([pair(1, session.card.id)]);
  });

  test('RT-10: stale eligibility rejects a choice and keeps the draft for correction', async ({ page, session }) => {
    setFixtureCoverage(session.card, 'pro');
    await open(page, session);
    await choose(page, 1, session.card.display_name);
    await observePut(page, async route => {
      expect((await session.mutate('PUT', `/api/v1/cards/${session.card.id}/archive`)).ok()).toBe(true);
      await route.fallback();
    });
    await save(page).click();
    await expect(page.getByRole('alert').filter({ hasText: 'Some choices are no longer eligible' })).toBeVisible();
    await expect(priority(page, 1)).toContainText(session.card.display_name);
    await expect(save(page)).toBeDisabled();
    expect(await saved(session)).toEqual([]);
  });

  for (const outcome of ['committed', 'unchanged', 'conflict', 'unconfirmed'] as const) {
    test(`RT-11: a lost response with ${outcome} server state is never replayed`, async ({ page, session }) => {
      setFixtureCoverage(session.card, 'pro');
      const other = await addCard(session, 'Server choice');
      await open(page, session);
      await choose(page, 1, session.card.display_name);
      let puts = 0;
      let failed = false;
      await page.route(`**${endpoint}`, async route => {
        if (route.request().method() === 'PUT') {
          puts++;
          if (outcome === 'committed') {
            const response = await route.fetch();
            expect(response.ok()).toBe(true);
          }
          if (outcome === 'conflict') expect((await replace(session, [], [pair(2, other.id)])).ok()).toBe(true);
          failed = true;
          await route.abort();
        } else if (failed && outcome === 'unconfirmed') await route.abort();
        else await route.fallback();
      });
      await save(page).click();
      if (outcome === 'committed') await expect(page.getByText('Your current saved preferences match the choices you submitted.')).toBeVisible();
      if (outcome === 'unchanged') {
        await expect(page.getByText(/Your saved preferences are unchanged/)).toBeVisible();
        await expect(save(page)).toBeEnabled();
      }
      if (outcome === 'conflict') await expect(page.getByRole('heading', { name: 'Review changed preferences' })).toBeVisible();
      if (outcome === 'unconfirmed') await expect(page.getByText(/The save outcome is still unconfirmed/)).toBeVisible();
      expect(puts).toBe(1);
      await expect(priority(page, 1)).toContainText(session.card.display_name);
    });
  }

  test('RT-12: confirmed success survives a failed entitlement refresh', async ({ page, session }) => {
    setFixtureCoverage(session.card, 'pro');
    await open(page, session);
    await choose(page, 1, session.card.display_name);
    let committed = false;
    await page.route('**/api/v1/me/entitlements', route => committed ? route.abort() : route.fallback());
    await observePut(page, async route => {
      const response = await route.fetch();
      expect(response.ok()).toBe(true);
      committed = true;
      await route.fulfill({ response });
    });
    await save(page).click();
    await expect(page.getByText('Retention preferences saved.')).toBeVisible();
    await expect(page.getByText(/Couldn’t refresh retention information/)).toBeVisible();
    await expect(save(page)).toBeDisabled();
    expect(await saved(session)).toMatchObject([pair(1, session.card.id)]);
  });

  test('RT-13/15: same-owner recovery preserves draft and ignores delayed unauthorized write', async ({ page, session }) => {
    setFixtureCoverage(session.card, 'pro');
    await open(page, session);
    await choose(page, 2, session.card.display_name);
    const entered = Promise.withResolvers<void>();
    const release = Promise.withResolvers<void>();
    let puts = 0;
    await observePut(page, async route => {
      if (++puts !== 1) return route.fallback();
      entered.resolve();
      await release.promise;
      await route.fulfill({ status: 401, json: {} }).catch(() => {});
    });
    await save(page).click();
    await entered.promise;
    let signin: Page | undefined;
    try {
      signin = await unlock(page, session);
      await expect(priority(page, 2)).toContainText(session.card.display_name);
      await page.bringToFront();
      await expect(page.getByText(/Your saved preferences are unchanged/)).toBeVisible();
      const late = page.waitForResponse(response => response.url().endsWith(endpoint) && response.request().method() === 'PUT' && response.status() === 401);
      release.resolve();
      await (await late).finished();
      await expect(save(page)).toBeEnabled();
      await expect(page.getByRole('heading', { name: 'Resume editing.' })).toHaveCount(0);
      await save(page).click();
      await expect(page.getByText('Retention preferences saved.')).toBeVisible();
      expect(await saved(session)).toMatchObject([pair(2, session.card.id)]);
    } finally {
      release.resolve();
      await signin?.close();
    }
  });

  for (const retry of [false, true]) {
    test(`RT-16: refresh revokes permission while ${retry ? 'retry' : 'initial'} CSRF is pending`, async ({ page, session }) => {
      setFixtureRetentionTransition(session.card);
      await open(page, session);
      await choose(page, 1, session.card.display_name);
      const entered = Promise.withResolvers<void>();
      const release = Promise.withResolvers<void>();
      let csrf = 0;
      let puts = 0;
      await observePut(page, async route => { puts++; await route.fulfill({ status: 419, json: {} }); });
      await page.route('**/sanctum/csrf-cookie', async route => {
        if (++csrf !== (retry ? 2 : 1)) return route.fallback();
        entered.resolve();
        await release.promise;
        await route.fallback();
      });
      await save(page).click();
      await entered.promise;
      try {
        setFixtureCoverage(session.card, 'expired');
        await page.evaluate(() => window.dispatchEvent(new Event('focus')));
        await expect(page.getByText(/retention updates aren’t available/)).toBeVisible();
      } finally {
        release.resolve();
      }
      await expect(page.getByText(/Permission changed before the request could be sent/)).toBeVisible();
      expect(puts).toBe(retry ? 1 : 0);
      await expect(priority(page, 1)).toContainText(session.card.display_name);
      expect(await saved(session)).toEqual([]);
    });
  }

  test('RT-17: keyboard choice and discard protection for document navigation', async ({ page, session }) => {
    setFixtureCoverage(session.card, 'pro');
    await open(page, session);
    const trigger = priority(page, 1).getByRole('button', { name: 'Choose priority 1' });
    await trigger.focus();
    await page.keyboard.press('Enter');
    await expect(page.getByRole('heading', { name: 'Choose for priority 1' })).toBeFocused();
    const candidate = page.getByRole('button', { name: /^Select Alex Morgan/ });
    await expect(candidate).toBeEnabled();
    await page.keyboard.press('Tab');
    await expect(candidate).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(priority(page, 1)).toContainText(session.card.display_name);
    await page.getByRole('link', { name: 'Back to cards' }).click();
    await expect(page.getByRole('dialog')).toBeVisible();
    await page.getByRole('dialog').getByRole('button', { name: 'Cancel' }).click();
    await expect(page.getByText('Unsaved preferences')).toBeVisible();
    await page.getByRole('link', { name: 'Back to cards' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Leave page' }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
    expect(await saved(session)).toEqual([]);
  });
});

test.describe('retention refresh and lifecycle boundaries', () => {
  test.skip(!enforced, 'Requires disposable local enforcement-enabled configuration.');

  test('RT-10/18: correct a stale candidate page and expose its empty state', async ({ page, session }) => {
    setFixtureRetentionTransition(session.card);
    seedRetentionCandidates(session.card);
    await open(page, session);
    await priority(page, 1).getByRole('button', { name: 'Choose priority 1' }).click();
    await expect(page.getByText('Page 1 of 2')).toBeVisible();
    await page.route('**/api/v1/cards?*', async route => {
      const query = new URL(route.request().url()).searchParams;
      if (query.get('archive_state') !== 'active') return route.fallback();
      const current_page = Number(query.get('page'));
      await route.fulfill({ json: { data: [], meta: { current_page, last_page: 1, total: 0 } } });
    });
    const corrected = page.waitForResponse(response => response.url().endsWith('cards?page=1&archive_state=active'));
    await page.getByRole('button', { name: 'Next page' }).click();
    await corrected;
    await expect(page.getByText('No active cards are available to select.')).toBeVisible();
    await expect(priority(page, 1)).toContainText('No preference selected');
  });

  test('RT-14: different owner replaces private draft and ignores the previous write response', async ({ page, session }) => {
    setFixtureCoverage(session.card, 'pro');
    await open(page, session);
    await choose(page, 2, session.card.display_name);
    const entered = Promise.withResolvers<void>();
    const release = Promise.withResolvers<void>();
    await observePut(page, async route => {
      entered.resolve();
      await release.promise;
      await route.fulfill({ json: { data: { can_update: true, max_selections: 2, selections: [{ ...pair(2, session.card.id), eligible: true }] } } }).catch(() => {});
    });
    await save(page).click();
    await entered.promise;
    await page.request.get('http://localhost:8011/sanctum/csrf-cookie');
    const token = (await page.context().cookies()).find(cookie => cookie.name === 'XSRF-TOKEN')!.value;
    expect((await page.request.post('http://localhost:8011/logout', { headers: {
      Accept: 'application/json', Origin: 'http://localhost:3011', 'X-XSRF-TOKEN': decodeURIComponent(token),
    } })).ok()).toBe(true);
    const other = await page.context().newPage();
    try {
      await other.goto('/register');
      await other.getByLabel('Name', { exact: true }).fill('Replacement owner');
      await other.getByLabel('Email', { exact: true }).fill(`${randomUUID()}@example.com`);
      await other.getByLabel('Password', { exact: true }).fill('Replacement123!');
      await other.getByLabel('Confirm password', { exact: true }).fill('Replacement123!');
      await other.getByRole('button', { name: 'Create account', exact: true }).click();
      await expect(other).toHaveURL(/\/dashboard$/);
      await expect(priority(page, 2)).toContainText('No preference selected');
      const obsolete = page.waitForResponse(response => response.url().endsWith(endpoint) && response.request().method() === 'PUT');
      release.resolve();
      await (await obsolete).finished();
      await expect(page.getByText(/retention updates aren’t available/)).toBeVisible();
      await expect(priority(page, 2)).toContainText('No preference selected');
      await expect(page.getByText('Retention preferences saved.')).toHaveCount(0);
    } finally {
      release.resolve();
      await other.close();
    }
  });

  test('RT-16: permission revoked after dispatch does not turn confirmed success into failure', async ({ page, session }) => {
    setFixtureRetentionTransition(session.card);
    await open(page, session);
    await choose(page, 1, session.card.display_name);
    const committed = Promise.withResolvers<void>();
    const release = Promise.withResolvers<void>();
    await observePut(page, async route => {
      const response = await route.fetch();
      expect(response.ok()).toBe(true);
      committed.resolve();
      await release.promise;
      await route.fulfill({ response });
    });
    await save(page).click();
    await committed.promise;
    try {
      setFixtureCoverage(session.card, 'expired');
      await page.evaluate(() => window.dispatchEvent(new Event('focus')));
      await expect(page.getByText(/retention updates aren’t available/)).toBeVisible();
    } finally {
      release.resolve();
    }
    await expect(page.getByText('Retention preferences saved.')).toBeVisible();
    await expect(priority(page, 1)).toContainText(session.card.display_name);
    await expect(save(page)).toHaveCount(0);
  });

  test('RT-17: same-document route change ignores an obsolete retention response', async ({ page, session }) => {
    setFixtureCoverage(session.card, 'pro');
    await open(page, session);
    await choose(page, 1, session.card.display_name);
    const entered = Promise.withResolvers<void>();
    const release = Promise.withResolvers<void>();
    await observePut(page, async route => {
      entered.resolve();
      await release.promise;
      await route.fulfill({ status: 401, json: {} }).catch(() => {});
    });
    await save(page).click();
    await entered.promise;
    try {
      await page.evaluate(() => {
        const app = window as Window & { next?: { router: { push: (path: string) => void } }; retentionDocumentMarker?: string };
        if (!app.next?.router) throw new Error('Next client router is unavailable');
        app.retentionDocumentMarker = 'same document';
        app.next.router.push('/dashboard');
      });
      await expect(page.getByRole('heading', { name: 'Your cards.' })).toBeVisible();
      expect(await page.evaluate(() => (window as Window & { retentionDocumentMarker?: string }).retentionDocumentMarker)).toBe('same document');
      const late = page.waitForResponse(response => response.url().endsWith(endpoint) && response.request().method() === 'PUT');
      release.resolve();
      await (await late).finished();
      await expect(page.getByRole('heading', { name: 'Your cards.' })).toBeVisible();
      await expect(page.getByRole('heading', { name: 'Resume editing.' })).toHaveCount(0);
    } finally { release.resolve(); }
  });

  test('scheduled transition shows UTC expiry without an invented start or retention preview', async ({ page, session }) => {
    setFixtureCoverage(session.card, 'pro');
    await page.route('**/api/v1/me/entitlements', async route => {
      const response = await route.fetch();
      const json = await response.json();
      json.data.transition = { status: 'scheduled', expires_at: '2035-01-02T11:00:00Z' };
      await route.fulfill({ response, json });
    });
    await open(page, session);
    await expect(page.getByText(/Transition scheduled.*Ends.*UTC/)).toBeVisible();
    await expect(page.getByText(/Transition starts/)).toHaveCount(0);
    await page.getByText('How cards are retained', { exact: true }).click();
    await expect(page.getByText(/A preference does not guarantee public availability/)).toBeVisible();
  });

  test('invalid retention response is not an empty state or a confirmed save', async ({ page, session }) => {
    setFixtureCoverage(session.card, 'pro');
    await open(page, session);
    await choose(page, 1, session.card.display_name);
    let puts = 0;
    await observePut(page, async route => {
      puts++;
      await route.fulfill({ json: { data: { can_update: true, max_selections: 2, selections: { } } } });
    });
    await save(page).click();
    await expect(page.getByText(/Your saved preferences are unchanged/)).toBeVisible();
    await expect(page.getByText('Retention preferences saved.')).toHaveCount(0);
    await expect(priority(page, 1)).toContainText(session.card.display_name);
    expect(puts).toBe(1);
  });
});

test.describe('retention read and mutation ownership', () => {
  test.skip(!enforced, 'Requires disposable local enforcement-enabled configuration.');

  test('an older GET cannot undo a confirmed PUT', async ({ page, session }) => {
    setFixtureCoverage(session.card, 'pro');
    await open(page, session);
    await choose(page, 1, session.card.display_name);
    const putHeld = Promise.withResolvers<void>();
    const releasePut = Promise.withResolvers<void>();
    const getHeld = Promise.withResolvers<void>();
    const releaseGet = Promise.withResolvers<void>();
    let holdRead = false;
    await page.route(`**${endpoint}`, async route => {
      if (route.request().method() !== 'GET' || !holdRead) return route.fallback();
      holdRead = false;
      const response = await route.fetch();
      getHeld.resolve();
      await releaseGet.promise;
      await route.fulfill({ response }).catch(() => {});
    });
    await observePut(page, async route => {
      putHeld.resolve();
      await releasePut.promise;
      await route.fallback();
    });
    await save(page).click();
    await putHeld.promise;
    try {
      holdRead = true;
      await page.evaluate(() => window.dispatchEvent(new Event('focus')));
      await getHeld.promise;
      releasePut.resolve();
      await expect(page.getByText('Retention preferences saved.')).toBeVisible();
      releaseGet.resolve();
      await expect(priority(page, 1).getByText('Saved choice', { exact: false })).toBeVisible();
      await expect(page.getByText('Unsaved preferences')).toHaveCount(0);
      expect(await saved(session)).toMatchObject([pair(1, session.card.id)]);
    } finally {
      releaseGet.resolve();
      releasePut.resolve();
    }
  });

  for (const status of [200, 422]) {
    test(`RT-15: stale ${status} cannot alter a recovered draft while a newer PUT is busy`, async ({ page, session }) => {
      setFixtureCoverage(session.card, 'pro');
      await open(page, session);
      await choose(page, 1, session.card.display_name);
      const oldEntered = Promise.withResolvers<void>();
      const oldRelease = Promise.withResolvers<void>();
      const newEntered = Promise.withResolvers<void>();
      const newRelease = Promise.withResolvers<void>();
      let puts = 0;
      await observePut(page, async route => {
        if (++puts === 1) {
          oldEntered.resolve();
          await oldRelease.promise;
          await route.fulfill({ status, json: status === 200
            ? { data: { can_update: true, max_selections: 2, selections: [] } }
            : { errors: { selections: ['Obsolete validation feedback'] } } }).catch(() => {});
        } else {
          newEntered.resolve();
          await newRelease.promise;
          await route.fallback();
        }
      });
      await save(page).click();
      await oldEntered.promise;
      let signin: Page | undefined;
      try {
        signin = await unlock(page, session);
        await page.bringToFront();
        await expect(save(page)).toBeEnabled();
        await save(page).click();
        await newEntered.promise;
        const late = page.waitForResponse(response => response.url().endsWith(endpoint) && response.request().method() === 'PUT' && response.status() === status);
        oldRelease.resolve();
        await (await late).finished();
        await page.evaluate(() => new Promise<void>(resolve => requestAnimationFrame(() => requestAnimationFrame(() => resolve()))));
        await expect(page.getByRole('button', { name: 'Saving…' })).toBeDisabled();
        await expect(priority(page, 1)).toContainText(session.card.display_name);
        await expect(page.getByRole('alert').filter({ hasText: /obsolete|no longer eligible/i })).toHaveCount(0);
        newRelease.resolve();
        await expect(page.getByText('Retention preferences saved.')).toBeVisible();
        expect(puts).toBe(2);
      } finally {
        oldRelease.resolve();
        newRelease.resolve();
        await signin?.close();
      }
    });
  }
});

test.describe('Slice 5C correction round 1', () => {
  test.skip(!enforced, 'Requires disposable local enforcement-enabled configuration.');

  test('B-S5-01: failed replacement read suspends saving until an explicit retry', async ({ page, session }) => {
    setFixtureCoverage(session.card, 'pro');
    let fail = false;
    let puts = 0;
    await page.route('**/api/v1/me/entitlements', route => fail ? route.abort() : route.fallback());
    await observePut(page, route => { puts++; return route.fallback(); });
    await open(page, session);
    await choose(page, 1, session.card.display_name);
    fail = true;
    await page.evaluate(() => window.dispatchEvent(new Event('focus')));
    await expect(page.getByText(/Saving is paused until you refresh/)).toBeVisible();
    await expect(save(page)).toBeDisabled();
    expect(puts).toBe(0);
    fail = false;
    await page.getByRole('button', { name: 'Refresh information' }).click();
    await expect(save(page)).toBeEnabled();
    expect(puts).toBe(0);
    await save(page).click();
    await expect.poll(() => puts).toBe(1);
  });

  for (const event of ['focus', 'expiry'] as const) {
    test(`B-S5-01: ${event} supersedes permission read while details are held`, async ({ page, session }) => {
      setFixtureCoverage(session.card, 'transition');
      const expiry = new Date(Date.now() + 120_000).toISOString();
      await page.clock.install();
      let revoked = false;
      let holdNext = false;
      let puts = 0;
      const entered = Promise.withResolvers<void>();
      const release = Promise.withResolvers<void>();
      await page.route('**/api/v1/me/entitlements', async route => {
        const response = await route.fetch();
        const json = await response.json();
        if (!revoked) json.data.transition = { status: 'active', expires_at: expiry };
        await route.fulfill({ response, json });
      });
      await page.route(`**/api/v1/cards/${session.card.id}`, async route => {
        if (!holdNext) return route.fallback();
        holdNext = false;
        const response = await route.fetch();
        entered.resolve();
        await release.promise;
        await route.fulfill({ response }).catch(() => {});
      });
      await observePut(page, async route => {
        puts++;
        await route.fulfill({ status: 403, json: { code: 'retention_selection_unavailable' } });
      });
      await open(page, session);
      await choose(page, 1, session.card.display_name);
      holdNext = true;
      await save(page).click();
      await entered.promise;
      try {
        setFixtureCoverage(session.card, 'expired');
        revoked = true;
        if (event === 'focus') await page.evaluate(async () => {
          window.dispatchEvent(new Event('focus'));
          await new Promise<void>(resolve => requestAnimationFrame(() => resolve()));
        });
        else await page.clock.fastForward(125_000);
      } finally { release.resolve(); }
      await expect(page.getByText(/retention updates aren’t available/)).toBeVisible();
      expect(puts).toBe(0);
      await expect(priority(page, 1)).toContainText(session.card.display_name);
    });
  }

  for (const mode of ['free-empty', 'free-saved', 'pro'] as const) {
    test(`B-S5-02: mounted dashboard refreshes retention entry at expiry (${mode})`, async ({ page, session }) => {
      setFixtureCoverage(session.card, mode === 'pro' ? 'pro' : 'transition');
      if (mode === 'free-saved') expect((await replace(session, [], [pair(2, session.card.id)])).ok()).toBe(true);
      const expiry = new Date(Date.now() + 120_000).toISOString();
      let crossed = false;
      await page.route('**/api/v1/me/entitlements', async route => {
        const response = await route.fetch();
        const json = await response.json();
        json.data.transition = { status: crossed ? 'expired' : 'active', expires_at: expiry };
        await route.fulfill({ response, json });
      });
      await page.clock.install();
      await login(page, session);
      const entry = page.getByRole('link', { name: 'Retention preferences' });
      await expect(entry).toBeVisible();
      if (mode !== 'pro') setFixtureCoverage(session.card, 'expired');
      crossed = true;
      await page.clock.fastForward(125_000);
      await expect(page.getByText(/Transition expired/)).toBeVisible();
      if (mode === 'free-empty') await expect(entry).toHaveCount(0);
      else {
        await expect(entry).toBeVisible();
        await entry.click();
        if (mode === 'free-saved') {
          await expect(priority(page, 2)).toContainText(session.card.display_name);
          await expect(page.getByText(/updates aren’t available/)).toBeVisible();
        } else await expect(priority(page, 1).getByRole('button', { name: /Choose/ })).toBeEnabled();
      }
    });
  }

  test('B-S5-02: dashboard resume rejects an older response and retries a failed check', async ({ page, session }) => {
    setFixtureCoverage(session.card, 'expired');
    const entered = Promise.withResolvers<void>();
    const release = Promise.withResolvers<void>();
    const finished = Promise.withResolvers<void>();
    let phase: 'hold' | 'fail' | 'ready' = 'hold';
    await page.route('**/api/v1/me/retention-selections', async route => {
      if (phase === 'fail') return route.abort();
      if (phase === 'ready') return route.fallback();
      const response = await route.fetch();
      entered.resolve();
      await release.promise;
      await route.fulfill({ response }).catch(() => {});
      finished.resolve();
    });
    await login(page, session);
    await entered.promise;
    try {
      await page.evaluate(() => { document.documentElement.dataset.retentionResume = 'same-document'; });
      setFixtureCoverage(session.card, 'pro');
      phase = 'fail';
      await page.evaluate(() => window.dispatchEvent(new Event('pageshow')));
      const retry = page.getByRole('button', { name: 'Retry retention check' });
      await expect(retry).toBeVisible();
      phase = 'ready';
      await retry.click();
      await expect(page.getByRole('link', { name: 'Retention preferences' })).toBeVisible();
    } finally { release.resolve(); }
    await finished.promise;
    await expect(page.locator('html')).toHaveAttribute('data-retention-resume', 'same-document');
    await expect(page.getByRole('link', { name: 'Retention preferences' })).toBeVisible();
  });

  test('NB-S5-01: dashboard schedules actual expiry after an early capped wake-up', async ({ page, session }) => {
    setFixtureCoverage(session.card, 'transition');
    const duration = 2_147_483_647 + 120_000;
    const expiry = new Date(Date.now() + duration).toISOString();
    let crossed = false;
    await page.route('**/api/v1/me/entitlements', async route => {
      const response = await route.fetch();
      const json = await response.json();
      json.data.transition = { status: crossed ? 'expired' : 'active', expires_at: expiry };
      await route.fulfill({ response, json });
    });
    await page.clock.install();
    await login(page, session);
    await expect(page.getByText(/Transition active/)).toBeVisible();
    await page.clock.fastForward(2_147_483_647);
    await expect(page.getByText(/Transition active/)).toBeVisible();
    setFixtureCoverage(session.card, 'expired');
    crossed = true;
    await page.clock.fastForward(125_000);
    await expect(page.getByText(/Transition expired/)).toBeVisible();
    await expect(page.getByRole('link', { name: 'Retention preferences' })).toHaveCount(0);
  });

  test('NB-S5-01: dashboard revalidates elapsed expiry when a suspended document resumes', async ({ page, session }) => {
    setFixtureCoverage(session.card, 'transition');
    const deadline = Date.now() + 120_000;
    let crossed = false;
    await page.route('**/api/v1/me/entitlements', async route => {
      const response = await route.fetch();
      const json = await response.json();
      json.data.transition = { status: crossed ? 'expired' : 'active', expires_at: new Date(deadline).toISOString() };
      await route.fulfill({ response, json });
    });
    await page.clock.install();
    await login(page, session);
    const entry = page.getByRole('link', { name: 'Retention preferences' });
    await expect(entry).toBeVisible();
    setFixtureCoverage(session.card, 'expired');
    crossed = true;
    await page.clock.setSystemTime(deadline + 1);
    await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
    await expect(page.getByText(/Transition expired/)).toBeVisible();
    await expect(entry).toHaveCount(0);
  });
});
