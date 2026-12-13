import sharp from 'sharp';
import { test, expect, png, setFixtureCoverage, setFixtureQrSettings } from './support/fixtures';
import { createCardQr, decodeQr } from '../lib/qr';
import { cardUrl } from '../lib/site-config';

const branded = { foreground: '#123456', background: '#FAF0E6', include_logo: false };

async function pixel(image: Buffer, left: number, top: number) {
  return [...await sharp(image).extract({ left, top, width: 1, height: 1 }).removeAlpha().raw().toBuffer()];
}

test('long branded payloads preserve the URL, including a bad-logo fallback', async () => {
  const slug = 'a'.repeat(100);
  for (const logo of [png('dark'), Buffer.from('not an image')]) {
    const image = await createCardQr(slug, { ...branded, include_logo: true }, logo);
    expect(await decodeQr(image)).toBe(cardUrl(slug));
    expect(await pixel(image, 0, 0)).toEqual([250, 240, 230]);
  }
});

test('public QR keeps its URL, cache and archive contracts and renders only effective branding', async ({ page, session, baseURL }) => {
  const { card, mutate } = session;
  const ownerPath = '/api/v1/cards/' + card.id;
  const publicPath = '/c/' + card.slug;
  const download = async () => {
    const response = await page.request.get(publicPath + '/qr.png');
    expect(response.ok()).toBe(true);
    expect(response.headers()['cache-control']).toContain('no-store');
    expect(response.headers()['content-type']).toBe('image/png');
    expect(response.headers()['content-disposition']).toContain(card.slug + '-qr.png');
    const body = await response.body();
    expect(await decodeQr(body)).toBe(new URL(publicPath, baseURL).href);
    return body;
  };

  const standard = await download();
  expect(await pixel(standard, 0, 0)).toEqual([255, 255, 255]);
  const enabled = process.env.ENTITLEMENT_ENFORCEMENT_ENABLED === 'true';
  if (!enabled) setFixtureCoverage(card, 'pro');
  expect((await mutate('PATCH', ownerPath, { qr_settings: branded })).status()).toBe(422);
  if (enabled) {
    setFixtureCoverage(card, 'pro');
    expect((await mutate('PATCH', ownerPath, { qr_settings: branded })).status()).toBe(200);
    const coloured = await download();
    expect(await pixel(coloured, 0, 0)).toEqual([250, 240, 230]);

    expect((await mutate('POST', ownerPath + '/assets', undefined, {
      type: 'logo', file: { name: 'logo.png', mimeType: 'image/png', buffer: png('dark') },
    })).status()).toBe(201);
    await page.context().addCookies((await session.api.storageState()).cookies);
    await page.goto('/dashboard/cards/' + card.id + '/edit');
    await page.getByRole('checkbox', { name: 'Include company logo in QR' }).check();
    await page.getByRole('button', { name: 'Discard appearance changes' }).click();
    await expect(page.getByRole('checkbox', { name: 'Include company logo in QR' })).not.toBeChecked();
    await page.getByRole('checkbox', { name: 'Include company logo in QR' }).check();
    await page.getByRole('button', { name: 'Save appearance', exact: true }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Appearance saved.' })).toBeVisible();
    const profile = await (await session.api.get('/api/v1/public/cards/' + card.slug)).json();
    expect(profile.data.qr_settings.include_logo).toBe(true);
    const asset = profile.data.assets.find((item: { type: string }) => item.type === 'logo');
    expect(asset).toBeDefined();
    const logoAsset = await page.request.get(asset.url);
    expect(logoAsset.ok()).toBe(true);
    expect(logoAsset.headers()['content-type']).toMatch(/^image\/(?:png|jpeg|webp)/);
    const logo = await download();
    expect(await pixel(logo, 384, 384)).toEqual([45, 45, 45]);
    setFixtureCoverage(card, 'expired');
    expect(await download()).toEqual(standard);
    const owner = await session.api.get(ownerPath);
    expect((await owner.json()).data.qr_settings.include_logo).toBe(true);
  } else {
    setFixtureQrSettings(card, { ...branded, include_logo: true });
    const owner = await session.api.get(ownerPath);
    expect((await owner.json()).data.qr_settings.foreground).toBe(branded.foreground);
    expect(await download()).toEqual(standard);
  }

  expect((await mutate('PUT', ownerPath + '/archive')).status()).toBe(200);
  expect((await page.request.get(publicPath + '/qr.png')).status()).toBe(404);
  expect((await mutate('DELETE', ownerPath + '/archive')).status()).toBe(200);
  await download();
  expect((await mutate('PATCH', ownerPath, { is_published: false })).status()).toBe(200);
  expect((await page.request.get(publicPath + '/qr.png')).status()).toBe(404);
});
