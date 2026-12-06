import { execFileSync } from 'node:child_process';
import { test, expect, setFixtureArchive } from './support/fixtures';

test.skip(process.env.E2E_EXTERNAL_SERVERS === '1', 'Uses the ephemeral key shared with the host test API.');

test('the Wallet destination rejects reassignment after issuing a redirect', async ({ page, session }) => {
  const { card, mutate } = session;
  const token = execFileSync('php', ['-r', `
    require '../api/vendor/autoload.php';
    $app = require '../api/bootstrap/app.php';
    $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
    config(['app.frontend_url' => 'http://localhost:3011']);
    echo $app->make(App\\Services\\WalletQrToken::class)->encode($argv[1], $argv[2]);
  `, card.id, card.slug], { encoding: 'utf8', env: { ...process.env, APP_ENV: 'testing' } });
  const entry = `/w/${token}`;
  const redirect = await page.request.get(entry, { maxRedirects: 0 });
  expect(redirect.status()).toBe(302);
  expect(redirect.headers()['cache-control']).toContain('no-store');
  expect(redirect.headers()['set-cookie']).toBeUndefined();
  const destination = redirect.headers().location;
  expect(new URL(destination, 'http://localhost:3011').pathname).toBe(`/c/${card.slug}`);

  const valid = await page.goto(destination);
  expect(valid?.status()).toBe(200);
  expect(valid?.headers()['referrer-policy']).toBe('no-referrer');
  expect(valid?.headers()['x-middleware-request-x-nought-wallet-card']).toBeUndefined();
  await expect(page.getByRole('heading', { name: card.display_name })).toBeVisible();

  setFixtureArchive(card, true);
  expect((await page.request.get(entry, { maxRedirects: 0 })).status()).toBe(404);
  expect((await page.goto(destination))?.status()).toBe(404);
  await expect(page.getByRole('heading', { name: /This connection/ })).toBeVisible();
  setFixtureArchive(card, false);
  expect((await page.goto(destination))?.status()).toBe(200);

  expect((await mutate('PATCH', `/api/v1/cards/${card.id}`, { slug: `${card.slug}-moved` })).status()).toBe(200);
  const replacement = await mutate('POST', '/api/v1/cards', {
    slug: card.slug, display_name: 'Replacement profile', is_published: true,
  });
  expect(replacement.status()).toBe(201);
  const { data } = await replacement.json();
  try {
    const stale = await page.goto(destination);
    expect(stale?.status()).toBe(404);
    expect(stale?.headers()['cache-control']).toContain('no-store');
    await expect(page.getByRole('heading', { name: /This connection/ })).toBeVisible();
    await expect(page.getByText('Replacement profile')).toHaveCount(0);
    expect((await page.request.get(entry, { maxRedirects: 0 })).status()).toBe(404);

    const ordinary = await page.goto(`/c/${card.slug}`);
    expect(ordinary?.status()).toBe(200);
    await expect(page.getByRole('heading', { name: 'Replacement profile' })).toBeVisible();
  } finally {
    await mutate('DELETE', `/api/v1/cards/${data.id}`);
  }
});

test('invalid Wallet links show the branded 404 without falling back to the slug', async ({ page, session }) => {
  await page.setExtraHTTPHeaders({
    'x-nought-wallet-card': Buffer.from(JSON.stringify({ slug: session.card.slug, display_name: 'Spoofed profile' })).toString('base64url'),
  });
  for (const url of ['/w/not-a-token', `/c/${session.card.slug}?w=`]) {
    const response = await page.goto(url);
    expect(response?.status()).toBe(404);
    expect(response?.headers()['cache-control']).toContain('no-store');
    await expect(page.getByRole('heading', { name: /This connection/ })).toBeVisible();
    await expect(page.getByText('Spoofed profile')).toHaveCount(0);
  }
});
