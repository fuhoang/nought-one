import 'server-only';
import { serverApiOrigin } from './server-api-origin';
import { noStoreHeaders } from './site-config';

export const walletSnapshotHeader = 'x-nought-wallet-card';
export const walletHeaders = { ...noStoreHeaders, 'Referrer-Policy': 'no-referrer' };

export function validPublicSlug(slug: string): boolean {
  return slug.length <= 100 && /^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(slug);
}

export async function resolveWalletQr(token: string, slug?: string): Promise<unknown> {
  if (!/^[A-Za-z0-9_-]{79,211}$/.test(token) || (slug !== undefined && !validPublicSlug(slug))) return null;

  const path = slug === undefined ? '/api/v1/public/wallet/qr' : `/api/v1/public/wallet/qr/${encodeURIComponent(slug)}`;
  const response = await fetch(new URL(path, serverApiOrigin()), {
    headers: { Accept: 'application/json', 'X-Wallet-QR': token },
    cache: 'no-store',
    signal: AbortSignal.timeout(8000),
    redirect: 'error',
  });

  if (response.status === 404) return null;
  if (!response.ok) throw new Error('Wallet QR is temporarily unavailable.');
  return response.json();
}
