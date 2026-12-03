import { serverApiOrigin } from './server-api-origin';

export function requestPublicCard(slug: string, method: 'GET' | 'HEAD'): Promise<Response> | null {
  if (slug.length > 100 || !/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(slug)) return null;

  return fetch(new URL(`/api/v1/public/cards/${encodeURIComponent(slug)}`, serverApiOrigin()), {
    method,
    cache: 'no-store',
    headers: { Accept: 'application/json' },
    signal: AbortSignal.timeout(8000),
    redirect: 'error',
  });
}
