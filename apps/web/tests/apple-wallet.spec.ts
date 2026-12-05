import { test, expect } from './support/fixtures';

test('an eligible owner submits a native Wallet download and unpublished cards hide the action', async ({ page, session }) => {
  await page.context().addCookies((await session.api.storageState()).cookies);
  const providers = '**/api/v1/wallet/providers';
  const formToken = '**/api/v1/wallet/apple/form-token';
  const cors = { 'access-control-allow-origin': 'http://localhost:3011', 'access-control-allow-credentials': 'true' };
  await page.route(providers, route => route.fulfill({ headers: cors, json: { apple: true } }));
  let release!: () => void;
  const pending = new Promise<void>(resolve => { release = resolve; });
  await page.route(formToken, async route => {
    await pending;
    await route.fulfill({ headers: cors, json: { token: 'test-wallet-csrf' } });
  });
  await page.route(`**/api/v1/cards/${session.card.id}/wallet/apple`, async route => {
    const request = route.request();
    expect(request.isNavigationRequest()).toBe(true);
    expect(request.method()).toBe('POST');
    expect(new URLSearchParams(request.postData() ?? '').get('_token')).toBe('test-wallet-csrf');
    await route.fulfill({
      contentType: 'application/vnd.apple.pkpass',
      headers: { 'content-disposition': 'attachment; filename="nought-one.pkpass"' },
      body: 'test pass',
    });
  });
  await page.goto('/dashboard');
  const button = page.getByRole('button', { name: /Add to Apple Wallet/ });
  await expect(button).toBeVisible();
  const download = page.waitForEvent('download');
  await button.press('Enter');
  await expect(page.getByText('Preparing your Wallet pass…')).toBeVisible();
  await expect(button).toBeDisabled();
  release();
  expect((await download).suggestedFilename()).toBe('nought-one.pkpass');
  await expect(page.getByText(/Follow your browser’s prompt/)).toBeVisible();

  expect((await session.mutate('PATCH', `/api/v1/cards/${session.card.id}`, { is_published: false })).status()).toBe(200);
  await page.reload();
  await expect(page.getByText('Unpublished', { exact: true })).toBeVisible();
  await expect(button).toHaveCount(0);
});
